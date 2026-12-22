"""The Nextcloud app and host/rueckschau-bridge.sh against a Nextcloud stack.

Runs only with ``RUECKSCHAU_DEVSTACK=1``, the app enabled, and
``RUECKSCHAU_TEST_PASSWORD`` for the admin ``RUECKSCHAU_TEST_USER`` (admin) at
``RUECKSCHAU_URL`` (http://localhost). The containers come from the same
variables as in test_host.py. The tests restore the status file of the app
and leave no request, no report and no photos or summary file behind. The
album test makes albums of the user with the names of the year 1999 and
deletes them again; the Photos app must be enabled. The 403 test needs
``RUECKSCHAU_TEST_NONADMIN`` and ``RUECKSCHAU_TEST_NONADMIN_PASSWORD`` and skips
without them. The request tests skip while ``rueckschau-request.path``
is active, because the path unit takes each request at once. The feed
tests make the user ``zz-feed-test`` with a random password and six own
files, and delete the user at the end.
"""

import base64
import concurrent.futures
import html
import json
import os
import re
import secrets
import shutil
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

import pytest
from conftest import REPO, psql, www

pytestmark = pytest.mark.skipif(
    os.environ.get("RUECKSCHAU_DEVSTACK") != "1", reason="needs RUECKSCHAU_DEVSTACK=1"
)
PODMAN = os.environ.get("RUECKSCHAU_PODMAN", "podman")
APP = os.environ.get("RUECKSCHAU_APP_CONTAINER", "nextcloud-app")
URL = os.environ.get("RUECKSCHAU_URL", "http://localhost").rstrip("/")
USER = os.environ.get("RUECKSCHAU_TEST_USER", "admin")
BRIDGE = REPO / "host" / "rueckschau-bridge.sh"
REPORT = "zz-test"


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
    auth = base64.b64encode(f"{user}:{password}".encode()).decode()
    headers = {"Authorization": f"Basic {auth}", **(headers or {})}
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


def _run(target: str, csrf: bool = True) -> int:
    return _http("/apps/rueckschau/run", {"target": target}, csrf)[0]


@pytest.fixture(scope="module")
def enabled(bridge_dir):
    """Fail early unless the app is enabled on the stack."""
    apps = json.loads(_occ("app:list", "--output=json"))
    if "rueckschau" not in apps["enabled"]:
        pytest.fail("enable the app first: occ app:enable rueckschau")
    return bridge_dir


@pytest.fixture
def idle(enabled):
    """Leave a finished run, no request and no temporary file around the test."""
    _bridge("request")
    assert _bridge("status", "1999", "done").returncode == 0
    www('rm -f "$1/status-feed.json"', enabled)
    yield enabled
    _bridge("request")
    www(
        'rm -f "$1/status-feed.json" "$1/report-$2.txt" "$1"/trips-199[89].txt '
        '"$1"/photos-199[789].tsv "$1"/photos-999[789].tsv '
        '"$1"/summary-199[789].json "$1"/summary-999[789].json '
        '"$1"/tripphotos-199[789].tsv "$1"/tripphotos-999[789].tsv',
        enabled,
        REPORT,
    )
    names = www('ls -A "$1"', enabled).stdout.split()
    temporary = [
        n
        for n in names
        if n.startswith(("request.", "status.json.", "status-feed.json."))
        or ".txt." in n
        or ".tsv." in n
        or ".json." in n
    ]
    assert temporary == []


@pytest.fixture
def unwatched():
    """Skip while rueckschau-request.path is active: it takes each request at once."""
    if shutil.which("systemctl") is None:
        return
    watching = subprocess.run(
        ["systemctl", "is-active", "--quiet", "rueckschau-request.path"], check=False
    )
    if watching.returncode == 0:
        pytest.skip(
            "rueckschau-request.path takes the requests; stop it for these tests"
        )


@pytest.mark.usefixtures("unwatched")
def test_request_reaches_the_bridge_once(idle):
    """A run is requested once; the bridge reads it and removes it."""
    assert _run("1999") == 303
    assert _run("evaluate") == 409
    read = _bridge("request")
    assert read.returncode == 0
    assert read.stdout == "1999\n"
    assert _bridge("request").returncode == 2
    assert _run("evaluate") == 303
    assert _bridge("request").stdout == "evaluate\n"


@pytest.mark.usefixtures("unwatched")
def test_concurrent_requests_publish_one(idle):
    """Of 2 requests at the same time, exactly one is published whole."""
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        codes = sorted(pool.map(_run, ["1999", "evaluate"]))
    assert codes == [303, 409]
    assert _bridge("request").stdout in {"1999\n", "evaluate\n"}


@pytest.mark.usefixtures("unwatched")
def test_withdraw_removes_the_request(idle):
    """A withdrawn request is gone; withdraw needs the CSRF check too."""
    assert _run("1999") == 303
    assert _http("/apps/rueckschau/withdraw", {}, csrf=False)[0] == 412
    assert _http("/apps/rueckschau/withdraw", {})[0] == 303
    assert _bridge("request").returncode == 2
    assert _run("evaluate") == 303


@pytest.mark.usefixtures("unwatched")
@pytest.mark.parametrize("target", ["", "19999", "2024; reboot", "../x"])
def test_bad_target_is_refused(idle, target):
    """Anything but a year or evaluate is refused and requests nothing."""
    assert _run(target) == 400
    assert _bridge("request").returncode == 2


@pytest.mark.usefixtures("unwatched")
def test_unwritable_directory_is_no_busy_run(idle):
    """A bridge directory that the app cannot write gives 500, not 409."""
    www('chmod 0550 "$1"', idle)
    try:
        assert _run("1999") == 500
    finally:
        www('chmod 0750 "$1"', idle)
    assert _bridge("request").returncode == 2


@pytest.mark.usefixtures("unwatched")
def test_post_needs_the_csrf_check(idle):
    """A request without the token or the OCS header is refused."""
    assert _run("1999", csrf=False) == 412
    assert _bridge("request").returncode == 2


@pytest.mark.usefixtures("unwatched")
@pytest.mark.parametrize("state", ["running", "ranked"])
def test_working_run_refuses_until_stale(idle, state):
    """A working run blocks requests; one older than the run limit does not."""
    assert _bridge("status", "1999", state).returncode == 0
    assert _run("1999") == 409
    old = int(time.time()) - 38 * 3600
    status = {"target": "1999", "state": state, "time": old, "detail": ""}
    www('cat >"$1/status.json"', idle, stdin=json.dumps(status))
    assert "counts as stale" in _http("/settings/admin/rueckschau")[1]
    assert _run("1999") == 303


@pytest.mark.usefixtures("unwatched")
def test_feed_status_keeps_the_status_of_the_last_run(idle):
    """The nightly feed keeps a failed year run on the page; a busy feed blocks."""
    assert _bridge("status", "1999", "failed").returncode == 0
    assert _bridge("status", "feed", "running").returncode == 0
    assert _run("1999") == 409
    assert _bridge("status", "feed", "done", "2 users in 1 min").returncode == 0
    page = _http("/settings/admin/rueckschau")[1]
    assert "Year 1999</strong>: failed" in page
    assert "Feed of the users</strong>: done" in page
    assert page.index("Year 1999</strong>") < page.index("Feed of the users</strong>")
    assert "journalctl -u rueckschau@1999" in page


