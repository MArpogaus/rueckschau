"""The Nextcloud app and host/rueckschau-bridge.sh against a Nextcloud stack.

Runs only with ``RUECKSCHAU_DEVSTACK=1``, the app enabled, and
``RUECKSCHAU_TEST_PASSWORD`` for the admin ``RUECKSCHAU_TEST_USER`` (admin) at
``RUECKSCHAU_URL`` (http://localhost). The containers come from the same
variables as in test_host.py. The status tests remove the status file of the
app. The feed tests make the user ``zz-feed-test`` with a random password and
six own files, and delete the user at the end. They need the Photos app.
"""

import base64
import html
import json
import os
import re
import secrets
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor

import pytest
from conftest import PODMAN, REPO, psql, www

pytestmark = pytest.mark.skipif(
    os.environ.get("RUECKSCHAU_DEVSTACK") != "1", reason="needs RUECKSCHAU_DEVSTACK=1"
)
APP = os.environ.get("RUECKSCHAU_APP_CONTAINER", "nextcloud-app")
URL = os.environ.get("RUECKSCHAU_URL", "http://localhost").rstrip("/")
USER = os.environ.get("RUECKSCHAU_TEST_USER", "admin")
BRIDGE = REPO / "host" / "rueckschau-bridge.sh"


def _occ(*args: str) -> str:
    cmd = [PODMAN, "exec", "-u", "www-data", APP, "php", "/var/www/html/occ", *args]
    return subprocess.run(cmd, capture_output=True, text=True, check=True).stdout


def _bridge(*args: str) -> subprocess.CompletedProcess:
    env = {**os.environ, "RUECKSCHAU_PODMAN": PODMAN, "RUECKSCHAU_APP_CONTAINER": APP}
    return subprocess.run(
        [str(BRIDGE), *args], env=env, capture_output=True, text=True, check=False
    )


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def _basic(user: str, password: str) -> dict:
    auth = base64.b64encode(f"{user}:{password}".encode()).decode()
    return {"Authorization": f"Basic {auth}"}


def _http(
    path: str,
    data: dict | bytes | None = None,
    csrf: bool = True,
    user: str = USER,
    password: str | None = None,
    method: str | None = None,
    headers: dict | None = None,
) -> tuple[int, str]:
    password = password or os.environ.get("RUECKSCHAU_TEST_PASSWORD")
    if not password:
        pytest.fail("set RUECKSCHAU_TEST_PASSWORD for the admin of the stack")
    headers = {**_basic(user, password), **(headers or {})}
    if csrf:
        headers["OCS-APIRequest"] = "true"
    body = data
    if isinstance(data, dict):
        body = urllib.parse.urlencode(data, doseq=True).encode()
    request = urllib.request.Request(
        URL + path, data=body, headers=headers, method=method
    )
    opener = urllib.request.build_opener(_NoRedirect)
    try:
        with opener.open(request, timeout=30) as response:
            return response.status, response.read().decode(errors="replace")
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode(errors="replace")


@pytest.fixture(scope="module")
def enabled(bridge_dir):
    """Fail early unless the app is enabled on the stack."""
    apps = json.loads(_occ("app:list", "--output=json"))
    if "rueckschau" not in apps["enabled"]:
        pytest.fail("enable the app first: occ app:enable rueckschau")
    return bridge_dir


@pytest.fixture
def idle(enabled):
    """Leave no status file and no temporary file around the test."""
    www('rm -f "$1/status-feed.json"', enabled)
    yield enabled
    www('rm -f "$1/status-feed.json"', enabled)
    names = www('ls -A "$1"', enabled).stdout.split()
    assert [n for n in names if n.startswith("status-feed.json.")] == []


def _admin_page() -> str:
    code, page = _http("/settings/admin/rueckschau")
    assert code == 200
    return page


def test_admin_page_without_a_status_names_the_timer(idle):
    """Before the first run, the page says that the timer starts the run."""
    assert "No run has reported yet." in _admin_page()


@pytest.mark.parametrize(
    ("state", "detail", "text"),
    [
        ("done", "2 users in 1 min", "names the users whose run failed"),
        ("failed", "", "The journal on the host holds the error"),
    ],
)
def test_admin_page_shows_the_status_of_the_last_run(idle, state, detail, text):
    """The page shows the state, the detail and what to do next."""
    assert _bridge("status", state, detail).returncode == 0
    page = _admin_page()
    assert f"Feed of the users</strong>: {state}" in page
    assert (f"({detail})" in page) == (detail != "")
    assert text in page
    assert "journalctl -u rueckschau-feed" in page


@pytest.mark.parametrize(("state", "stale"), [("running", True), ("done", False)])
def test_running_status_turns_stale_after_the_run_limit(idle, state, stale):
    """Only a running status older than the run limit counts as stale."""
    assert _bridge("status", state).returncode == 0
    assert "counts as stale" not in _admin_page()
    old = int(time.time()) - 5 * 3600
    status = {"state": state, "time": old, "detail": ""}
    www('cat >"$1/status-feed.json"', idle, stdin=json.dumps(status))
    assert ("counts as stale" in _admin_page()) == stale


def _previews(page, alt="Photo "):
    pattern = rf'src="([^"]*/core/preview\?[^"]*)"[^>]*alt="{alt}'
    return [
        urllib.parse.parse_qs(urllib.parse.urlparse(html.unescape(u)).query)
        for u in re.findall(pattern, page)
    ]


def _text(page):
    """Return the text of a page without tags, with single spaces."""
    text = html.unescape(re.sub(r"<[^>]*>", "", page))
    return re.sub(r"\s+", " ", text).replace(" .", ".")


def _ids(page):
    return [q["fileId"][0] for q in _previews(page)]


SETTINGS = "/apps/rueckschau/settings"
FEED_USER = "zz-feed-test"
FEED_FILES = ("a", "b", "c", "d", "e", "f")
FOREIGN = 2_000_000_000
TRIP_ID = "trips:1999-05-01"
TAKEN = "1999-05-01 10:{:02}:{:02}"
YEAR = {"id": "year:1999", "scope": "year", "by": "year", "year": 1999,
        "key": "1999", "start": "1999-01-02", "end": "1999-12-30",
        "photos": 2, "favorites": 0, "score": "quality"}  # fmt: skip


def _write_sql(sql):
    db = os.environ.get("RUECKSCHAU_DB_CONTAINER", "nextcloud-db")
    cmd = [PODMAN, "exec", "-i", "-u", "postgres", db, "psql", "-U", "nextcloud",
           "-d", "nextcloud", "-v", "ON_ERROR_STOP=1", "-c", sql]  # fmt: skip
    subprocess.run(cmd, capture_output=True, text=True, check=True)


def _feed_http(feed_user, path, data=None, csrf=False, method=None):
    return _http(
        path, data, csrf, user=FEED_USER, password=feed_user["password"], method=method
    )


def _post(feed_user, path, data=None, headers=None):
    """POST with the OCS header, or GET without data; return the redirect.

    An action on photos returns its path and the query of the notice.
    feed_user holds the password, and the user name when it is not FEED_USER.
    """
    name = feed_user.get("user", FEED_USER)
    request = urllib.request.Request(
        URL + path,
        data=None
        if data is None
        else urllib.parse.urlencode(data, doseq=True).encode(),
        headers=_basic(name, feed_user["password"])
        | {"OCS-APIRequest": "true"}
        | (headers or {}),
    )
    if data is not None and path.endswith(("/picks", "/best")):
        with urllib.request.urlopen(request, timeout=30) as response:
            query = json.load(response)["query"]
        why = query.pop("why", None) or {}
        query |= {f"why[{key}]": count for key, count in why.items()}
        return path, {key: [str(value)] for key, value in query.items()}
    with pytest.raises(urllib.error.HTTPError) as caught:
        urllib.request.build_opener(_NoRedirect).open(request, timeout=30)
    error = caught.value
    assert error.code == 303, (path, data, error.code, error.read()[:300])
    target = urllib.parse.urlparse(error.headers["Location"])
    return urllib.parse.unquote(target.path), urllib.parse.parse_qs(target.query)


def _save(feed_user, data):
    """Post the settings form; return the status and the errors by place."""
    status, body = _feed_http(feed_user, SETTINGS, data, csrf=True)
    return status, json.loads(body)["errors"]


def _decisions():
    return psql(
        "SELECT kind, object, coalesce(album::text, '') FROM oc_rueckschau_decisions "
        f"WHERE user_id = '{FEED_USER}' ORDER BY 1, 2;"
    ).splitlines()


def _feed_albums():
    rows = psql(
        "SELECT a.name, "
        "coalesce(string_agg(f.file_id::text, ',' ORDER BY f.file_id), '') "
        "FROM oc_photos_albums a LEFT JOIN oc_photos_albums_files f USING (album_id) "
        f"WHERE a.user = '{FEED_USER}' GROUP BY a.album_id, a.name;"
    )
    return {
        name: [int(i) for i in files.split(",") if i]
        for name, files in (row.split("\t") for row in rows.splitlines())
    }


def _left(enabled):
    return www('test -e "$1/users/$2" && echo left || echo gone', enabled, FEED_USER)


@pytest.fixture(scope="module")
def feed_user(enabled, tmp_path_factory):
    """Make a user over the feed of an old account, with six own files.

    The old feed files and decisions go when the account is made. Deleting
    the user deletes them again.
    """
    password = secrets.token_urlsafe(24)
    occ = [PODMAN, "exec", "-e", "OC_PASS", "-u", "www-data", APP, "php",
           "/var/www/html/occ"]  # fmt: skip
    env = {**os.environ, "OC_PASS": password}
    subprocess.run(
        [*occ, "user:delete", FEED_USER], env=env, capture_output=True, check=False
    )
    _stage_feed(tmp_path_factory.mktemp("old"), [], [])
    _write_sql(
        "INSERT INTO oc_rueckschau_decisions (user_id, kind, object) "
        f"VALUES ('{FEED_USER}', 'result-hidden', 'year:1999');"
    )
    assert _left(enabled).stdout.strip() == "left"
    subprocess.run(
        [*occ, "user:add", "--password-from-env", FEED_USER],
        env=env,
        capture_output=True,
        text=True,
        check=True,
    )
    assert _decisions() == []
    assert _left(enabled).stdout.strip() == "gone"
    user = {"password": password}
    try:
        base = f"/remote.php/dav/files/{FEED_USER}/zz"
        status, _ = _http(
            base, user=FEED_USER, password=password, method="MKCOL", csrf=False
        )
        assert status == 201
        for name in FEED_FILES:
            status, _ = _http(
                f"{base}/{name}.jpg",
                f"photo {name}".encode(),
                False,
                user=FEED_USER,
                password=password,
                method="PUT",
            )
            assert status == 201
        rows = psql(
            "SELECT fc.name, fc.fileid FROM oc_filecache fc JOIN oc_storages s "
            "ON s.numeric_id = fc.storage "
            f"WHERE s.id = 'home::{FEED_USER}' "
            "AND fc.path LIKE 'files/zz/%' ORDER BY 1;"
        )
        user["ids"] = {
            name.removesuffix(".jpg"): int(fileid)
            for name, fileid in (row.split("\t") for row in rows.splitlines())
        }
        assert sorted(user["ids"]) == list(FEED_FILES)
        yield user
    finally:
        subprocess.run(
            [*occ, "user:delete", FEED_USER], env=env, capture_output=True, check=True
        )
        assert _decisions() == []
        assert _left(enabled).stdout.strip() == "gone"


@pytest.fixture
def feed(feed_user, tmp_path):
    """Give the feed user two results, no decisions, no albums and no favorites."""
    _write_sql(
        f"DELETE FROM oc_rueckschau_decisions WHERE user_id = '{FEED_USER}'; "
        "DELETE FROM oc_photos_albums_files WHERE album_id IN (SELECT album_id "
        f"FROM oc_photos_albums WHERE \"user\" = '{FEED_USER}'); "
        f"DELETE FROM oc_photos_albums WHERE \"user\" = '{FEED_USER}'; "
        "DELETE FROM oc_vcategory_to_object WHERE categoryid IN "
        f"(SELECT id FROM oc_vcategory WHERE uid = '{FEED_USER}');"
    )
    a, b, c, d, e, f = (feed_user["ids"][n] for n in FEED_FILES)
    results = [
        YEAR | {"photos": 6, "views": {"picks": 3, "best": 4}},
        YEAR
        | {
            "id": TRIP_ID,
            "scope": "trips",
            "by": "trip",
            "key": "1999-05-01",
            "start": "1999-05-01",
            "end": "1999-05-03",
            "place": "Test<ville>",
            "views": {"picks": 1, "best": 1},
        },
        YEAR | {"id": "Bad Id", "key": "x", "start": "", "end": "", "photos": 1},
        YEAR | {"id": "y" * 120 + ":1", "key": "zz-long", "start": "", "end": ""},
    ]
    rows = [
        ("year:1999", "picks", [a, b, FOREIGN]),
        ("year:1999", "best", [a, b, c, f]),
        (TRIP_ID, "picks", [d]),
        (TRIP_ID, "best", [d]),
    ]
    _stage_feed(tmp_path, results, rows)
    return {"a": a, "b": b, "c": c, "d": d, "e": e, "f": f}


def _etags(ids):
    """Return the etag of each file id in the file cache."""
    ids = ",".join(str(i) for i in {0, *ids})
    rows = psql(f"SELECT fileid, etag FROM oc_filecache WHERE fileid IN ({ids});")
    return dict(row.split("\t") for row in rows.splitlines())


def _stage_feed(tmp_path, results, rows, taken=None):
    """Stage the feed files; a row of a view is (result, view, ids[, keeper]).

    A row with a keeper gets the etags that both files have now. The default
    time of a photo follows its rank.
    """
    etags = _etags(i for row in rows for i in [*row[2], *row[3:]] if isinstance(i, int))
    lines, size = [], {}
    for result, view, ids, *keeper in rows:
        first = size.get((result, view), 0)
        size[result, view] = first + len(ids)
        for rank, fileid in reversed(list(enumerate(ids, first))):
            last = [0, "", ""]
            if keeper:
                pair = (str(fileid), str(keeper[0]))
                last = [keeper[0], *(etags.get(i, "") for i in pair)]
            at = TAKEN.format(*divmod(rank, 60)) if taken is None else taken[rank]
            cells = [result, view, rank, fileid, *last, at]
            lines.append("\t".join(str(cell) for cell in cells) + "\n")
    (tmp_path / "results.json").write_text(json.dumps({"results": results}))
    columns = (REPO / "test" / "golden" / "feed_columns.txt").read_text().split()
    (tmp_path / "photos.tsv").write_text("\t".join(columns) + "\n" + "".join(lines))
    done = _bridge(
        "feed", FEED_USER, str(tmp_path / "results.json"), str(tmp_path / "photos.tsv")
    )
    assert done.returncode == 0, done.stderr


VIEW = "/apps/rueckschau/feed/year:1999/{}"


def test_feed_lists_the_live_results(feed, feed_user):
    """The cards have escaped titles; a bad result id drops out."""
    status, page = _feed_http(feed_user, "/apps/rueckschau/feed")
    assert status == 200
    trip = "<h3>Test&lt;ville&gt;</h3>"
    assert page.index("<h3>Year 1999</h3>") < page.index(trip)
    assert "Bad Id" not in page
    assert "zz-long" not in page
    assert "2 January to 30 December 1999 · 6 photos" in _text(page)
    assert "1 to 3 May 1999 · " in _text(page)
    page = _feed_http(feed_user, "/apps/rueckschau/feed?scope=trips")[1]
    assert trip in page
    assert "<h3>Year 1999</h3>" not in page
    for crafted in ("saved=year:1999", "hid=year:1999", "saved=x<b>", "error=x"):
        page = _feed_http(feed_user, f"/apps/rueckschau/feed?{crafted}")[1]
        assert ">Undo<" not in page
        assert 'role="alert"' not in page


def test_view_lists_the_photos_by_date(feed, feed_user):
    """A view lists its photos by date; another result goes back to the feed."""
    page = _feed_http(feed_user, VIEW.format("picks"))[1]
    assert _ids(page) == [str(i) for i in (feed["a"], feed["b"], FOREIGN)]
    assert f'/f/{feed["a"]}"' in page
    assert re.findall(r'data-path="([^"]*)"', page) == ["/zz/a.jpg", "/zz/b.jpg"]
    assert ">1 May 1999<" in page
    assert {q["x"][0] for q in _previews(page)} == {"1024"}
    for view in ("nothing", "delete"):
        assert _feed_http(feed_user, VIEW.format(view))[0] == 404
    target, query = _post(feed_user, "/apps/rueckschau/feed/year:1998/picks")
    assert target.endswith("/apps/rueckschau/feed")
    assert query == {"error": ["gone"]}
    assert _http(VIEW.format("picks"), csrf=False)[0] == 303


def test_a_long_view_goes_on_after_its_last_photo(feed, feed_user, tmp_path):
    """The next part starts after a photo, so it skips none when others leave.

    The order is the date, also when the best photo is the latest.
    """
    ids = [FOREIGN + i for i in range(125)]
    rows = [("year:1999", "best", ids)]
    _stage_feed(tmp_path, [YEAR | {"photos": 125}], rows)
    page = _feed_http(feed_user, VIEW.format("best"))[1]
    assert _ids(page) == [str(i) for i in ids[:120]]
    assert "Best 125" in _text(page)
    assert "Picks" not in _text(page)
    assert "Weak shots" not in page
    after = html.unescape(re.search(r'class="more"><a href="([^"]*)"', page)[1])
    hide = {"action": "hide", "ids[]": ids[:3]}
    assert _post(feed_user, VIEW.format("best"), hide)[1]["done"] == ["3"]
    page = _feed_http(feed_user, after)[1]
    assert _ids(page) == [str(i) for i in ids[120:]]
    assert 'class="more"' not in page


def test_views_order_by_date_and_the_cover_by_rank(feed, feed_user, tmp_path):
    """The best photo is the cover, and an earlier photo stands before it."""
    a, b = feed["a"], feed["b"]
    rows = [("year:1999", "best", [a, b])]
    _stage_feed(tmp_path, [YEAR], rows, ("1999-05-02 10:00:00", "1999-05-01 10:00:00"))
    page = _feed_http(feed_user, VIEW.format("best"))[1]
    assert _ids(page) == [str(b), str(a)]
    assert page.index(">1 May 1999<") < page.index(">2 May 1999<")
    assert _cover(feed_user) == str(a)