def test_page_shows_status_and_report(idle, tmp_path):
    """The settings page shows the last status and the backtest reports."""
    assert _bridge("status", "1999", "done", "3 added, 1 removed").returncode == 0
    (tmp_path / "report.txt").write_text("recall@2fav <test & report>\n")
    assert _bridge("report", REPORT, str(tmp_path / "report.txt")).returncode == 0
    code, page = _http("/settings/admin/rueckschau")
    assert code == 200
    assert "3 added, 1 removed" in page
    assert (
        "rueckschau-1999</code> and the album <code>Rückschau 1999</code> hold" in page
    )
    assert f"variant {REPORT}" in page
    assert "recall@2fav &lt;test &amp; report&gt;" in page
    assert 'name="requesttoken"' in page


def test_page_shows_the_trips(idle, tmp_path):
    """The trips tables show escaped under their year, the newest year first."""
    for year in ("1998", "1999"):
        (tmp_path / "trips.txt").write_text(f"Trips of {year}: 1.\n<Porto & Braga>\n")
        assert _bridge("trips", year, str(tmp_path / "trips.txt")).returncode == 0
    page = _http("/settings/admin/rueckschau")[1]
    assert "&lt;Porto &amp; Braga&gt;" in page
    newer = page.index("Trips in 1999, from the run of")
    assert newer < page.index("Trips in 1998, from the run of")


def test_page_skips_a_text_file_over_the_cap(idle):
    """A trips table over 1 MiB in the app data does not show on the page."""
    www('cat >"$1/trips-1998.txt"', idle, stdin="x" * (1024 * 1024 + 1))
    assert "Trips in 1998" not in _http("/settings/admin/rueckschau")[1]


def test_page_skips_a_fifo_in_the_app_data(idle):
    """A FIFO in place of a trips table does not hold up the page."""
    www('mkfifo "$1/trips-1998.txt"', idle)
    assert "Trips in 1998" not in _http("/settings/admin/rueckschau")[1]


def test_bridge_refuses_an_empty_trips_table(idle, tmp_path):
    """An empty trips file writes nothing."""
    (tmp_path / "empty.txt").write_text("")
    assert _bridge("trips", "1999", str(tmp_path / "empty.txt")).returncode == 2
    assert www('test -e "$1/trips-1999.txt"', idle).returncode == 1


PHOTO_HEADER = "fileid\tevent\ttrip\tmoment\tmotive\tscene\tscore\tslot\treason\n"
PHOTO_ROWS = (
    "11\t1\t-1\t0\t3\t5\t0.5\tkept\tfavorite kept\n"
    "12\t1\t-1\t1\t3\t5\t2.126\texploit\tbest of <b>3</b> & more\n"
    "13\t2\t0\t2\t\t6\t0.1\tempty\tno better pick\n"
)


def _seed_photos(
    tmp_path,
    year="1999",
    text=PHOTO_HEADER + PHOTO_ROWS,
    summary='{"trips": []}',
    trips=PHOTO_HEADER,
):
    files = {"photos.tsv": text, "summary.json": summary, "trips.tsv": trips}
    for name, content in files.items():
        (tmp_path / name).write_text(content)
    assert _bridge("photos", year, *(str(tmp_path / n) for n in files)).returncode == 0


def _previews(page, alt="Photo "):
    pattern = rf'src="([^"]*/core/preview\?[^"]*)"[^>]*alt="{alt}'
    return [
        urllib.parse.parse_qs(urllib.parse.urlparse(html.unescape(u)).query)
        for u in re.findall(pattern, page)
    ]


def _ids(page):
    return [q["fileId"][0] for q in _previews(page)]


def test_year_page_shows_the_photos(idle, tmp_path):
    """The year page lists a thumbnail, slot, score and escaped reason per photo."""
    _seed_photos(tmp_path)
    _seed_photos(tmp_path, "1998")
    code, page = _http("/apps/rueckschau/year/1999")
    assert code == 200
    previews = _previews(page)
    ids = [q["fileId"][0] for q in previews]
    assert ids == ["12", "11", "13"]
    assert all(
        q["x"] == ["256"] and q["y"] == ["256"] and q["a"] == ["1"] for q in previews
    )
    assert "2.13" in page
    assert "best of &lt;b&gt;3&lt;/b&gt; &amp; more" in page
    assert "kept: 1" in page
    assert "exploit: 1" in page
    assert "/apps/rueckschau/year/1998" in page


def test_index_shows_the_newest_valid_year(idle, tmp_path):
    """The start page shows the newest year whose file parses."""
    _seed_photos(tmp_path, "9997", PHOTO_HEADER + "21\t1\t-1\t0\t\t\t1\tkept\tx\n")
    _seed_photos(tmp_path, "9998")
    www('printf "fileid\\tslot\\n1\\tkept\\n" >"$1/photos-9999.tsv"', idle)
    page = _http("/apps/rueckschau/")[1]
    assert "11" in _ids(page)
    assert "21" not in _ids(page)


def test_pages_open_without_the_csrf_header(idle, tmp_path):
    """A browser request has no OCS header; the pages still answer 200."""
    _seed_photos(tmp_path)
    assert _http("/apps/rueckschau/", csrf=False)[0] == 200
    assert _http("/apps/rueckschau/year/1999", csrf=False)[0] == 200


def test_slot_filter_keeps_one_slot(idle, tmp_path):
    """?slot= keeps the photos of that slot; counts still show all slots."""
    _seed_photos(tmp_path)
    code, page = _http("/apps/rueckschau/year/1999?slot=exploit")
    assert code == 200
    assert "12" in _ids(page)
    assert "11" not in _ids(page)
    assert "13" not in _ids(page)
    assert "kept: 1" in page
    assert _ids(_http("/apps/rueckschau/year/1999?slot=nothing")[1]) == []


@pytest.mark.parametrize("year", ["1997", "abc", "19999"])
def test_year_without_a_file_is_not_found(idle, year):
    """A year with no photos file or no 4 digits gives 404."""
    assert _http(f"/apps/rueckschau/year/{year}")[0] == 404


def test_invalid_photos_file_is_not_found(idle, tmp_path):
    """A file with a wrong header that reached the directory is not shown."""
    www('printf "fileid\\tslot\\n1\\tkept\\n" >"$1/photos-1997.tsv"', idle)
    assert _http("/apps/rueckschau/year/1997")[0] == 404


def test_year_page_is_for_admins_only(idle, tmp_path):
    """A user outside the admin group gets 403, if the stack has one."""
    user = os.environ.get("RUECKSCHAU_TEST_NONADMIN")
    password = os.environ.get("RUECKSCHAU_TEST_NONADMIN_PASSWORD")
    if not (user and password):
        pytest.skip(
            "set RUECKSCHAU_TEST_NONADMIN and RUECKSCHAU_TEST_NONADMIN_PASSWORD"
        )
    _seed_photos(tmp_path)
    assert _http("/apps/rueckschau/year/1999", user=user, password=password)[0] == 403


@pytest.mark.parametrize(
    "args",
    [
        ("status", "1999", "done", 'a"b'),
        ("status", "1999", "paused"),
        ("status", "../x", "done"),
        ("report", "../x", "/dev/null"),
        ("trips", "evaluate", "/dev/null"),
        ("trips", "1999", "/nonexistent"),
        ("photos", "evaluate", "/dev/null", "/dev/null", "/dev/null"),
        ("photos", "1999", "/dev/null", "/dev/null", "/dev/null"),
    ],
)
def test_bridge_refuses_bad_values(idle, args):
    """The bridge writes nothing for a bad target, state, detail, variant or year."""
    assert _bridge(*args).returncode == 2