def test_a_script_gets_the_notice_and_the_ids_that_stay(feed, feed_user):
    """An action takes JSON and names the photos that it refused."""
    a, d = feed["a"], feed["d"]
    status, body = _http(
        VIEW.format("picks"),
        json.dumps({"action": "favorite", "ids": [a, d]}).encode(),
        user=FEED_USER,
        password=feed_user["password"],
        headers={"Content-Type": "application/json"},
    )
    assert status == 200
    assert json.loads(body) == {
        "query": {"act": "favorite", "done": 1, "why": {"not_member": 1}},
        "stay": [d],
    }


FAVORITE = "'_$!<Favorite>!$_'"


def test_feed_records_only_the_favorites_that_it_makes(feed, feed_user):
    """A new favorite of the feed gets a record; an earlier favorite gets none."""
    a, b = feed["a"], feed["b"]
    _write_sql(
        "INSERT INTO oc_vcategory (uid, type, category) SELECT "
        f"'{FEED_USER}', 'files', {FAVORITE} WHERE NOT EXISTS (SELECT 1 FROM "
        f"oc_vcategory WHERE uid = '{FEED_USER}' AND type = 'files' AND "
        f"category = {FAVORITE}); INSERT INTO oc_vcategory_to_object "
        f"(objid, categoryid, type) SELECT {b}, id, 'files' FROM oc_vcategory "
        f"WHERE uid = '{FEED_USER}' AND type = 'files' AND category = {FAVORITE};"
    )
    picks = VIEW.format("picks")
    query = _post(feed_user, picks, {"action": "favorite", "ids[]": [a, b]})[1]
    assert query["done"] == ["2"]
    assert _decisions() == [f"favorite-feed\t{a}\t"]
    assert _feed_http(feed_user, picks)[1].count('class="favorite"') == 2


def test_favorite_takes_the_readable_ids_of_the_view(feed, feed_user):
    """A favorite refuses an id of a file that is not readable or not in the view."""
    a, d = feed["a"], feed["d"]
    picks = VIEW.format("picks")
    target, query = _post(
        feed_user, picks, {"action": "favorite", "ids[]": [a, FOREIGN, d]}
    )
    assert target.endswith(picks)
    assert query["done"] == ["1"]
    assert query["why[not_file]"] == ["1"]
    assert query["why[not_member]"] == ["1"]
    assert _feed_http(feed_user, picks)[1].count('class="favorite"') == 1


def test_album_takes_the_own_ids_of_the_view(feed, feed_user):
    """An album takes the own files, names a known album and needs a name."""
    a, b = feed["a"], feed["b"]
    picks = VIEW.format("picks")
    query = _post(
        feed_user, picks, {"action": "album", "album": "zz feed/album", "ids[]": [a, b]}
    )[1]
    assert query["done"] == ["2"]
    notice = urllib.parse.urlencode(query, doseq=True)
    assert "2 added to the album “zz feed album”." in _text(
        _feed_http(feed_user, f"{picks}?{notice}")[1]
    )
    page = _feed_http(feed_user, picks)[1]
    assert re.findall(r'<option value="([^"]*)">', page) == ["zz feed album"]
    query = _post(
        feed_user, picks, {"action": "album", "album": "zz feed album", "ids[]": [a]}
    )[1]
    assert (query["done"], query["known"]) == (["0"], ["1"])
    notice = urllib.parse.urlencode(query, doseq=True)
    page = _feed_http(feed_user, f"{picks}?{notice}")[1]
    assert "0 added to the album “zz feed album”. 1 already in it." in _text(page)
    for album, ids, why in (
        (" ", [a], "album_name"),
        ("zz none", [FOREIGN], "no_photo"),
    ):
        query = _post(
            feed_user, picks, {"action": "album", "album": album, "ids[]": ids}
        )[1]
        assert query["error"] == [why]
    assert _feed_albums() == {"zz feed album": sorted([a, b])}
    assert (
        "The album needs a name."
        in _feed_http(feed_user, f"{picks}?error=album_name")[1]
    )


def test_hide_takes_each_member_of_one_view(feed, feed_user):
    """A hide goes by view, so the photo stays in the others; no view takes a trash."""
    a, b = feed["a"], feed["b"]
    picks = VIEW.format("picks")
    assert _post(feed_user, picks, {"action": "hide", "ids[]": [b]})[1]["done"] == ["1"]
    page = _feed_http(feed_user, picks)[1]
    assert _ids(page) == [str(a), str(FOREIGN)]
    assert "Picks 2" in _text(page)
    assert str(b) in _ids(_feed_http(feed_user, VIEW.format("best"))[1])
    assert _decisions() == [f"photo-hidden\tpicks:{b}\t"]
    query = _post(feed_user, picks, {"action": "trash", "ids[]": [a]})[1]
    assert query["error"] == ["action"]


def _cover(feed_user):
    page = _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    return re.search(r'fileId=(\d+)[^"]*"[^>]*>\s*<h3>Year 1999</h3>', page)[1]


def test_cover_is_the_best_photo_that_is_not_hidden(feed, feed_user):
    """The cover of a card is the first of the view best and skips a hidden one."""
    assert _cover(feed_user) == str(feed["a"])
    _post(feed_user, VIEW.format("best"), {"action": "hide", "ids[]": [feed["a"]]})
    assert _cover(feed_user) == str(feed["b"])


def test_feed_posts_need_the_csrf_check(feed, feed_user):
    """A post without the token or the OCS header changes nothing."""
    data = {"action": "hide", "ids[]": [feed["a"]]}
    assert _feed_http(feed_user, VIEW.format("picks"), data)[0] == 412
    assert (
        _feed_http(feed_user, "/apps/rueckschau/feed/year:1999", {"action": "save"})[0]
        == 412
    )
    assert _decisions() == []
    assert _feed_albums() == {}


FEED_PAGE = "/apps/rueckschau/feed"
YEAR_PAGE = f"{FEED_PAGE}/year:1999"
TRIP = "<h3>Test&lt;ville&gt;</h3>"


def _album_id(name):
    return psql(
        f"SELECT album_id FROM oc_photos_albums WHERE \"user\" = '{FEED_USER}' "
        f"AND name = '{name}';"
    ).strip()


def test_a_hidden_result_is_listed_and_comes_back(feed, feed_user):
    """The filter Hidden lists only the hidden result, without a link."""
    hide = {"action": "hide", "scope": "trips"}
    query = _post(feed_user, f"{FEED_PAGE}/{TRIP_ID}", hide)[1]
    assert query == {"hid": [TRIP_ID], "scope": ["trips"]}
    page = _feed_http(feed_user, f"{FEED_PAGE}?hid={TRIP_ID}")[1]
    assert "Test<ville> hidden." in _text(page)
    assert TRIP not in page
    assert _decisions() == [f"result-hidden\t{TRIP_ID}\t"]
    page = _feed_http(feed_user, f"{FEED_PAGE}?hidden=1")[1]
    assert TRIP in page
    assert "<h3>Year 1999</h3>" not in page
    assert f"/feed/{TRIP_ID}/picks" not in urllib.parse.unquote(page)
    assert _post(feed_user, f"{FEED_PAGE}/{TRIP_ID}/picks")[1] == {"error": ["gone"]}
    show = {"action": "show"}
    query = _post(feed_user, f"{FEED_PAGE}/{TRIP_ID}", show)[1]
    assert query == {"undone": ["hidden"]}
    assert TRIP in _feed_http(feed_user, FEED_PAGE)[1]
    assert _post(feed_user, f"{FEED_PAGE}/{TRIP_ID}", show)[1] == {}
    assert _decisions() == []


def test_a_saved_result_stays_linked_to_its_album(feed, feed_user):
    """The album holds the own picks; a new name keeps the link."""
    target, query = _post(feed_user, YEAR_PAGE, {"action": "save"})
    assert target.endswith(FEED_PAGE)
    assert query == {"saved": ["year:1999"]}
    assert _feed_albums() == {"Year 1999": sorted([feed["a"], feed["b"]])}
    page = _feed_http(feed_user, f"{FEED_PAGE}?saved=year:1999")[1]
    assert "Saved as album “Year 1999”." in _text(page)
    assert "<h3>Year 1999</h3>" in page
    assert _post(feed_user, YEAR_PAGE, {"action": "save"})[1] == {"error": ["gone"]}
    album = _album_id("Year 1999")
    assert f"result-saved\tyear:1999\t{album}" in _decisions()
    _write_sql(f"UPDATE oc_photos_albums SET name = 'Mine' WHERE album_id = {album};")
    for page in (FEED_PAGE, VIEW.format("picks")):
        assert "In album Mine" in _feed_http(feed_user, page)[1]
    query = _post(feed_user, YEAR_PAGE, {"action": "unlink"})[1]
    assert query == {"undone": ["saved"]}
    assert _decisions() == []
    assert _post(feed_user, YEAR_PAGE, {"action": "unlink"})[1] == {}
    assert list(_feed_albums()) == ["Mine"]


def test_new_picks_go_to_the_linked_album_on_a_click(feed, feed_user, tmp_path):
    """The click adds each new pick once and removes no photo."""
    a, b, c, d = (feed[n] for n in "abcd")
    assert _post(feed_user, YEAR_PAGE, {"action": "add"})[1] == {"error": ["gone"]}
    _stage_feed(tmp_path, [YEAR], [("year:1999", "picks", [a, b, FOREIGN])])
    _post(feed_user, YEAR_PAGE, {"action": "save"})
    assert 'value="add"' not in _feed_http(feed_user, VIEW.format("picks"))[1]
    album = _album_id("Year 1999")
    _write_sql(f"DELETE FROM oc_photos_albums_files WHERE file_id = {b};")
    _stage_feed(tmp_path, [YEAR], [("year:1999", "picks", [b, c, d])])
    assert "Add 2 new picks" in _feed_http(feed_user, VIEW.format("picks"))[1]
    target, query = _post(feed_user, YEAR_PAGE, {"action": "add"})
    assert target.endswith("/feed/year:1999/picks")
    assert (query["done"], query["album"]) == (["2"], ["Year 1999"])
    assert _feed_albums() == {"Year 1999": sorted([a, c, d])}
    assert 'value="add"' not in _feed_http(feed_user, VIEW.format("picks"))[1]
    assert f"album-offered\t{album}:{c}\t" in _decisions()