TRIP = "Reise 1999-05-01 bis 1999-05-03 (Testville)"
SUMMARY = json.dumps(
    {"trips": [{"start": "1999-05-01", "end": "1999-05-03", "place": "Testville"}]}
)


def _owned_ids():
    manifest = psql(
        (REPO / "sql" / "export.sql").read_text(), "-v", f"uid={USER}", "-v", "shares=0"
    )
    return sorted(int(line.split("\t")[0]) for line in manifest.splitlines())


def _albums():
    rows = psql(
        "SELECT a.album_id, a.name, coalesce(string_agg(f.file_id::text, ',' "
        "ORDER BY f.file_id), '') FROM oc_photos_albums a "
        "LEFT JOIN oc_photos_albums_files f USING (album_id) "
        f"WHERE a.user = '{USER}' AND (a.name = 'Rückschau 1999' "
        "OR a.name LIKE 'Reise 1999-%' OR a.name LIKE 'zz-test%') GROUP BY 1, 2;"
    )
    found = {}
    for row in rows.splitlines():
        album_id, name, files = row.split("\t")
        found[name] = (int(album_id), [int(i) for i in files.split(",") if i])
    return found


def _dav_album(method, name, destination=None):
    base = f"/remote.php/dav/photos/{USER}/albums/"
    headers = {}
    if destination:
        headers["Destination"] = URL + base + urllib.parse.quote(destination)
    status, _ = _http(base + urllib.parse.quote(name), method=method, headers=headers)
    assert status in (201, 204), (method, name, status)


def _photos_table(rows):
    return PHOTO_HEADER + "".join(
        f"{i}\t1\t{trip}\t0\t\t\t1\t{slot}\tx\n" for i, trip, slot in rows
    )


def _seed_albums(tmp_path, rows, trip_rows=None, summary=SUMMARY):
    if trip_rows is None:
        trip_rows = [row for row in rows if row[1] >= 0]
    _seed_photos(
        tmp_path, "1999", _photos_table(rows), summary, _photos_table(trip_rows)
    )


def _journal_albums(bridge_dir):
    found = www('cat "$1/journal.tsv" 2>/dev/null || true', bridge_dir)
    return [
        row.split("\t")[1:] for row in found.stdout.splitlines() if "\talbum:" in row
    ]


def _run_albums(year, year_ids, trip_ids):
    cmd = [PODMAN, "exec", "-i", "-u", "www-data", APP, "php", "/var/www/html/occ",
           "rueckschau:albums", USER, year]  # fmt: skip
    stdin = "".join(f"{i}\n" for i in [*year_ids, "", *trip_ids])
    return subprocess.run(cmd, input=stdin, capture_output=True, text=True, check=False)


def _picks(rows):
    return [i for i, _, slot in rows if slot != "empty"]


def _trip_picks(rows):
    return _picks([row for row in rows if row[1] >= 0])


def _add_foreign_file(album_id, file_id):
    db = os.environ.get("RUECKSCHAU_DB_CONTAINER", "nextcloud-db")
    sql = (
        "INSERT INTO oc_photos_albums_files (album_id, file_id, added, owner) "
        f"VALUES ({album_id}, {file_id}, 0, 'zz-test-other')"
    )
    cmd = [PODMAN, "exec", "-i", "-u", "postgres", db, "psql", "-U", "nextcloud",
           "-d", "nextcloud", "-v", "ON_ERROR_STOP=1", "-c", sql]  # fmt: skip
    subprocess.run(cmd, capture_output=True, text=True, check=True)


def test_albums_follow_the_picks(idle, tmp_path):
    """The year album and a trip album hold the picks; the app keeps to its own."""
    ids = _owned_ids()
    assert len(ids) >= 4, "the stack needs at least 4 indexed photos"
    a, b, c, d = ids[:4]
    year = "Rückschau 1999"
    albums = lambda: {n: f for n, (_, f) in _albums().items()}  # noqa: E731

    def run(rows):
        _seed_albums(tmp_path, rows)
        proc = _run_albums("1999", _picks(rows), _trip_picks(rows))
        assert proc.returncode == 0, proc.stdout + proc.stderr
        return proc.stdout.strip()

    try:
        rows = [(a, 0, "kept"), (b, 0, "exploit"), (c, -1, "exploit"), (d, 0, "empty")]
        assert run(rows) == "2 albums, 5 added, 0 removed, 0 skipped"
        assert albums() == {year: [a, b, c], TRIP: [a, b]}
        before = _journal_albums(idle)
        assert run(rows) == "2 albums, 0 added, 0 removed, 0 skipped"
        assert _journal_albums(idle) == before
        assert sorted(before[-2:]) == sorted(
            [[f"album:{year}", f"{a},{b},{c}", ""], [f"album:{TRIP}", f"{a},{b}", ""]]
        )

        _add_foreign_file(_albums()[TRIP][0], d)
        assert run(rows) == "2 albums, 0 added, 0 removed, 0 skipped"
        assert albums()[TRIP] == [a, b, d]

        _dav_album("MOVE", TRIP, "zz-test-renamed")
        rows = [(a, -1, "empty"), (b, 0, "kept"), (c, -1, "exploit"), (d, 0, "exploit")]
        assert run(rows) == "2 albums, 1 added, 2 removed, 0 skipped"
        assert albums() == {year: [b, c, d], "zz-test-renamed": [b, d]}

        old_id = _albums()[year][0]
        _dav_album("DELETE", year)
        assert run(rows) == "2 albums, 3 added, 0 removed, 0 skipped"
        assert _albums()[year][0] != old_id
        assert albums() == {year: [b, c, d], "zz-test-renamed": [b, d]}

        rows = [(a, -1, "empty"), (b, -1, "kept"), (c, -1, "exploit"), (d, -1, "empty")]
        assert run(rows) == "2 albums, 0 added, 2 removed, 0 skipped"
        assert albums() == {year: [b, c], "zz-test-renamed": [d]}

        _dav_album("DELETE", "zz-test-renamed")
        _occ("photos:albums:create", USER, TRIP)
        rows = [(a, 0, "kept"), (b, 0, "exploit"), (c, -1, "empty"), (d, -1, "empty")]
        assert run(rows) == "1 albums, 1 added, 1 removed, 1 skipped"
        assert albums() == {year: [a, b], TRIP: []}
    finally:
        for name in _albums():
            _dav_album("DELETE", name)
    assert _albums() == {}


def _trip_summary(start, place):
    return json.dumps(
        {"trips": [{"start": start, "end": "1999-05-03", "place": place}]}
    )


@pytest.mark.parametrize("start", ["1999-5-1", "1998-05-01"])
def test_albums_skip_a_trip_with_a_bad_date(idle, tmp_path, start):
    """A trip that starts on no date of the year makes no album; it is skipped."""
    a, b = _owned_ids()[:2]
    rows = [(a, 0, "kept"), (b, -1, "exploit")]
    _seed_albums(tmp_path, rows, summary=_trip_summary(start, "x"))
    try:
        proc = _run_albums("1999", [a, b], [a])
        assert proc.stdout.strip() == "1 albums, 2 added, 0 removed, 1 skipped"
        assert list(_albums()) == ["Rückschau 1999"]
    finally:
        for name in _albums():
            _dav_album("DELETE", name)


def test_albums_clean_the_place_name(idle, tmp_path):
    """The place loses control characters and slashes and is capped at 64 characters."""
    a = _owned_ids()[0]
    summary = _trip_summary("1999-05-01", "Foo/Bar\t  Baz " + "x" * 80)
    _seed_albums(tmp_path, [(a, 0, "kept")], summary=summary)
    try:
        assert _run_albums("1999", [a], [a]).returncode == 0
        (trip,) = [n for n in _albums() if n.startswith("Reise")]
        assert trip == "Reise 1999-05-01 bis 1999-05-03 (Foo Bar Baz " + "x" * 52 + ")"
    finally:
        for name in _albums():
            _dav_album("DELETE", name)


def test_trip_albums_follow_the_trips_collection(idle, tmp_path):
    """A trip album holds the picks of the trips collection, not those of the year."""
    a, b, c = _owned_ids()[:3]
    rows = [(a, -1, "kept"), (b, -1, "exploit")]
    _seed_albums(tmp_path, rows, [(c, 0, "exploit"), (a, 0, "kept"), (b, 0, "empty")])
    try:
        proc = _run_albums("1999", [a, b], [c, a])
        assert proc.stdout.strip() == "2 albums, 4 added, 0 removed, 0 skipped"
        found = {n: f for n, (_, f) in _albums().items()}
        assert found == {"Rückschau 1999": [a, b], TRIP: sorted([a, c])}
    finally:
        for name in _albums():
            _dav_album("DELETE", name)


@pytest.mark.parametrize(
    "case",
    ["other ids", "unknown trip", "stale summary", "pick outside the trips",
     "trip pick not given", "trip pick twice", "trip pick as a year pick"],
)  # fmt: skip
def test_albums_refuse_files_that_do_not_match(idle, tmp_path, case):
    """Picks that differ from the ids or point to a missing trip change nothing."""
    a, b = _owned_ids()[:2]
    year_rows, one = [(a, 1, "kept"), (b, -1, "exploit")], [(a, -1, "kept")]
    year = "the picks of photos-1999.tsv are not the year ids"
    once = "the picks of tripphotos-1999.tsv are not the trip ids, each once"
    trip = (
        "a pick of tripphotos-1999.tsv has a trip that summary-1999.json does not have"
    )
    cases = {
        "other ids": ([(a, 0, "kept"), (b, -1, "exploit")], None, [a], [a], SUMMARY,
                      year),
        "unknown trip": (year_rows, None, [a, b], [a], SUMMARY, trip),
        "stale summary": (year_rows, None, [a, b], [a], '{"trips": []}', trip),
        "pick outside the trips": (year_rows, one, [a, b], [a], SUMMARY, trip),
        "trip pick not given": (one, [(b, 0, "kept")], [a], [], SUMMARY, once),
        "trip pick twice": (one, [(b, 0, "kept"), (b, 0, "x")], [a], [b], SUMMARY,
                            once),
        "trip pick as a year pick": ([*one, (b, -1, "kept")], [(b, 0, "kept")], [a],
                                     [b], SUMMARY, year),
    }  # fmt: skip
    rows, trip_rows, year_ids, trip_ids, summary, message = cases[case]
    _seed_albums(tmp_path, rows, trip_rows, summary)
    before = _journal_albums(idle)
    proc = _run_albums("1999", year_ids, trip_ids)
    assert proc.returncode == 2
    assert message in proc.stdout + proc.stderr
    assert _albums() == {}
    assert _journal_albums(idle) == before


def test_albums_refuse_more_trips_than_days(idle, tmp_path):
    """A summary with more trips than a year has days makes no album."""
    a = _owned_ids()[0]
    trips = [{"start": "1999-05-01", "end": "1999-05-03", "place": "x"}] * 367
    _seed_albums(tmp_path, [(a, -1, "kept")], [], json.dumps({"trips": trips}))
    proc = _run_albums("1999", [a], [])
    assert proc.returncode == 2
    assert "more trips than a year has days" in proc.stdout + proc.stderr
    assert _albums() == {}


@pytest.mark.parametrize(
    ("year", "stdin", "message"),
    [("99", "1\n\n", "4 digits"), ("1999", "", "an empty line"),
     ("1999", "1\n", "an empty line"), ("1999", "x\n\n", "digits only"),
     ("1999", "1\n\nx\n", "digits only"),
     ("1999", "1\n" * 501 + "\n", "more than 500"),
     ("1996", "1\n\n" + "1\n" * 501, "no valid photos-1996.tsv"),
     ("1996", "1\n\n", "no valid photos-1996.tsv")],
)  # fmt: skip
def test_albums_command_rejects_bad_input(idle, year, stdin, message):
    """A bad year, bad ids or a year without its 3 files exits 2."""
    cmd = [PODMAN, "exec", "-i", "-u", "www-data", APP, "php", "/var/www/html/occ",
           "rueckschau:albums", USER, year]  # fmt: skip
    proc = subprocess.run(cmd, input=stdin, capture_output=True, text=True, check=False)
    assert proc.returncode == 2
    assert message in proc.stdout + proc.stderr
    assert _albums() == {}