def test_a_deleted_album_makes_the_result_unsaved(feed, feed_user):
    """The user can save the result again, and the new album has the link."""
    _post(feed_user, YEAR_PAGE, {"action": "save"})
    old = _album_id("Year 1999")
    _write_sql(
        f"DELETE FROM oc_photos_albums_files WHERE album_id = {old}; "
        f"DELETE FROM oc_photos_albums WHERE album_id = {old};"
    )
    page = _feed_http(feed_user, FEED_PAGE)[1]
    assert "In album" not in page
    assert _post(feed_user, YEAR_PAGE, {"action": "save"})[1]["saved"]
    new = _album_id("Year 1999")
    assert new != old
    assert "In album Year 1999" in _feed_http(feed_user, FEED_PAGE)[1]
    assert not [row for row in _decisions() if f"\t{old}:" in row]


def test_a_trip_with_an_earlier_photo_keeps_its_decision(feed, feed_user, tmp_path):
    """The id moves with the first date; another trip takes no decision."""
    ids = ("trips:1999-04-29", "trips:1999-07-01")
    trips = [
        YEAR | {"id": rid, "scope": "trips", "by": "trip", "key": rid[6:],
                "start": rid[6:], "end": end, "place": f"Town {rid[6:]}"}
        for rid, end in zip(ids, ("1999-05-03", "1999-07-04"), strict=True)
    ]  # fmt: skip
    _post(feed_user, f"{FEED_PAGE}/{TRIP_ID}", {"action": "save"})
    _stage_feed(tmp_path, trips, [(rid, "picks", [feed["d"]]) for rid in ids])
    page = _feed_http(feed_user, FEED_PAGE)[1]
    assert page.count("In album") == 1
    assert "In album" in _feed_http(feed_user, f"{FEED_PAGE}/{ids[0]}/picks")[1]
    query = _post(feed_user, f"{FEED_PAGE}/{ids[0]}", {"action": "unlink"})[1]
    assert query == {"undone": ["saved"]}
    assert _decisions() == []


def test_results_are_grouped_by_year(feed, feed_user, tmp_path):
    """In a year, the year comes first, then the trips, then the places."""
    results = [
        YEAR | {"id": f"{scope}:{key}", "scope": scope, "by": by, "year": year,
                "key": key, "start": start, "end": end, "place": place}
        for scope, by, year, key, start, end, place in (
            ("places", "place", 1999, "1999-ab", "1999-01-01", "1999-12-31", "Rom"),
            ("trips", "trip", 1999, "1998-12-30", "1998-12-30", "1999-01-02", "Oslo"),
            ("year", "year", 1999, "1999", "1999-01-01", "1999-12-31", ""),
            ("year", "year", 1998, "1998", "1998-01-01", "1998-12-31", ""),
        )
    ]  # fmt: skip
    _stage_feed(tmp_path, results, [])
    page = _feed_http(feed_user, FEED_PAGE)[1]
    titles = re.findall(r"<h[23]>([^<]+)</h[23]>", page)
    assert titles == ["1999", "Year 1999", "Oslo", "Rom 1999", "1998", "Year 1998"]
    page = _feed_http(feed_user, f"{FEED_PAGE}?scope=year")[1]
    assert re.findall(r"<h[23]>([^<]+)</h[23]>", page) == ["Year 1999", "Year 1998"]


def test_people_come_after_the_years(feed, feed_user, tmp_path):
    """People have their own heading, the names as title and no weak shots."""
    base = {"favorites": 0, "score": "quality", "year": 1999, "open": True}
    base |= {"start": "1998-01-01", "end": "1999-12-31"}
    people = [
        base | {"id": f"people:{key}", "scope": "people", "by": "people",
                "key": key, "people": names, "photos": photos}
        for key, names, photos in (("aa", "Ada <A>", 2), ("bb", "Ada, Bo", 3))
    ]  # fmt: skip
    year = base | {"id": "year:1998", "scope": "year", "by": "year", "key": "1998",
                   "year": 1998, "photos": 1}  # fmt: skip
    picks = [("people:bb", view, [feed["a"]]) for view in ("picks", "best")]
    _stage_feed(tmp_path, [*people, year], picks)
    page = _feed_http(feed_user, FEED_PAGE)[1]
    titles = re.findall(r"<h[23]>([^<]+)</h[23]>", page)
    assert titles == ["1998", "Year 1998", "People", "Ada, Bo", "Ada &lt;A&gt;"]
    page = _feed_http(feed_user, f"{FEED_PAGE}?scope=people")[1]
    assert re.findall(r"<h2>", page) == []
    page = _feed_http(feed_user, f"{FEED_PAGE}/people:bb/picks")[1]
    assert "<h1>Ada, Bo</h1>" in page
    assert "Best" in page
    assert "Weak shots" not in page
    _post(feed_user, f"{FEED_PAGE}/people:bb", {"action": "save"})
    assert _feed_albums() == {"Ada, Bo": [feed["a"]]}


def test_settings_offer_the_named_people(feed, feed_user):
    """The form lists each named person once and stores people and groups."""
    names = ("Ada <A>", "Bö", "Ada <A>", "", "Eve")
    owners = [FEED_USER] * 4 + ["other"]
    faces = ((0, "a"), (1, "a"), (2, "b"), (2, "a"), (3, "a"), (4, "a"))
    _write_sql(
        "".join(
            "INSERT INTO oc_recognize_face_clusters (id, title, user_id) "
            f"VALUES ({-901 - i}, '{name}', '{owners[i]}'); "
            for i, name in enumerate(names)
        )
        + "".join(
            "INSERT INTO oc_recognize_face_detections "
            "(id, user_id, file_id, x, y, height, width, cluster_id, face_vector) "
            f"VALUES ({-901 - i}, '{owners[cluster]}', {feed[photo]}, 0, 0, 0, 0, "
            f"{-901 - cluster}, '[]'); "
            for i, (cluster, photo) in enumerate(faces)
        )
    )
    row = {"name[]": ["p"], "min_photos[]": ["1"], "share[]": ["10"]}
    form = {"by[]": ["people"], **row, "people[]": ['["Ada <A>"]']}
    try:
        page = _feed_http(feed_user, "/settings/user/rueckschau")[1]
        found = re.findall(r"([^>]+) <small>(\d+)</small></label>", page)
        assert found == [("Ada &lt;A&gt;", "2"), ("Bö", "1")]
        assert 'value="[&quot;Bö&quot;]"' in page

        assert _save(feed_user, {**form, "by[]": ["year"]})[0] == 422
        assert json.loads(_occ("rueckschau:user", FEED_USER)) == {}

        form["group[]"] = ["Ada <A>", "Bö"]
        assert _save(feed_user, form) == (200, [])
        stored = json.loads(_occ("rueckschau:user", FEED_USER))["people"]
        assert stored == [["Ada <A>"], ["Ada <A>", "Bö"]]
        page = _feed_http(feed_user, "/settings/user/rueckschau")[1]
        ticked = re.findall(r'name="people\[\]" value="([^"]+)" checked', page)
        assert [json.loads(html.unescape(v)) for v in ticked] == [stored[1], stored[0]]

        _write_sql("DELETE FROM oc_recognize_face_clusters WHERE id < 0;")
        form["people[]"], form["group[]"] = [json.dumps(stored[1])], []
        assert _save(feed_user, form) == (200, [])
        page = _feed_http(feed_user, "/settings/user/rueckschau")[1]
        ticked = re.findall(r'name="people\[\]" value="([^"]+)" checked', page)
        assert [json.loads(html.unescape(v)) for v in ticked] == [stored[1]]
    finally:
        _write_sql(
            "DELETE FROM oc_recognize_face_detections WHERE id < 0; "
            "DELETE FROM oc_recognize_face_clusters WHERE id < 0; "
            f"DELETE FROM oc_preferences WHERE userid = '{FEED_USER}' "
            "AND appid = 'rueckschau' AND configkey IN ('scopes', 'people');"
        )


def test_cards_have_different_covers(feed, feed_user, tmp_path):
    """A card shows its best photo that no earlier card shows."""
    a, b = feed["a"], feed["b"]
    ids = ("trips:1999-04-29", "trips:1999-07-01", "trips:1999-09-01")
    trips = [
        YEAR | {"id": rid, "scope": "trips", "by": "trip", "key": rid[6:],
                "start": rid[6:], "end": rid[6:], "place": "Oslo"}
        for rid in ids
    ]  # fmt: skip
    _stage_feed(tmp_path, trips, [(rid, "best", [a, b]) for rid in ids])
    page = _feed_http(feed_user, FEED_PAGE)[1]
    covers = re.findall(r"<img[^>]*fileId=(\d+)", page)
    assert covers == [str(a), str(b), str(a)]


def test_the_album_of_a_growing_trip_has_its_year(feed, feed_user, tmp_path):
    """The dates of a growing trip can change, so the name leaves them out."""
    rid = "trips:1999-04-29"
    trip = YEAR | {"id": rid, "scope": "trips", "by": "trip", "key": rid[6:],
                   "start": rid[6:], "end": "1999-05-03", "place": "Oslo",
                   "open": True}  # fmt: skip
    _stage_feed(tmp_path, [trip], [(rid, "picks", [feed["a"]])])
    _post(feed_user, f"{FEED_PAGE}/{rid}", {"action": "save"})
    assert _feed_albums() == {"Oslo 1999": [feed["a"]]}


def test_settings_form_checks_and_stores_the_scopes(feed_user):
    """The form stores nothing with an error and the checked rows without one."""
    page = _feed_http(feed_user, "/settings/user/rueckschau")[1]
    assert 'value="trips"' in page
    assert 'name="requesttoken"' in page
    rule = "Rückschau needs 3 years with at least 50 favorites each."
    assert rule in page
    assert re.search(r'name="on" value="1"\s+checked', page) is None
    rows = {
        "by[]": ["year", "trip"],
        "min_photos[]": ["1", "20"],
        "share[]": ["30", "40"],
    }
    assert _feed_http(feed_user, SETTINGS, {"name[]": ["year"], **rows})[0] == 412
    status, errors = _save(feed_user, {"on": "1", "name[]": ["year", "Bad"], **rows})
    assert status == 422
    assert errors == {"scopes.1": "the name takes only a-z, 0-9, _ and -"}
    assert json.loads(_occ("rueckschau:user", FEED_USER)) == {}
    assert FEED_USER not in _occ("rueckschau:users").split()
    page = _feed_http(feed_user, "/settings/user/rueckschau")[1]
    assert 'value="Bad"' not in page

    assert _save(feed_user, {"on": "1", "name[]": ["year", "trips", ""], **rows}) == (
        200,
        [],
    )
    assert json.loads(_occ("rueckschau:user", FEED_USER)) == {
        "scopes": [
            {
                "name": "year",
                "by": "year",
                "min_photos": 1,
                "share": 30,
            },
            {
                "name": "trips",
                "by": "trip",
                "min_photos": 20,
                "share": 40,
            },
        ],
    }
    assert FEED_USER in _occ("rueckschau:users").split()
    page = _feed_http(feed_user, "/settings/user/rueckschau")[1]
    assert 'value="30"' in page
    assert '<option value="people" selected>' in page
    assert re.search(r'name="on" value="1"\s+checked', page) is not None
    try:
        _occ("app:enable", "rueckschau", "--groups", "admin")
        assert FEED_USER not in _occ("rueckschau:users").split()
    finally:
        _occ("app:enable", "rueckschau")
    assert FEED_USER in _occ("rueckschau:users").split()

    defaults = {
        "name[]": ["year", "trips", "places", "people"],
        "by[]": ["year", "trip", "place", "people"],
        "min_photos[]": ["1", "20", "20", "20"],
        "share[]": ["10", "25", "25", "10"],
    }
    assert _save(feed_user, {"on": "1", **defaults}) == (200, [])
    assert json.loads(_occ("rueckschau:user", FEED_USER)) == {}
    big = {
        "name[]": ["year"],
        "by[]": ["year"],
        "min_photos[]": ["1000000"],
        "share[]": ["30"],
    }
    assert _save(feed_user, {"on": "1", **big}) == (200, [])
    stored = json.loads(_occ("rueckschau:user", FEED_USER))["scopes"]
    assert [s["min_photos"] for s in stored] == [1000000]
    status, errors = _save(feed_user, {"on": "1", **big, "name[]": ["a" * 33]})
    assert (status, list(errors)) == (422, ["scopes.0"])
    assert json.loads(_occ("rueckschau:user", FEED_USER))["scopes"] == stored

    assert _save(feed_user, {"name[]": ["year"], **rows}) == (200, [])
    assert FEED_USER not in _occ("rueckschau:users").split()


def test_shared_photo_stays_out_of_albums_and_the_trash(feed, feed_user, tmp_path):
    """A file that another user shares goes into no album and not to the trash."""
    path = f"/remote.php/dav/files/{USER}/zz-shared.jpg"
    assert _http(path, b"shared photo", False, method="PUT")[0] in (201, 204)
    try:
        status, body = _http(
            "/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json",
            {"path": "/zz-shared.jpg", "shareType": "0", "shareWith": FEED_USER,
             "permissions": "1"},
        )  # fmt: skip
        assert status == 200, body
        shared = int(json.loads(body)["ocs"]["data"]["file_source"])
        a = feed["a"]
        rows = [
            ("year:1999", "picks", [shared, a]),
            ("library:all", "delete", [shared], a),
        ]
        _stage_feed(tmp_path, [YEAR], rows)
        picks = VIEW.format("picks")
        album = {"action": "album", "album": "zz shared"}
        query = _post(feed_user, picks, {**album, "ids[]": [shared]})[1]
        assert query["error"] == ["no_photo"]
        query = _post(feed_user, picks, {**album, "ids[]": [shared, a]})[1]
        assert (query["done"], query["why[not_file]"]) == (["1"], ["1"])
        query = _post(feed_user, picks, {"action": "favorite", "ids[]": [shared]})[1]
        assert query["done"] == ["1"]
        _stays(_clean(feed_user, a, [shared]), "not your own file")
        _post(feed_user, "/apps/rueckschau/feed/year:1999", {"action": "save"})
        assert _feed_albums() == {"zz shared": [a], "Year 1999": [a]}
        kept = psql(f"SELECT path FROM oc_filecache WHERE fileid = {shared};")
        assert kept.strip() == "files/zz-shared.jpg"
    finally:
        _http(path, method="DELETE", csrf=False)


def test_view_skips_a_row_with_a_bad_keeper(feed, feed_user, tmp_path):
    """A row of photos.tsv whose keeper is no number drops out of its view."""
    a, b = feed["a"], feed["b"]
    rows = [("year:1999", "picks", [a], "x"), ("year:1999", "best", [b])]
    _stage_feed(tmp_path, [YEAR], rows)
    page = _feed_http(feed_user, VIEW.format("picks"))[1]
    assert _ids(page) == []
    assert "Picks 0" in _text(page)
    assert _ids(_feed_http(feed_user, VIEW.format("best"))[1]) == [str(b)]


def test_an_open_result_takes_a_save_but_no_hide(feed, feed_user, tmp_path):
    """A result that still gets photos can be saved and extended."""
    a, b = feed["a"], feed["b"]
    result = YEAR | {"open": True}
    _stage_feed(tmp_path, [result], [("year:1999", "picks", [a])])
    page = _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    assert "Still growing" in page
    assert 'value="save"' in page
    assert 'value="hide"' not in page
    picks = _feed_http(feed_user, VIEW.format("picks"))[1]
    assert "Still growing" in picks
    assert "Save picks as album" in picks
    assert "Hide collection" not in picks
    assert _post(feed_user, YEAR_PAGE, {"action": "hide"})[1] == {"error": ["open"]}
    assert "<h3>Year 1999</h3>" in _feed_http(feed_user, FEED_PAGE)[1]
    assert _post(feed_user, YEAR_PAGE, {"action": "save"})[1] == {
        "saved": ["year:1999"]
    }
    assert _feed_albums() == {"Year 1999": [a]}
    _stage_feed(tmp_path, [result], [("year:1999", "picks", [a, b])])
    assert _post(feed_user, YEAR_PAGE, {"action": "add"})[1]["done"] == ["1"]
    assert _feed_albums() == {"Year 1999": sorted([a, b])}
    query = _post(feed_user, VIEW.format("picks"), {"action": "favorite", "ids[]": [a]})
    assert query[1]["done"] == ["1"]
    result["open"] = False
    _stage_feed(tmp_path, [result], [("year:1999", "picks", [a])])
    page = _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    assert "Still growing" not in page
    assert 'value="hide"' in page


def _own_file(feed_user, name):
    """Upload zz/<name> to the feed user and return its file id."""
    path = f"/remote.php/dav/files/{FEED_USER}/zz/{urllib.parse.quote(name)}"
    assert _feed_http(feed_user, path, name.encode(), method="PUT")[0] == 201
    return int(
        psql(
            "SELECT fc.fileid FROM oc_filecache fc JOIN oc_storages s "
            f"ON s.numeric_id = fc.storage WHERE s.id = 'home::{FEED_USER}' "
            f"AND fc.path = 'files/zz/{name}';"
        )
    )


CLEANUP = "/apps/rueckschau/cleanup"


def _stage_delete(tmp_path, ids, keeper, *more):
    """Stage weak shots of the library and their keeper; return the keeper.

    Each pair of ``more`` adds such a scene.
    """
    rows = [("library:all", "delete", *pair) for pair in ((ids, keeper), *more)]
    _stage_feed(tmp_path, [YEAR], rows)
    return keeper


def _shots(page):
    """Return the ids of the weak shots on the page Clean up."""
    return [int(q["fileId"][0]) for q in _previews(page, "Weak shot from ")]


def _clean(feed_user, keeper, trash=(), keep=(), headers=None, when=None):
    """Post one scene as the page does; return the answer."""
    if when is None:
        page = _feed_http(feed_user, CLEANUP)[1]
        when = re.search(r'data-time="(\d+)"', page)[1]
    status, body = _http(
        CLEANUP,
        {"time": when, "keeper": keeper, "trash[]": trash, "keep[]": keep},
        user=FEED_USER,
        password=feed_user["password"],
        headers=headers,
    )
    assert status == 200, body
    return json.loads(body)