FEED_USER = "zz-feed-test"
FEED_FILES = ("a", "b", "c", "d", "e", "f")
FOREIGN = 2_000_000_000
TRIP_ID = "trips:1999-05-01"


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

    feed_user holds the password, and the user name when it is not FEED_USER.
    """
    name = feed_user.get("user", FEED_USER)
    auth = base64.b64encode(f"{name}:{feed_user['password']}".encode()).decode()
    request = urllib.request.Request(
        URL + path,
        data=None
        if data is None
        else urllib.parse.urlencode(data, doseq=True).encode(),
        headers={"Authorization": f"Basic {auth}", "OCS-APIRequest": "true"}
        | (headers or {}),
    )
    with pytest.raises(urllib.error.HTTPError) as caught:
        urllib.request.build_opener(_NoRedirect).open(request, timeout=30)
    error = caught.value
    assert error.code == 303, (path, data, error.code, error.read()[:300])
    target = urllib.parse.urlparse(error.headers["Location"])
    return urllib.parse.unquote(target.path), urllib.parse.parse_qs(target.query)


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
    result = {
        "scope": "year",
        "by": "year",
        "year": 1999,
        "favorites": 0,
        "score": "quality",
    }
    results = [
        result
        | {
            "id": "year:1999",
            "key": "1999",
            "start": "1999-01-02",
            "end": "1999-12-30",
            "photos": 6,
            "views": {"picks": 3, "best": 4, "delete": 3},
        },
        result
        | {
            "id": TRIP_ID,
            "scope": "trips",
            "by": "trip",
            "key": "1999-05-01",
            "start": "1999-05-01",
            "end": "1999-05-03",
            "place": "Test<ville>",
            "photos": 2,
            "views": {"picks": 1, "best": 1, "delete": 1},
        },
        result | {"id": "Bad Id", "key": "x", "start": "", "end": "", "photos": 1},
        result | {"id": "y" * 120 + ":1", "key": "zz-long", "start": "", "end": ""},
    ]
    rows = [
        ("year:1999", "picks", [a, b, FOREIGN]),
        ("year:1999", "best", [a, b, c, f]),
        ("year:1999", "delete", [d, e, f], c),
        (TRIP_ID, "picks", [d]),
        (TRIP_ID, "best", [d]),
        (TRIP_ID, "delete", [e], d),
    ]
    _stage_feed(tmp_path, results, rows)
    return {"a": a, "b": b, "c": c, "d": d, "e": e, "f": f}


def _stage_feed(tmp_path, results, rows):
    """Stage the feed files; a row of a view is (result, view, ids[, keeper])."""
    lines = [
        f"{row[0]}\t{row[1]}\t{rank}\t{fileid}\t0.5\t{row[3] if len(row) > 3 else 0}\n"
        for row in rows
        for rank, fileid in reversed(list(enumerate(row[2])))
    ]
    (tmp_path / "results.json").write_text(json.dumps({"results": results}))
    columns = (REPO / "test" / "golden" / "feed_columns.txt").read_text().split()
    (tmp_path / "photos.tsv").write_text("\t".join(columns) + "\n" + "".join(lines))
    done = _bridge(
        "feed", FEED_USER, str(tmp_path / "results.json"), str(tmp_path / "photos.tsv")
    )
    assert done.returncode == 0, done.stderr


VIEW = "/apps/rueckschau/feed/year:1999/{}"


def test_feed_lists_the_live_results_newest_first(feed, feed_user):
    """The cards come newest first with escaped titles; a bad result id drops out."""
    status, page = _feed_http(feed_user, "/apps/rueckschau/feed")
    assert status == 200
    trip = "Trip 1999-05-01 to 1999-05-03 (Test&lt;ville&gt;)"
    assert page.index("Year 1999") < page.index(trip)
    assert "Bad Id" not in page
    assert "zz-long" not in page
    assert "the quality of the photos" in page
    assert "the settings say what the backtest needs" in page
    assert "book years, 2 of them" not in page
    assert "year · 1999-01-02 to 1999-12-30, 6 photos, 0 favorites." in page
    assert "6 photos, 0 favorites. Order by quality" in page
    assert "Picks: 3" in page
    page = _feed_http(feed_user, "/apps/rueckschau/feed?scope=trips")[1]
    assert trip in page
    assert "Year 1999" not in page
    for crafted in ("saved=year:1999", "hid=year:1999", "saved=x<b>", "error=x"):
        page = _feed_http(feed_user, f"/apps/rueckschau/feed?{crafted}")[1]
        assert 'class="notice' not in page


def test_view_lists_the_photos_by_rank(feed, feed_user):
    """A view lists its photos by rank; another result goes back to the feed."""
    page = _feed_http(feed_user, VIEW.format("picks"))[1]
    assert _ids(page) == [str(i) for i in (feed["a"], feed["b"], FOREIGN)]
    assert f'/f/{feed["a"]}"' in page
    assert "Your favorites of this result" in page
    page = _feed_http(feed_user, VIEW.format("delete"))[1]
    assert _ids(page) == [str(feed[n]) for n in "def"]
    keepers = [q["fileId"][0] for q in _previews(page, "Keeper of photo ")]
    assert keepers == [str(feed["c"])] * 3
    assert page.count(f'/f/{feed["c"]}" class="keeper"') == 3
    assert _feed_http(feed_user, VIEW.format("nothing"))[0] == 404
    target, query = _post(feed_user, "/apps/rueckschau/feed/year:1998/picks")
    assert target.endswith("/apps/rueckschau/feed")
    assert query == {"error": ["gone"]}
    assert _http(VIEW.format("picks"), csrf=False)[0] == 303


def test_photo_actions_keep_to_the_view(feed, feed_user):
    """Favorite takes the readable ids, an album the own ones, hide each member."""
    a, b, d = feed["a"], feed["b"], feed["d"]
    picks = VIEW.format("picks")
    target, query = _post(
        feed_user, picks, {"action": "favorite", "ids[]": [a, FOREIGN, d]}
    )
    assert target.endswith(picks)
    assert query["done"] == ["1"]
    assert query["why[not_file]"] == ["1"]
    assert query["why[not_member]"] == ["1"]
    assert _feed_http(feed_user, picks)[1].count('title="Favorite"') == 1

    query = _post(
        feed_user, picks, {"action": "album", "album": "zz feed/album", "ids[]": [a, b]}
    )[1]
    assert query["done"] == ["2"]
    notice = urllib.parse.urlencode(query, doseq=True)
    assert (
        "added to the album <strong>zz feed album</strong>"
        in (_feed_http(feed_user, f"{picks}?{notice}")[1])
    )
    assert _post(
        feed_user, picks, {"action": "album", "album": "zz feed album", "ids[]": [a]}
    )[1]["done"] == ["0"]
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

    assert _post(feed_user, picks, {"action": "hide", "ids[]": [b]})[1]["done"] == ["1"]
    page = _feed_http(feed_user, picks)[1]
    assert _ids(page) == [str(a), str(FOREIGN)]
    assert "Picks: 2" in page
    assert "Picks: 2" in _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    assert str(b) in _ids(_feed_http(feed_user, VIEW.format("best"))[1])
    assert _decisions() == [f"photo-hidden\tpicks:{b}\t"]
    query = _post(feed_user, picks, {"action": "trash", "ids[]": [a]})[1]
    assert query["error"] == ["trash_view"]


def _cover(feed_user):
    page = _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    return re.search(r'fileId=(\d+)[^"]*"[^>]*alt="Cover of Year 1999"', page)[1]


def test_cover_is_the_first_pick_that_is_not_hidden(feed, feed_user):
    """The cover of a card skips a hidden first pick."""
    assert _cover(feed_user) == str(feed["a"])
    _post(feed_user, VIEW.format("picks"), {"action": "hide", "ids[]": [feed["a"]]})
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


def test_result_actions_take_the_result_out_of_the_feed(feed, feed_user):
    """A saved result becomes an album of its own picks; a hidden one goes."""
    target, query = _post(
        feed_user, "/apps/rueckschau/feed/year:1999", {"action": "save"}
    )
    assert target.endswith("/apps/rueckschau/feed")
    assert query == {"saved": ["year:1999"]}
    assert _feed_albums() == {"Year 1999": sorted([feed["a"], feed["b"]])}
    page = _feed_http(feed_user, "/apps/rueckschau/feed?saved=year:1999")[1]
    assert (
        "The album <strong>Year 1999</strong> holds the picks of Year 1999 that you own"
        in page
    )
    assert 'value="undo"' in page
    assert ">Year 1999</a>" not in page
    assert _post(feed_user, VIEW.format("picks"))[1] == {"error": ["gone"]}
    assert _post(feed_user, "/apps/rueckschau/feed/year:1999", {"action": "save"})[
        1
    ] == {"error": ["gone"]}

    target, query = _post(
        feed_user,
        f"/apps/rueckschau/feed/{TRIP_ID}",
        {"action": "hide", "scope": "trips", "page": "2"},
    )
    assert query == {"hid": [TRIP_ID], "scope": ["trips"], "page": ["2"]}
    assert (
        "No live result. 1 saved as albums, 1 hidden."
        in _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    )
    page = _feed_http(feed_user, "/apps/rueckschau/feed?scope=trips")[1]
    assert "No live result in this scope." in page
    album = psql(
        f"SELECT album_id FROM oc_photos_albums WHERE \"user\" = '{FEED_USER}';"
    ).strip()
    assert _decisions() == [
        f"result-hidden\t{TRIP_ID}\t",
        f"result-saved\tyear:1999\t{album}",
    ]

    query = _post(feed_user, f"/apps/rueckschau/feed/{TRIP_ID}", {"action": "undo"})[1]
    assert query == {"undone": ["hidden"]}
    assert "Trip 1999-05-01" in _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    query = _post(feed_user, "/apps/rueckschau/feed/year:1999", {"action": "undo"})[1]
    assert query == {"undone": ["saved"]}
    assert (
        _post(feed_user, "/apps/rueckschau/feed/year:1999", {"action": "undo"})[1] == {}
    )
    assert _decisions() == []
    assert _post(feed_user, "/apps/rueckschau/feed/year:1999", {"action": "save"})[1][
        "saved"
    ] == ["year:1999"]
    assert sorted(_feed_albums()) == ["Year 1999", "Year 1999 (2)"]


def test_settings_form_checks_and_stores_the_scopes(feed_user):
    """The form stores nothing with an error and the checked rows without one."""
    page = _feed_http(feed_user, "/settings/user/rueckschau")[1]
    assert 'value="trips"' in page
    rule = "learns from 2 other book years; an assisted year counts only for the"
    assert rule in page
    assert re.search(r'name="on" value="1"\s+checked', page) is None
    rows = {
        "by[]": ["year", "trip"],
        "min_photos[]": ["1", "20"],
        "size[]": ["30", "40"],
        "spread[]": ["top", "days"],
        "book_years": "1999",
        "assisted_years": "",
    }
    target, _ = _post(
        feed_user,
        "/apps/rueckschau/settings",
        {"on": "1", "name[]": ["year", "Bad"], **rows},
    )
    assert target.endswith("/settings/user/rueckschau")
    assert json.loads(_occ("rueckschau:user", FEED_USER)) == {}
    assert FEED_USER not in _occ("rueckschau:users").split()

    _post(
        feed_user,
        "/apps/rueckschau/settings",
        {"on": "1", "name[]": ["year", "trips", ""], **rows, "book_years": "1999,"},
    )
    assert json.loads(_occ("rueckschau:user", FEED_USER)) == {
        "scopes": [
            {
                "name": "year",
                "by": "year",
                "min_photos": 1,
                "size": 30,
                "spread": "top",
            },
            {
                "name": "trips",
                "by": "trip",
                "min_photos": 20,
                "size": 40,
                "spread": "days",
            },
        ],
        "book_years": [1999],
    }
    assert FEED_USER in _occ("rueckschau:users").split()
    page = _feed_http(feed_user, "/settings/user/rueckschau")[1]
    assert 'value="30"' in page
    assert re.search(r'name="on" value="1"\s+checked', page) is not None
    try:
        _occ("app:enable", "rueckschau", "--groups", "admin")
        assert FEED_USER not in _occ("rueckschau:users").split()
    finally:
        _occ("app:enable", "rueckschau")
    assert FEED_USER in _occ("rueckschau:users").split()

    defaults = {
        "name[]": ["year", "trips", "months", "places"],
        "by[]": ["year", "trip", "month", "place"],
        "min_photos[]": ["1", "20", "100", "50"],
        "size[]": ["200", "40", "20", "20"],
        "spread[]": ["top", "days", "days", "top"],
    }
    _post(feed_user, "/apps/rueckschau/settings", {"on": "1", **defaults})
    assert json.loads(_occ("rueckschau:user", FEED_USER)) == {}
    big = {
        "name[]": ["year"],
        "by[]": ["year"],
        "min_photos[]": ["1000000"],
        "size[]": ["30"],
        "spread[]": ["top"],
    }
    _post(feed_user, "/apps/rueckschau/settings", {"on": "1", **big})
    stored = json.loads(_occ("rueckschau:user", FEED_USER))["scopes"]
    assert [s["min_photos"] for s in stored] == [1000000]
    _post(
        feed_user,
        "/apps/rueckschau/settings",
        {"on": "1", **big, "name[]": ["a" * 33]},
    )
    assert json.loads(_occ("rueckschau:user", FEED_USER))["scopes"] == stored

    _post(feed_user, "/apps/rueckschau/settings", {"name[]": ["year"], **rows})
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
        result = {"id": "year:1999", "scope": "year", "by": "year", "year": 1999,
                  "key": "1999", "start": "1999-01-02", "end": "1999-12-30",
                  "photos": 2, "favorites": 0, "score": "quality"}  # fmt: skip
        rows = [
            ("year:1999", "picks", [shared, a]),
            ("year:1999", "delete", [shared], a),
        ]
        _stage_feed(tmp_path, [result], rows)
        picks = VIEW.format("picks")
        album = {"action": "album", "album": "zz shared"}
        query = _post(feed_user, picks, {**album, "ids[]": [shared]})[1]
        assert query["error"] == ["no_photo"]
        query = _post(feed_user, picks, {**album, "ids[]": [shared, a]})[1]
        assert (query["done"], query["why[not_file]"]) == (["1"], ["1"])
        query = _post(feed_user, picks, {"action": "favorite", "ids[]": [shared]})[1]
        assert query["done"] == ["1"]
        trash = {"action": "trash", "ids[]": [shared]}
        query = _post(feed_user, VIEW.format("delete"), trash)[1]
        assert (query["done"], query["why[not_file]"]) == (["0"], ["1"])
        _post(feed_user, "/apps/rueckschau/feed/year:1999", {"action": "save"})
        assert _feed_albums() == {"zz shared": [a], "Year 1999": [a]}
        kept = psql(f"SELECT path FROM oc_filecache WHERE fileid = {shared};")
        assert kept.strip() == "files/zz-shared.jpg"
    finally:
        _http(path, method="DELETE", csrf=False)


def test_view_skips_a_row_with_a_bad_keeper(feed, feed_user, tmp_path):
    """A row of photos.tsv whose keeper is no number drops out of its view."""
    a, b = feed["a"], feed["b"]
    result = {"id": "year:1999", "scope": "year", "by": "year", "year": 1999,
              "key": "1999", "start": "1999-01-02", "end": "1999-12-30",
              "photos": 2, "favorites": 0, "score": "quality"}  # fmt: skip
    rows = [("year:1999", "picks", [a], "x"), ("year:1999", "best", [b])]
    _stage_feed(tmp_path, [result], rows)
    assert _ids(_feed_http(feed_user, VIEW.format("picks"))[1]) == []
    assert _ids(_feed_http(feed_user, VIEW.format("best"))[1]) == [str(b)]


def test_an_open_result_takes_no_save_and_no_hide(feed, feed_user, tmp_path):
    """A result of a period that has not ended shows so far; photo actions work."""
    a = feed["a"]
    result = {"id": "year:1999", "scope": "year", "by": "year", "year": 1999,
              "key": "1999", "start": "1999-01-02", "end": "1999-12-30",
              "photos": 2, "favorites": 0, "score": "quality",
              "open": True}  # fmt: skip
    _stage_feed(tmp_path, [result], [("year:1999", "picks", [a])])
    page = _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    assert 'Year 1999</a> <span class="so-far">so far</span>' in page
    assert 'value="save"' not in page
    assert 'value="hide"' not in page
    picks = _feed_http(feed_user, VIEW.format("picks"))[1]
    assert '<span class="so-far">so far</span></h2>' in picks
    assert "Save the picks as album" not in picks
    assert "Hide the result" not in picks
    for action in ("save", "hide"):
        query = _post(feed_user, "/apps/rueckschau/feed/year:1999", {"action": action})
        assert query[1]["error"] == ["open"]
    assert "Year 1999" not in _feed_albums()
    assert "Year 1999" in _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    query = _post(feed_user, VIEW.format("picks"), {"action": "favorite", "ids[]": [a]})
    assert query[1]["done"] == ["1"]
    result["open"] = False
    _stage_feed(tmp_path, [result], [("year:1999", "picks", [a])])
    page = _feed_http(feed_user, "/apps/rueckschau/feed")[1]
    assert "so far" not in page
    assert 'value="save"' in page


def _own_file(feed_user, name):
    """Upload zz/<name> to the feed user and return its file id."""
    path = f"/remote.php/dav/files/{FEED_USER}/zz/{name}"
    assert _feed_http(feed_user, path, name.encode(), method="PUT")[0] == 201
    return int(
        psql(
            "SELECT fc.fileid FROM oc_filecache fc JOIN oc_storages s "
            f"ON s.numeric_id = fc.storage WHERE s.id = 'home::{FEED_USER}' "
            f"AND fc.path = 'files/zz/{name}';"
        )
    )


def _stage_delete(tmp_path, ids, keeper):
    """Stage the one result year:1999 with the delete view ids and their keeper."""
    result = {"id": "year:1999", "scope": "year", "by": "year", "year": 1999,
              "key": "1999", "start": "1999-01-02", "end": "1999-12-30",
              "photos": 2, "favorites": 0, "score": "quality"}  # fmt: skip
    _stage_feed(tmp_path, [result], [("year:1999", "delete", ids, keeper)])


def test_trash_keeps_a_candidate_whose_keeper_is_gone(feed, feed_user, tmp_path):
    """A delete candidate stays while the top photo of its burst is gone."""
    d = feed["d"]
    _stage_delete(tmp_path, [d], _own_file(feed_user, "k.jpg"))
    path = f"/remote.php/dav/files/{FEED_USER}/zz/k.jpg"
    assert _feed_http(feed_user, path, method="DELETE")[0] == 204
    page = _feed_http(feed_user, VIEW.format("delete"))[1]
    assert "Not for the trash: the keeper is gone" in page
    query = _post(feed_user, VIEW.format("delete"), {"action": "trash", "ids[]": [d]})[
        1
    ]
    assert (query["done"], query["why[keeper_gone]"]) == (["0"], ["1"])
    assert psql(f"SELECT path FROM oc_filecache WHERE fileid = {d};").strip() == (
        "files/zz/d.jpg"
    )


def test_trash_keeps_a_photo_in_an_album(feed, feed_user, tmp_path):
    """A delete candidate in an album stays, also in an album of the user."""
    photo = _own_file(feed_user, "al.jpg")
    _stage_delete(tmp_path, [photo], _own_file(feed_user, "alk.jpg"))
    query = _post(
        feed_user,
        VIEW.format("delete"),
        {"action": "album", "ids[]": [photo], "album": "Keep 1999"},
    )[1]
    assert query["done"] == ["1"]
    assert (
        "Not for the trash: in an album"
        in _feed_http(feed_user, VIEW.format("delete"))[1]
    )
    query = _post(
        feed_user, VIEW.format("delete"), {"action": "trash", "ids[]": [photo]}
    )[1]
    assert (query["done"], query["why[album]"]) == (["0"], ["1"])
    assert psql(f"SELECT path FROM oc_filecache WHERE fileid = {photo};").strip() == (
        "files/zz/al.jpg"
    )


def test_trash_needs_the_albums(feed, feed_user, tmp_path):
    """Without Photos, no album check can run, so no candidate goes."""
    _stage_delete(tmp_path, [feed["e"]], feed["c"])
    _occ("app:disable", "photos")
    time.sleep(4)
    try:
        status, page = _feed_http(feed_user, VIEW.format("delete"))
        query = _post(
            feed_user, VIEW.format("delete"), {"action": "trash", "ids[]": [feed["e"]]}
        )[1]
    finally:
        _occ("app:enable", "photos")
        time.sleep(4)
    assert status == 200
    assert "Not for the trash: the albums cannot be read" in page
    assert (query["done"], query["why[albums_unreadable]"]) == (["0"], ["1"])


def test_a_delete_for_good_is_reported(feed, feed_user, tmp_path, enabled):
    """A file that the trash does not keep counts as deleted, not as trashed."""
    photo, trashed = _own_file(feed_user, "gone.jpg"), _own_file(feed_user, "tr.jpg")
    _stage_delete(tmp_path, [photo, trashed], _own_file(feed_user, "stays.jpg"))
    query = _post(
        feed_user, VIEW.format("delete"), {"action": "trash", "ids[]": [trashed]}
    )[1]
    assert query["done"] == ["1"]
    assert "deleted" not in query
    query = _post(
        feed_user,
        VIEW.format("delete"),
        {"action": "trash", "ids[]": [photo]},
        {"X-NC-Skip-Trashbin": "true"},
    )[1]
    assert (query["done"], query["deleted"]) == (["0"], ["1"])
    assert f"photo-hidden\tdelete:{photo}\t" in _decisions()
    assert (
        psql(f"SELECT count(*) FROM oc_filecache WHERE fileid = {photo};").strip()
        == "0"
    )
    lines = www('cat "$1/journal.tsv"', enabled).stdout.splitlines()
    assert lines[-1].split("\t")[1:] == [
        f"deleted:feed:{FEED_USER}:year:1999",
        str(photo),
        "",
    ]
    page = _feed_http(feed_user, VIEW.format("delete") + "?act=trash&done=0&deleted=1")[
        1
    ]
    assert "1 deleted for good: the trash did not keep them." in page


def test_a_failed_delete_leaves_the_file(feed, feed_user, tmp_path):
    """A file that the delete cannot remove stays and its id is refused."""
    path = f"/remote.php/dav/files/{FEED_USER}/zz/ro"
    assert _feed_http(feed_user, path, method="MKCOL")[0] == 201
    photo = _own_file(feed_user, "ro/x.jpg")
    _stage_delete(tmp_path, [photo], _own_file(feed_user, "rok.jpg"))
    data = "$(php /var/www/html/occ config:system:get datadirectory)"
    folder = f"{data}/{FEED_USER}/files/zz/ro"
    assert www(f'chmod 555 "{folder}"').returncode == 0
    try:
        query = _post(
            feed_user, VIEW.format("delete"), {"action": "trash", "ids[]": [photo]}
        )[1]
    finally:
        assert www(f'chmod 755 "{folder}"').returncode == 0
    assert (query["done"], query["why[trash_failed]"]) == (["0"], ["1"])
    assert "deleted" not in query
    assert psql(f"SELECT path FROM oc_filecache WHERE fileid = {photo};").strip() == (
        "files/zz/ro/x.jpg"
    )


def _path(fileid):
    """Return the path of a file in the file cache, empty when it is gone."""
    return psql(f"SELECT path FROM oc_filecache WHERE fileid = {fileid};").strip()


def _trash_line(enabled):
    """Return the label, the trashed and the refused ids of the last journal line."""
    return www('cat "$1/journal.tsv"', enabled).stdout.splitlines()[-1].split("\t")[1:]


def _put(feed_user, name, data):
    """Write zz/<name> of the feed user again."""
    path = f"/remote.php/dav/files/{FEED_USER}/zz/{name}"
    assert _feed_http(feed_user, path, data, method="PUT")[0] == 204


TRASH = {"action": "trash"}
LABEL = f"trash:feed:{FEED_USER}:year:1999"


def test_a_trashed_candidate_restores(feed, feed_user, tmp_path):
    """The trash needs the CSRF check, and a trashed candidate comes back."""
    photo = _own_file(feed_user, "rs.jpg")
    _stage_delete(tmp_path, [photo], _own_file(feed_user, "rsk.jpg"))
    data = TRASH | {"ids[]": [photo]}
    assert _feed_http(feed_user, VIEW.format("delete"), data)[0] == 412
    assert _path(photo) == "files/zz/rs.jpg"
    assert _post(feed_user, VIEW.format("delete"), data)[1]["done"] == ["1"]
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


def test_trash_keeps_a_photo_in_a_protected_folder(feed, feed_user, tmp_path):
    """The admin form sets the folders; a candidate below one stays."""
    path = f"/remote.php/dav/files/{FEED_USER}/zz/prot"
    assert _feed_http(feed_user, path, method="MKCOL")[0] == 201
    photo = _own_file(feed_user, "prot/p.jpg")
    _stage_delete(tmp_path, [photo], _own_file(feed_user, "protk.jpg"))
    try:
        assert _http("/apps/rueckschau/protected", {"folders": "/zz/prot/\n"})[0] == 303
        stored = _occ("config:app:get", "rueckschau", "protected_folders").strip()
        assert json.loads(stored) == ["/zz/prot"]
        page = _feed_http(feed_user, VIEW.format("delete"))[1]
        query = _post(feed_user, VIEW.format("delete"), TRASH | {"ids[]": [photo]})
        assert _http("/apps/rueckschau/protected", {"folders": "/a/../b"})[0] == 400
    finally:
        _occ("config:app:delete", "rueckschau", "protected_folders")
        time.sleep(4)
    assert "Not for the trash: protected folder" in page
    assert (query[1]["done"], query[1]["why[protected]"]) == (["0"], ["1"])
    assert _path(photo) == "files/zz/prot/p.jpg"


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
    feed, feed_user, tmp_path, enabled, limit, unlimit
):
    """A file at the trash size limit stays; a delete would remove it for good.

    The web process caches app values for 3 s, so the test waits after each change.
    """
    photo = _own_file(feed_user, f"big-{limit[0].replace(':', '-')}.jpg")
    _stage_delete(tmp_path, [photo], feed["c"])
    _occ(*limit)
    time.sleep(4)
    try:
        query = _post(feed_user, VIEW.format("delete"), TRASH | {"ids[]": [photo]})
    finally:
        _occ(*unlimit)
        time.sleep(4)
    assert (query[1]["done"], query[1]["why[trash_small]"]) == (["0"], ["1"])
    assert _path(photo).startswith("files/zz/big-")
    assert _trash_line(enabled) == [LABEL, "", str(photo)]


def test_a_candidate_changed_since_the_run_stays(feed, feed_user, tmp_path, enabled):
    """A candidate that is newer than the run is refused; the others go."""
    photo, other = _own_file(feed_user, "ch.jpg"), _own_file(feed_user, "ch2.jpg")
    _stage_delete(tmp_path, [photo, other], _own_file(feed_user, "chk.jpg"))
    time.sleep(2)
    _put(feed_user, "ch.jpg", b"changed")
    query = _post(feed_user, VIEW.format("delete"), TRASH | {"ids[]": [photo, other]})[
        1
    ]
    assert (query["done"], query["why[changed]"]) == (["1"], ["1"])
    assert _path(photo) == "files/zz/ch.jpg"
    assert _trash_line(enabled) == [LABEL, str(other), str(photo)]


def test_a_changed_keeper_keeps_its_candidates(feed, feed_user, tmp_path):
    """A keeper that is newer than the run stops its candidates."""
    photo, keeper = _own_file(feed_user, "ck.jpg"), _own_file(feed_user, "ckk.jpg")
    _stage_delete(tmp_path, [photo], keeper)
    time.sleep(2)
    _put(feed_user, "ckk.jpg", b"changed")
    assert (
        "Not for the trash: changed since the run"
        in _feed_http(feed_user, VIEW.format("delete"))[1]
    )
    query = _post(feed_user, VIEW.format("delete"), TRASH | {"ids[]": [photo]})[1]
    assert (query["done"], query["why[changed]"]) == (["0"], ["1"])
    assert _path(photo) == "files/zz/ck.jpg"


def test_a_repeated_id_goes_once(feed, feed_user, tmp_path, enabled):
    """The same id twice in one post counts once."""
    photo = _own_file(feed_user, "rep.jpg")
    _stage_delete(tmp_path, [photo], _own_file(feed_user, "repk.jpg"))
    query = _post(feed_user, VIEW.format("delete"), TRASH | {"ids[]": [photo, photo]})[
        1
    ]
    assert query["done"] == ["1"]
    assert _trash_line(enabled) == [LABEL, str(photo), ""]


def test_nothing_goes_without_the_trash_app(feed, feed_user, tmp_path):
    """With the trash app disabled every candidate stays."""
    photo = _own_file(feed_user, "off.jpg")
    _stage_delete(tmp_path, [photo], _own_file(feed_user, "offk.jpg"))
    _occ("app:disable", "files_trashbin")
    time.sleep(4)
    try:
        page = _feed_http(feed_user, VIEW.format("delete"))[1]
        query = _post(feed_user, VIEW.format("delete"), TRASH | {"ids[]": [photo]})
    finally:
        _occ("app:enable", "files_trashbin")
        time.sleep(4)
    assert "Not for the trash: the trash is not enabled for the user" in page
    assert (query[1]["done"], query[1]["why[trash_off]"]) == (["0"], ["1"])
    assert _path(photo) == "files/zz/off.jpg"


def test_trash_takes_only_checked_delete_candidates(feed, feed_user, enabled):
    """Only a delete candidate goes to the trash; a favorite stays."""
    d, f = feed["d"], feed["f"]
    journal = 'cat "$1/journal.tsv" 2>/dev/null || true'
    before = www(journal, enabled).stdout
    query = _post(
        feed_user, VIEW.format("delete"), {"action": "trash", "ids[]": [feed["a"]]}
    )[1]
    assert (query["done"], query["why[not_member]"]) == (["0"], ["1"])
    assert www(journal, enabled).stdout == before
    _post(feed_user, VIEW.format("best"), {"action": "favorite", "ids[]": [f]})
    page = _feed_http(feed_user, VIEW.format("delete"))[1]
    assert "Not for the trash: favorite" in page
    assert " disabled" not in page
    query = _post(
        feed_user,
        VIEW.format("delete"),
        {"action": "trash", "ids[]": [d, f, feed["a"]]},
    )[1]
    assert query["done"] == ["1"]
    assert query["why[favorite]"] == ["1"]
    assert query["why[not_member]"] == ["1"]
    paths = psql(f"SELECT path FROM oc_filecache WHERE fileid = {d};").strip()
    assert paths.startswith("files_trashbin/files/d.jpg.d")
    assert (
        psql(
            "SELECT count(*) FROM oc_activity "
            f"WHERE subject = 'deleted_self' AND object_id = {d};"
        ).strip()
        == "1"
    )
    assert _ids(_feed_http(feed_user, VIEW.format("delete"))[1]) == [
        str(feed["e"]),
        str(f),
    ]
    for view in ("picks", "best"):
        page = _feed_http(feed_user, f"/apps/rueckschau/feed/{TRIP_ID}/{view}")[1]
        assert str(d) not in _ids(page)
    assert {f"photo-hidden\t{v}:{d}\t" for v in ("picks", "best", "delete")} <= set(
        _decisions()
    )