def _undo(feed_user, done):
    data = {"trashed[]": done["trashed"], "kept[]": done["kept"]}
    status, body = _feed_http(feed_user, f"{CLEANUP}/undo", data, csrf=True)
    assert status == 200, body
    return json.loads(body)


def _stays(done, why, count=1):
    """Assert that no file of a scene went, for one reason."""
    assert (done["trashed"], done["deleted"], done["kept"]) == ([], 0, [])
    assert f"{count} stayed: {why}." in done["text"]


def test_trash_keeps_photos_that_are_each_others_keeper(feed, feed_user, tmp_path):
    """Two candidates that keep each other stay, and so does one that keeps itself."""
    a, b, c = (_own_file(feed_user, f"each{n}.jpg") for n in range(3))
    _stage_delete(tmp_path, [a], b, ([b], a), ([c], c))
    assert _shots(_feed_http(feed_user, CLEANUP)[1]) == [b, a]
    _stays(_clean(feed_user, c, [c]), "the better photo would go too")
    assert _clean(feed_user, b, [a])["trashed"] == [a]
    _stays(_clean(feed_user, a, [b]), "no longer in this list")
    assert [_path(i) for i in (b, c)] == ["files/zz/each1.jpg", "files/zz/each2.jpg"]


def test_trash_keeps_a_candidate_whose_keeper_is_gone(feed, feed_user, tmp_path):
    """A weak shot stays while the best shot of its scene is gone."""
    d = feed["d"]
    keeper = _stage_delete(tmp_path, [d], _own_file(feed_user, "k.jpg"))
    path = f"/remote.php/dav/files/{FEED_USER}/zz/k.jpg"
    assert _feed_http(feed_user, path, method="DELETE")[0] == 204
    assert _shots(_feed_http(feed_user, CLEANUP)[1]) == []
    _stays(_clean(feed_user, keeper, [d]), "the better photo is gone")
    assert _path(d) == "files/zz/d.jpg"


def test_trash_keeps_a_photo_in_an_album(feed, feed_user, tmp_path):
    """A weak shot in an album of the user stays, and the page says why."""
    photo, other = _own_file(feed_user, "al.jpg"), _own_file(feed_user, "al2.jpg")
    keeper = _own_file(feed_user, "alk.jpg")
    rows = [
        ("year:1999", "best", [photo]),
        ("library:all", "delete", [photo, other], keeper),
    ]
    _stage_feed(tmp_path, [YEAR], rows)
    data = {"action": "album", "ids[]": [photo], "album": "Keep 1999"}
    assert _post(feed_user, VIEW.format("best"), data)[1]["done"] == ["1"]
    page = _feed_http(feed_user, CLEANUP)[1]
    assert "Kept: in an album" in page
    assert re.findall(r'value="(\d+)"[^>]* disabled>', page) == [str(photo)]
    _stays(_clean(feed_user, keeper, [photo]), "in an album")
    assert _path(photo) == "files/zz/al.jpg"


def test_trash_keeps_a_photo_in_an_album_of_another_user(feed, feed_user, tmp_path):
    """A shared album of another user can hold the photo; it stays there."""
    photo = _own_file(feed_user, "other.jpg")
    keeper = _stage_delete(tmp_path, [photo], _own_file(feed_user, "otherk.jpg"))
    _write_sql(
        'WITH a AS (INSERT INTO oc_photos_albums (name, "user", created, location, '
        f"last_added_photo) VALUES ('zz other', '{USER}', 0, '', 0) "
        "RETURNING album_id) INSERT INTO oc_photos_albums_files "
        f"(album_id, file_id, added, owner) SELECT album_id, {photo}, 0, "
        f"'{FEED_USER}' FROM a;"
    )
    try:
        done = _clean(feed_user, keeper, [photo])
    finally:
        _write_sql(
            f"DELETE FROM oc_photos_albums_files WHERE file_id = {photo}; "
            f"DELETE FROM oc_photos_albums WHERE \"user\" = '{USER}' "
            "AND name = 'zz other';"
        )
    _stays(done, "in an album")
    assert _path(photo) == "files/zz/other.jpg"


def test_trash_keeps_a_favorite_of_another_user(feed, feed_user, tmp_path):
    """A user who sees the photo through a share can like it; it stays."""
    photo = _own_file(feed_user, "liked.jpg")
    keeper = _stage_delete(tmp_path, [photo], _own_file(feed_user, "likedk.jpg"))
    _write_sql(
        "WITH c AS (INSERT INTO oc_vcategory (uid, type, category) "
        "VALUES ('zz-other', 'files', '_$!<Favorite>!$_') RETURNING id) "
        "INSERT INTO oc_vcategory_to_object (objid, categoryid, type) "
        f"SELECT {photo}, id, 'files' FROM c;"
    )
    try:
        done = _clean(feed_user, keeper, [photo])
    finally:
        _write_sql(
            "DELETE FROM oc_vcategory_to_object o USING oc_vcategory c "
            "WHERE c.id = o.categoryid AND c.uid = 'zz-other'; "
            "DELETE FROM oc_vcategory WHERE uid = 'zz-other';"
        )
    _stays(done, "favorite")
    assert _path(photo) == "files/zz/liked.jpg"


def test_only_an_admin_with_a_token_sets_the_protected_folders(feed_user):
    """A user of the feed gets 403; a post without the token gets 412."""
    path, data = "/apps/rueckschau/protected", {"folders": "/zz"}
    assert _feed_http(feed_user, path, data, csrf=True)[0] == 403
    assert _http(path, data, csrf=False)[0] == 412
    assert not _occ(
        "config:app:get", "--default-value=", "rueckschau", "protected_folders"
    ).strip()


def test_the_admin_page_names_a_folder_that_no_user_has(feed_user):
    """A typing error protects nothing, so the page names it; the case is free."""
    try:
        for folders, named in (("/ZZ\n/zz/none\n/Zzz", "/zz/none, /Zzz"), ("/zz", "")):
            assert _http("/apps/rueckschau/protected", {"folders": folders})[0] == 303
            time.sleep(4)
            page = _admin_page()
            assert (f"protect nothing: {named}." in page) == (named != "")
            assert ("protect nothing" in page) == (named != "")
    finally:
        _occ("config:app:delete", "rueckschau", "protected_folders")
        time.sleep(4)


def test_trash_needs_the_albums(feed, feed_user, tmp_path):
    """Without Photos, no album check can run, so no weak shot goes."""
    _stage_delete(tmp_path, [feed["e"]], feed["c"])
    _occ("app:disable", "photos")
    time.sleep(4)
    try:
        status, page = _feed_http(feed_user, CLEANUP)
        done = _clean(feed_user, feed["c"], [feed["e"]])
    finally:
        _occ("app:enable", "photos")
        time.sleep(4)
    assert (status, _shots(page)) == (200, [])
    _stays(done, "the albums cannot be read")


def test_a_delete_for_good_is_reported(feed, feed_user, tmp_path):
    """A file that the trash does not keep counts as deleted, not as trashed."""
    photo, trashed = _own_file(feed_user, "gone.jpg"), _own_file(feed_user, "tr.jpg")
    keeper = _own_file(feed_user, "stays.jpg")
    _stage_delete(tmp_path, [photo, trashed], keeper)
    done = _clean(feed_user, keeper, [trashed])
    assert (done["trashed"], done["deleted"]) == ([trashed], 0)
    done = _clean(feed_user, keeper, [photo], headers={"X-NC-Skip-Trashbin": "true"})
    assert (done["trashed"], done["deleted"]) == ([], 1)
    assert "1 gone for good: the trash could not keep them." in done["text"]
    assert _trashed() == [trashed, photo]
    assert _path(photo) == ""


def test_a_failed_delete_leaves_the_file(feed, feed_user, tmp_path):
    """A file that the delete cannot remove stays and its id is refused."""
    path = f"/remote.php/dav/files/{FEED_USER}/zz/ro"
    assert _feed_http(feed_user, path, method="MKCOL")[0] == 201
    photo = _own_file(feed_user, "ro/x.jpg")
    keeper = _stage_delete(tmp_path, [photo], _own_file(feed_user, "rok.jpg"))
    data = "$(php /var/www/html/occ config:system:get datadirectory)"
    folder = f"{data}/{FEED_USER}/files/zz/ro"
    assert www(f'chmod 555 "{folder}"').returncode == 0
    try:
        done = _clean(feed_user, keeper, [photo])
    finally:
        assert www(f'chmod 755 "{folder}"').returncode == 0
    _stays(done, "the trash did not take the file")
    assert psql(f"SELECT path FROM oc_filecache WHERE fileid = {photo};").strip() == (
        "files/zz/ro/x.jpg"
    )


def _trashed():
    """Return the ids of the trash records, all of one feed, in their order."""
    rows = [r.split("\t")[1] for r in _decisions() if r.startswith("photo-trashed\t")]
    assert len({row.split(":")[0] for row in rows}) <= 1
    return sorted((int(row.split(":")[1]) for row in rows), reverse=True)


def _path(fileid):
    """Return the path of a file in the file cache, empty when it is gone."""
    return psql(f"SELECT path FROM oc_filecache WHERE fileid = {fileid};").strip()


def _replace(feed_user, name):
    """Write zz/<name> again with the old time that a sync client keeps."""
    status, _ = _http(
        f"/remote.php/dav/files/{FEED_USER}/zz/{name}",
        b"changed",
        csrf=False,
        user=FEED_USER,
        password=feed_user["password"],
        method="PUT",
        headers={"X-OC-Mtime": "946684800"},
    )
    assert status == 204


def test_a_trashed_candidate_restores(feed, feed_user, tmp_path):
    """The trash needs the CSRF check, and a trashed shot comes back.

    It comes back to the page with the next feed files, whose first trash
    drops the records of the old feed.
    """
    photo, keeper = _own_file(feed_user, "rs.jpg"), _own_file(feed_user, "rsk.jpg")
    other = _own_file(feed_user, "rso.jpg")
    _stage_delete(tmp_path, [photo], keeper)
    data = {"keeper": keeper, "trash[]": [photo]}
    for path in (CLEANUP, f"{CLEANUP}/undo"):
        assert _feed_http(feed_user, path, data)[0] == 412
    assert _path(photo) == "files/zz/rs.jpg"
    assert _clean(feed_user, keeper, [photo])["trashed"] == [photo]
    name = _path(photo).rsplit("/", 1)[1]
    assert name.startswith("rs.jpg.d")
    base = f"/remote.php/dav/trashbin/{FEED_USER}"
    status, _ = _http(
        f"{base}/trash/{name}",
        csrf=False,
        user=FEED_USER,
        password=feed_user["password"],
        method="MOVE",
        headers={"Destination": URL + f"{base}/restore/{name}"},
    )
    assert status == 201
    assert _path(photo) == "files/zz/rs.jpg"
    assert _shots(_feed_http(feed_user, CLEANUP)[1]) == []
    assert _trashed() == [photo]
    time.sleep(1)
    _stage_delete(tmp_path, [photo, other], keeper)
    assert _shots(_feed_http(feed_user, CLEANUP)[1]) == [photo, other]
    assert _clean(feed_user, keeper, [other])["trashed"] == [other]
    assert _trashed() == [other]


def test_photos_of_one_name_all_go_to_the_trash(feed, feed_user, tmp_path):
    """The trash deletes a file of the same name and second for good.

    So the deletes of one click wait for the next second, and a second click
    meanwhile gets an error.
    """
    folders = ("one", "two", "three", "four")
    for name in folders:
        path = f"/remote.php/dav/files/{FEED_USER}/zz/{name}"
        assert _feed_http(feed_user, path, method="MKCOL")[0] == 201
    photos = [_own_file(feed_user, f"{name}/same.jpg") for name in folders]
    keeper = _stage_delete(tmp_path, photos, _own_file(feed_user, "samek.jpg"))

    def _click(seconds):
        time.sleep(seconds)
        return _clean(feed_user, keeper, photos)

    with ThreadPoolExecutor() as pool:
        first, second = pool.map(_click, (0, 1))
    assert first["trashed"] == photos
    assert "still running" in second["error"]
    paths = {_path(photo) for photo in photos}
    assert len(paths) == 4
    assert all(p.startswith("files_trashbin/files/same.jpg.d") for p in paths)


LIVE = (
    '<d:propertyupdate xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:set>'
    "<d:prop><nc:metadata-files-live-photo>{}</nc:metadata-files-live-photo></d:prop>"
    "</d:set></d:propertyupdate>"
)


def test_live_photos_of_one_name_all_go_to_the_trash(feed, feed_user, tmp_path):
    """Nextcloud deletes and restores the video of a Live Photo with the photo.

    The videos have one name, the photos do not.
    """
    photos, videos = [], []
    for ext in ("HEIC", "heif", "jpeg", "jpg"):
        path = f"/remote.php/dav/files/{FEED_USER}/zz/live{ext}"
        assert _feed_http(feed_user, path, method="MKCOL")[0] == 201
        photo = _own_file(feed_user, f"live{ext}/l.{ext}")
        video = _own_file(feed_user, f"live{ext}/l.MOV")
        for name, peer in ((f"l.{ext}", video), ("l.MOV", photo)):
            body = LIVE.format(peer).encode()
            code = _feed_http(feed_user, f"{path}/{name}", body, method="PROPPATCH")[0]
            assert code == 207
        photos.append(photo)
        videos.append(video)
    keeper = _stage_delete(tmp_path, photos, _own_file(feed_user, "livek.jpg"))
    done = _clean(feed_user, keeper, photos)
    assert done["trashed"] == photos
    paths = {_path(video) for video in videos}
    assert len(paths) == 4
    assert all(p.startswith("files_trashbin/files/l.MOV.d") for p in paths)
    assert all(_path(photo).startswith("files_trashbin/files/l.") for photo in photos)
    assert _undo(feed_user, done)["lost"] == 0
    assert all(_path(i).startswith("files/zz/live") for i in photos + videos)


@pytest.mark.parametrize(
    ("form", "value", "shown"),
    [
        (True, "/zz/pru\u0308f/\n", "/zz/prüf"),
        (True, "/", "/"),
        (True, "/a/../b", "/"),
        (False, json.dumps([" ZZ//pru\u0308f/"]), "/ZZ/prüf"),
        (False, json.dumps([["/a"]]), "/"),
        (False, "/a", "/"),
    ],
    ids=["form", "form-all", "form-dots", "occ", "occ-list", "occ-text"],
)
def test_trash_keeps_a_photo_in_a_protected_folder(
    feed, feed_user, tmp_path, request, form, value, shown
):
    """A candidate below a protected folder stays, however an admin writes it.

    The umlaut is decomposed, as macOS writes it. A value that is no list
    of plain paths protects all files. The admin page shows what counts.
    """
    path = f"/remote.php/dav/files/{FEED_USER}/zz/pr%C3%BCf"
    assert _feed_http(feed_user, path, method="MKCOL")[0] in {201, 405}
    name = request.node.callspec.id + ".jpg"
    photo = _own_file(feed_user, f"prüf/{name}")
    keeper = _stage_delete(tmp_path, [photo], _own_file(feed_user, name))
    try:
        if form:
            assert _http("/apps/rueckschau/protected", {"folders": value})[0] == 303
        else:
            app_value = "rueckschau", "protected_folders"
            _occ("config:app:set", *app_value, f"--value={value}")
            time.sleep(4)
        admin = _http("/settings/admin/rueckschau")[1]
        page = _feed_http(feed_user, CLEANUP)[1]
        done = _clean(feed_user, keeper, [photo])
    finally:
        _occ("config:app:delete", "rueckschau", "protected_folders")
        time.sleep(4)
    assert f">{shown}</textarea>" in admin
    assert "0 scenes · 0 weak shots" in _text(page)
    _stays(done, "in a protected folder")
    assert _path(photo) == f"files/zz/prüf/{name}"


TRASH_SIZE = "files_trashbin", "trashbin_size"


@pytest.mark.parametrize(
    ("limit", "unlimit"),
    [
        (("user:setting", FEED_USER, *TRASH_SIZE, "1"),
         ("user:setting", FEED_USER, *TRASH_SIZE, "--delete")),
        (("config:app:set", *TRASH_SIZE, "--value=1"),
         ("config:app:delete", *TRASH_SIZE)),
    ],
    ids=["user", "app"],
)  # fmt: skip
def test_a_file_larger_than_the_trash_takes_stays(
    feed, feed_user, tmp_path, limit, unlimit
):
    """A file at the trash size limit stays; a delete would remove it for good.

    The web process caches app values for 3 s, so the test waits after each change.
    """
    photo = _own_file(feed_user, f"big-{limit[0].replace(':', '-')}.jpg")
    _stage_delete(tmp_path, [photo], feed["c"])
    _occ(*limit)
    time.sleep(4)
    try:
        done = _clean(feed_user, feed["c"], [photo])
    finally:
        _occ(*unlimit)
        time.sleep(4)
    _stays(done, "larger than the trash takes")
    assert _path(photo).startswith("files/zz/big-")


def test_a_candidate_changed_since_the_run_stays(feed, feed_user, tmp_path):
    """A shot with other content than in the run is refused; the others go."""
    photo, other = _own_file(feed_user, "ch.jpg"), _own_file(feed_user, "ch2.jpg")
    keeper = _own_file(feed_user, "chk.jpg")
    _stage_delete(tmp_path, [photo, other], keeper)
    _replace(feed_user, "ch.jpg")
    done = _clean(feed_user, keeper, [photo, other])
    assert done["trashed"] == [other]
    assert "1 stayed: changed since last night." in done["text"]
    assert done["kept"] == [keeper]
    assert _path(photo) == "files/zz/ch.jpg"
    assert _path(other).startswith("files_trashbin/files/ch2.jpg.")


def test_a_changed_keeper_keeps_its_candidates(feed, feed_user, tmp_path):
    """A keeper with other content than in the run stops its scene."""
    photo, keeper = _own_file(feed_user, "ck.jpg"), _own_file(feed_user, "ckk.jpg")
    _stage_delete(tmp_path, [photo], keeper)
    _replace(feed_user, "ckk.jpg")
    _stays(_clean(feed_user, keeper, [photo]), "changed since last night")
    assert _path(photo) == "files/zz/ck.jpg"


def test_the_page_shows_a_scene_by_time_with_its_keeper(feed, feed_user, tmp_path):
    """The shots go by time, and the form names the keeper for the click."""
    early, late = _own_file(feed_user, "tm1.jpg"), _own_file(feed_user, "tm2.jpg")
    keeper = _own_file(feed_user, "tmk.jpg")
    taken = ["1999-05-01 12:00:09", "1999-05-01 11:58:01"]
    rows = [("library:all", "delete", [late, early], keeper)]
    _stage_feed(tmp_path, [YEAR], rows, taken)
    page = _feed_http(feed_user, CLEANUP)[1]
    assert _shots(page) == [early, late]
    assert re.findall(r'data-keeper="(\d+)"', page) == [str(keeper)]
    [best] = _previews(page, "The photo that stays")
    assert best["fileId"] == [str(keeper)]
    assert ">1 May 1999, 11:58<" in page
    assert "Trash 2 weak shots" in _text(page)


def test_a_repeated_id_goes_once(feed, feed_user, tmp_path):
    """The same id twice in one post counts once."""
    photo, keeper = _own_file(feed_user, "rep.jpg"), _own_file(feed_user, "repk.jpg")
    _stage_delete(tmp_path, [photo], keeper)
    assert _clean(feed_user, keeper, [photo, photo])["trashed"] == [photo]
    assert _path(photo).startswith("files_trashbin/files/rep.jpg.")


def test_nothing_goes_without_the_trash_app(feed, feed_user, tmp_path):
    """With the trash app disabled every weak shot stays."""
    photo, keeper = _own_file(feed_user, "off.jpg"), _own_file(feed_user, "offk.jpg")
    _stage_delete(tmp_path, [photo], keeper)
    _occ("app:disable", "files_trashbin")
    time.sleep(4)
    try:
        done = _clean(feed_user, keeper, [photo])
    finally:
        _occ("app:enable", "files_trashbin")
        time.sleep(4)
    _stays(done, "your trash is off")
    assert _path(photo) == "files/zz/off.jpg"


def test_a_click_moves_only_the_shots_of_its_scene(feed, feed_user, tmp_path):
    """An id of another scene, of a best photo or of an old list stays."""
    names = ("s1", "s2", "s1k", "s2k")
    one, two, first, second = (_own_file(feed_user, f"{n}.jpg") for n in names)
    data = {"action": "favorite", "ids[]": [feed["f"]]}
    rows = [
        ("year:1999", "best", [feed["f"]]),
        (TRIP_ID, "best", [one]),
        ("library:all", "delete", [one, feed["f"]], first),
        ("library:all", "delete", [two], second),
    ]
    trip = YEAR | {"id": TRIP_ID, "scope": "trips", "by": "trip", "key": "1999-05-01"}
    _stage_feed(tmp_path, [YEAR, trip], rows)
    assert _post(feed_user, VIEW.format("best"), data)[1]["done"] == ["1"]
    stale = _clean(feed_user, first, [one], when=1)
    assert "nothing moved" in stale["error"]
    done = _clean(feed_user, first, [one, two, feed["f"], feed["a"], second])
    assert done["trashed"] == [one]
    assert "4 stayed: no longer in this list, favorite." in done["text"]
    assert _path(one).startswith("files_trashbin/files/s1.jpg.d")
    assert [_path(i) for i in (two, second)] == ["files/zz/s2.jpg", "files/zz/s2k.jpg"]
    assert (
        psql(
            "SELECT count(*) FROM oc_activity "
            f"WHERE subject = 'deleted_self' AND object_id = {one};"
        ).strip()
        == "1"
    )
    assert _shots(_feed_http(feed_user, CLEANUP)[1]) == [two]
    page = _feed_http(feed_user, f"/apps/rueckschau/feed/{TRIP_ID}/best")[1]
    assert _ids(page) == []
    assert _trashed() == [one]


def test_a_kept_shot_never_comes_back(feed, feed_user, tmp_path):
    """The keeper and the kept shots stay kept when another shot becomes the best."""
    names = ("k1", "k2", "k3", "kk", "k4")
    one, two, three, keeper, late = (_own_file(feed_user, f"{n}.jpg") for n in names)
    _stage_delete(tmp_path, [one, two, three], keeper)
    done = _clean(feed_user, keeper, [one], keep=[two])
    assert (done["trashed"], sorted(done["kept"])) == ([one], sorted([keeper, two]))
    _stage_delete(tmp_path, [keeper, two, late], three)
    assert _shots(_feed_http(feed_user, CLEANUP)[1]) == [late]
    done = _clean(feed_user, three, keep=[late])
    assert (done["trashed"], sorted(done["kept"])) == ([], sorted([three, late]))
    assert "Kept all." in done["text"]
    assert _shots(_feed_http(feed_user, CLEANUP)[1]) == []
    assert _undo(feed_user, done)["lost"] == 0
    assert _shots(_feed_http(feed_user, CLEANUP)[1]) == [late]


def test_undo_brings_the_files_back_and_replaces_none(feed, feed_user, tmp_path):
    """The files get their ids and folders back; a new file of the name stays."""
    one, two = _own_file(feed_user, "u1.jpg"), _own_file(feed_user, "u2.jpg")
    keeper = _stage_delete(tmp_path, [one, two], _own_file(feed_user, "uk.jpg"))
    done = _clean(feed_user, keeper, [one, two])
    assert done["trashed"] == [one, two]
    new = _own_file(feed_user, "u2.jpg")
    answer = _undo(feed_user, done)
    assert answer == {"lost": 0, "text": "Undone."}
    assert (_path(one), _path(new)) == ("files/zz/u1.jpg", "files/zz/u2.jpg")
    assert re.fullmatch(r"files/zz/u2.*\.jpg", _path(two))
    assert _path(two) != _path(new)
    assert _decisions() == []
    assert _shots(_feed_http(feed_user, CLEANUP)[1]) == [one, two]
    done = _clean(feed_user, keeper, [one])
    _occ("trashbin:cleanup", FEED_USER)
    assert _undo(feed_user, done)["lost"] == 1


def test_a_long_list_goes_on_after_the_last_scene(feed, feed_user, tmp_path):
    """A page has twelve scenes, the largest first, and a link to the rest."""
    ids = [_own_file(feed_user, f"p{n}.jpg") for n in range(27)]
    scenes = [([ids[n]], ids[n + 13]) for n in range(12)]
    _stage_delete(tmp_path, [ids[25], ids[26]], ids[12], *scenes)
    page = _feed_http(feed_user, CLEANUP)[1]
    assert "Up to 13 scenes · 14 weak shots" in _text(page)
    assert _shots(page) == [ids[25], ids[26], *ids[:11]]
    [more] = re.findall(r'href="([^"]*cleanup\?after=[^"]*)"', page)
    page = _feed_http(feed_user, html.unescape(more))[1]
    assert _shots(page) == [ids[11]]
    assert "after=" not in page


def _narrow(feed_user, folders):
    path, data = "/apps/rueckschau/folders", {"folders": folders}
    status, body = _feed_http(feed_user, path, data, csrf=True)
    assert status == 200, body
    return json.loads(body)


def test_the_library_shows_the_chosen_folders(feed, feed_user, tmp_path):
    """Chosen folders narrow the views of the library and no other result."""
    path = f"/remote.php/dav/files/{FEED_USER}/zz/narrow"
    assert _feed_http(feed_user, path, method="MKCOL")[0] == 201
    weak, best, new = (_own_file(feed_user, f"narrow/{n}.jpg") for n in range(3))
    a, b, c, d = (feed[n] for n in "abcd")
    library = YEAR | {"id": "library:all", "scope": "library", "by": "library",
                      "key": "all", "open": True, "photos": 7}  # fmt: skip
    rows = [
        ("year:1999", "best", [a, best]),
        ("library:all", "picks", [a, b]),
        ("library:all", "best", [a, b, new, best]),
        ("library:all", "delete", [d], c),
        ("library:all", "delete", [weak], best),
    ]
    _stage_feed(tmp_path, [YEAR, library], rows)
    picks = "/apps/rueckschau/feed/library:all/picks"
    page = _feed_http(feed_user, FEED_PAGE)[1]
    assert page.index("<h3>Best of everything</h3>") < page.index("<h3>Clean up</h3>")
    assert page.index("<h3>Clean up</h3>") < page.index("<h3>Year 1999</h3>")
    assert "Up to 2 scenes · 2 weak shots" in _text(page)
    assert "Clean up" not in _feed_http(feed_user, f"{FEED_PAGE}?scope=year")[1]
    assert _ids(_feed_http(feed_user, picks)[1]) == [str(a), str(b)]
    try:
        assert "/zz/none" in _narrow(feed_user, "/zz\n/zz/none")["error"]
        assert "error" in _narrow(feed_user, "/zz/./narrow")
        assert sorted(_shots(_feed_http(feed_user, CLEANUP)[1])) == sorted([d, weak])
        assert _narrow(feed_user, "zz/narrow/") == []
        assert "Up to 1 scene · 1 weak shot" in _text(
            _feed_http(feed_user, FEED_PAGE)[1]
        )
        assert _shots(_feed_http(feed_user, CLEANUP)[1]) == [weak]
        assert _ids(_feed_http(feed_user, picks)[1]) == [str(new), str(best)]
        assert "Picks 2" in _text(_feed_http(feed_user, picks)[1])
        _stays(_clean(feed_user, c, [d]), "no longer in this list")
        page = _feed_http(feed_user, VIEW.format("best"))[1]
        assert _ids(page) == [str(a), str(best)]
    finally:
        assert _narrow(feed_user, "") == []
    assert "Up to 2 scenes · 2 weak shots" in _text(_feed_http(feed_user, FEED_PAGE)[1])
