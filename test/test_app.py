"""The Nextcloud app on a stack: the API, and what may go to the trash.

Runs only with ``RUECKSCHAU_DEVSTACK=1``, the app enabled, and
``RUECKSCHAU_TEST_PASSWORD`` for the admin ``RUECKSCHAU_TEST_USER`` (admin) at
``RUECKSCHAU_URL`` (http://localhost). ``RUECKSCHAU_PODMAN`` (podman) reaches
the containers ``RUECKSCHAU_APP_CONTAINER`` (nextcloud-app) and
``RUECKSCHAU_DB_CONTAINER`` (nextcloud-db). The tests make the user
``zz-feed-test`` with a random password and delete it at the end. They need the
apps Photos and Memories. The web process caches app values for 3 seconds, so
a test waits after it changes one.
"""

import base64
import datetime as dt
import json
import os
import secrets
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request
from concurrent.futures import ThreadPoolExecutor

import pytest
from conftest import PODMAN, psql, www

pytestmark = pytest.mark.skipif(
    os.environ.get("RUECKSCHAU_DEVSTACK") != "1", reason="needs RUECKSCHAU_DEVSTACK=1"
)
APP = os.environ.get("RUECKSCHAU_APP_CONTAINER", "nextcloud-app")
URL = os.environ.get("RUECKSCHAU_URL", "http://localhost").rstrip("/")
ADMIN = os.environ.get("RUECKSCHAU_TEST_USER", "admin")
USER = "zz-feed-test"
FILES = f"/remote.php/dav/files/{USER}/zz"
CACHE = 4


def _occ(*args, **env):
    names = [part for name in env for part in ("-e", name)]
    cmd = [PODMAN, "exec", *names, "-u", "www-data", APP, "php", "/var/www/html/occ"]
    return subprocess.run(
        [*cmd, *args], env=os.environ | env, capture_output=True, text=True, check=True
    ).stdout


def _http(path, data=None, user=ADMIN, password=None, token=True, method=None, **more):
    """Send a request with a JSON or raw body; return the status and the text."""
    password = password or os.environ["RUECKSCHAU_TEST_PASSWORD"]
    auth = base64.b64encode(f"{user}:{password}".encode()).decode()
    headers = {"Authorization": f"Basic {auth}"} | more
    if token:
        headers["OCS-APIRequest"] = "true"
    if isinstance(data, dict):
        data = json.dumps(data).encode()
        headers["Content-Type"] = "application/json"
    request = urllib.request.Request(
        URL + path, data=data, headers=headers, method=method
    )
    try:
        with urllib.request.urlopen(request, timeout=60) as response:
            return response.status, response.read().decode(errors="replace")
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode(errors="replace")


def _write_sql(sql):
    db = os.environ.get("RUECKSCHAU_DB_CONTAINER", "nextcloud-db")
    cmd = [PODMAN, "exec", "-i", "-u", "postgres", db, "psql", "-q",
           "-U", "nextcloud", "-d", "nextcloud", "-v", "ON_ERROR_STOP=1"]  # fmt: skip
    subprocess.run(cmd, input=sql, capture_output=True, text=True, check=True)


def _path(fileid):
    """Return the path of a file in the file cache, empty when it is gone."""
    return psql(f"SELECT path FROM oc_filecache WHERE fileid = {fileid};").strip()


class Account:
    """The test user: its files, its rows in the table of the app, its requests."""

    def __init__(self, password):
        self.password = password

    def http(self, path, data=None, **more):
        """Send a request as the user."""
        return _http(path, data, user=USER, password=self.password, **more)

    def api(self, path, data=None, **more):
        """Call the API of the app; return its answer."""
        status, text = self.http(f"/apps/rueckschau/api/{path}", data, **more)
        assert status == 200, (path, status, text[:300])
        return json.loads(text)

    def folder(self, name):
        """Make the folder zz/<name>."""
        path = f"{FILES}/{urllib.parse.quote(name)}"
        assert self.http(path, method="MKCOL")[0] in {201, 405}

    def file(self, name, content=None, **more):
        """Upload zz/<name>; return its file id."""
        path = f"{FILES}/{urllib.parse.quote(name)}"
        body = (content or name).encode()
        assert self.http(path, body, method="PUT", **more)[0] in {201, 204}
        return int(
            psql(
                "SELECT f.fileid FROM oc_filecache f JOIN oc_storages s "
                f"ON s.numeric_id = f.storage WHERE s.id = 'home::{USER}' "
                f"AND f.path = 'files/zz/{name}';"
            )
        )

    def stage(self, *photos):
        """Replace the graded photos of the user; each is a dict of columns."""
        common = {"taken": "1999-05-01 12:00:00", "day": "1999-05-01", "quality": 50}
        size = {"width": 4000, "height": 3000, "exposure": 90, "sharpness": 90}
        sql = f"DELETE FROM oc_rueckschau_photos WHERE user_id = '{USER}';"
        for photo in photos:
            row = {"user_id": USER, "best": 50, "shot": 50} | common | size | photo
            names = ", ".join(row)
            values = ", ".join(
                "NULL" if value is None else f"'{value}'" for value in row.values()
            )
            sql += (
                f"INSERT INTO oc_rueckschau_photos ({names}, version) SELECT {values}, "
                f"etag FROM oc_filecache WHERE fileid = {row['fileid']};"
            )
        _write_sql(sql)

    def copies(self, keeper, *copies, **more):
        """Stage files that are copies of one file."""
        rows = [
            {"fileid": i, "duplicate": keeper, "duplicate_source": "time"} | more
            for i in copies
        ]
        self.stage({"fileid": keeper}, *rows)

    def trash(self, *ids, what="copies", **more):
        """Move photos to the trash as the page does."""
        return self.api("cleanup/trash", {"what": what, "ids": ids}, **more)


@pytest.fixture(scope="module")
def account():
    """Make the user; delete it at the end, and all that the app stored for it."""
    left = f"FROM oc_rueckschau_decisions WHERE user_id = '{USER}'"
    subprocess.run(
        [PODMAN, "exec", "-u", "www-data", APP, "php", "/var/www/html/occ",
         "user:delete", USER], capture_output=True, check=False)  # fmt: skip
    _write_sql(
        "INSERT INTO oc_rueckschau_decisions (user_id, kind, object) "
        f"VALUES ('{USER}', 'result-hidden', 'years:1999');"
    )
    password = secrets.token_urlsafe(24)
    _occ("user:add", "--password-from-env", USER, OC_PASS=password)
    assert psql(f"SELECT count(*) {left};").strip() == "0"
    scopes = [{"name": "years", "by": "year", "min_photos": 1, "share": 100}]
    _occ("user:setting", USER, "rueckschau", "scopes", json.dumps(scopes))
    account = Account(password)
    try:
        assert account.http(FILES, method="MKCOL")[0] == 201
        yield account
        account.stage({"fileid": account.file("last.jpg")})
        account.api("decide", {"what": "mine", "ids": [account.file("last.jpg")]})
    finally:
        _occ("user:delete", USER)
    assert psql(f"SELECT count(*) {left};").strip() == "0"
    photos = f"SELECT count(*) FROM oc_rueckschau_photos WHERE user_id = '{USER}';"
    assert psql(photos).strip() == "0"


@pytest.fixture
def photos(account):
    """Three motifs of 1999: a, b and c, d and e; c is a copy of nothing."""
    ids = {name: account.file(f"{name}.jpg") for name in "abcde"}
    motifs = {"a": 1, "b": 2, "c": 2, "d": 3, "e": 3}
    rows = [
        {"fileid": ids[name], "motif": motif, "scene": motif, "best": 90 - 10 * n}
        for n, (name, motif) in enumerate(motifs.items())
    ]
    _write_sql(
        f"DELETE FROM oc_rueckschau_decisions WHERE user_id = '{USER}';"
        "DELETE FROM oc_photos_albums_files WHERE album_id IN (SELECT album_id "
        f"FROM oc_photos_albums WHERE \"user\" = '{USER}');"
        f"DELETE FROM oc_photos_albums WHERE \"user\" = '{USER}';"
        "DELETE FROM oc_vcategory_to_object WHERE categoryid IN "
        f"(SELECT id FROM oc_vcategory WHERE uid = '{USER}');"
    )
    account.stage(*rows)
    return ids


def _shown(collection):
    motifs = {motif["id"]: motif["shown"] for motif in collection["motifs"]}
    return [photo for pick in collection["picks"] for photo in motifs[pick]]


def test_each_motif_gives_one_pick(account, photos):
    [year] = account.api("collections")
    assert (year["id"], year["count"], year["new"]) == ("years:1999", 5, 3)
    found = account.api("collections/years:1999")
    assert sorted(_shown(found)) == sorted(photos[name] for name in ("a", "b", "d"))
    assert not found["growing"]


def test_a_rejected_pick_makes_room_for_the_next(account, photos):
    decide = {"what": "reject", "ids": [photos["b"]]}
    assert account.api("decide", decide)["done"] == [photos["b"]]
    shown = _shown(account.api("collections/years:1999"))
    assert photos["c"] in shown
    assert photos["b"] not in shown
    account.api("decide", decide | {"on": False})
    assert photos["b"] in _shown(account.api("collections/years:1999"))


def test_my_picks_stand_side_by_side(account, photos):
    mine = [photos["b"], photos["c"]]
    account.api("seen/all", {})
    account.api("decide", {"what": "mine", "ids": mine})
    assert set(mine) < set(_shown(account.api("collections/years:1999")))
    assert account.api("collections")[0]["new"] == 0


def test_opened_picks_are_not_new(account, photos):
    before = account.api("collections")[0]["new"]
    first, *rest = _shown(account.api("collections/years:1999"))
    account.api("seen", {"ids": [first]})
    assert account.api("collections")[0]["new"] == before - 1 == len(rest)
    account.api("seen/all", {})
    assert account.api("collections")[0]["new"] == 0


def test_saved_picks_stay_linked_to_the_album(account, photos):
    saved = account.api("collections/years:1999/album", {})
    assert saved["added"] == 3
    account.api("decide", {"what": "mine", "ids": [photos["c"]]})
    found = account.api("collections/years:1999")
    assert (found["album"], found["album_new"]) == (saved["album"], 1)
    assert account.api("collections/years:1999/album", {})["added"] == 1


def test_a_hidden_collection_comes_back(account, photos):
    for on in (True, False):
        account.api("collections/years:1999/hidden", {"on": on})
        assert account.api("collections")[0]["hidden"] is on


def test_a_growing_collection_cannot_be_hidden(account, photos):
    today = dt.datetime.now(tz=dt.UTC).date()
    rows = [
        {"fileid": i, "motif": i, "day": f"{today}", "taken": f"{today} 12:00:00"}
        for i in photos.values()
    ]
    account.stage(*rows)
    path = f"collections/years:{today.year}/hidden"
    assert "still grows" in account.api(path, {"on": True})["error"]


def test_an_import_without_grades_changes_nothing(account, photos):
    rows = f"SELECT count(*) FROM oc_rueckschau_photos WHERE user_id = '{USER}';"
    before = psql(rows)
    _occ("rueckschau:export", USER)
    with pytest.raises(subprocess.CalledProcessError) as failed:
        _occ("rueckschau:import", USER)
    assert "grades.tsv" in failed.value.stdout + failed.value.stderr
    assert psql(rows) == before != "0"


def test_each_photo_is_new_when_the_store_is_missing(account):
    sample = psql(
        "SELECT min(f.fileid) FROM oc_filecache f JOIN oc_storages s ON s.numeric_id = "
        f"f.storage WHERE s.id = 'home::{USER}' AND f.path LIKE 'files/Photos/%.jpg';"
    )
    account.stage()
    before = _occ("rueckschau:export", USER)
    account.stage({"fileid": int(sample)})
    assert _occ("rueckschau:export", USER) == before
    assert ", 0 new previews" not in before


def test_an_unknown_collection_is_an_error(account, photos):
    assert "error" in account.api("collections/years:1800")


def test_the_file_of_another_user_is_no_photo(account, photos):
    other = psql(
        "SELECT f.fileid FROM oc_filecache f JOIN oc_storages s ON s.numeric_id = "
        f"f.storage WHERE s.id = 'home::{ADMIN}' AND f.path LIKE 'files/%' LIMIT 1;"
    )
    for what in ("mine", "reject", "like"):
        assert account.api("decide", {"what": what, "ids": [int(other)]})["done"] == []
    assert account.trash(int(other))["trashed"] == []


@pytest.mark.parametrize("path", ["decide", "cleanup/trash", "cleanup/restore"])
def test_a_change_needs_the_token(account, path):
    data = {"what": "mine", "ids": [1]}
    assert account.http(f"/apps/rueckschau/api/{path}", data, token=False)[0] == 412


def test_a_copy_goes_and_comes_back_with_its_mark(account, photos):
    keeper, copy = account.file("k.jpg", "same"), account.file("k (1).jpg", "same")
    account.copies(keeper, copy)
    account.api("decide", {"what": "like", "ids": [copy]})
    done = account.trash(copy)
    assert (done["trashed"], done["marked"]) == ([copy], [keeper])
    assert _path(copy).startswith("files_trashbin/files/k (1).jpg.d")
    assert account.api("cleanup")["copies"] == 0
    undo = {"ids": [copy], "marked": done["marked"]}
    account.api("cleanup/restore", undo)
    assert _path(copy) == "files/zz/k (1).jpg"
    [group] = account.api("cleanup/copies")["groups"]
    [pair] = group["pairs"]
    assert (pair["id"], pair["liked"], pair["why"]) == (copy, True, None)


def test_a_burst_shot_with_other_content_is_no_copy(account, photos):
    keeper, shot = account.file("b1.jpg", "one"), account.file("b2.jpg", "two")
    account.copies(keeper, shot)
    assert list(account.trash(shot)["refused"]) == [str(shot)]
    assert _path(shot) == "files/zz/b2.jpg"


def test_a_smaller_copy_may_have_other_content(account, photos):
    keeper, copy = account.file("s1.jpg", "large"), account.file("s2.jpg", "tiny")
    account.copies(keeper, copy, width=800, height=600)
    assert account.trash(copy)["trashed"] == [copy]


def test_only_a_flawed_shot_of_a_scene_is_offered(account, photos):
    best, flawed, good = (account.file(f"f{n}.jpg") for n in range(3))
    scene = {"motif": 1, "scene": 1}
    account.stage(
        {"fileid": best, "best": 90} | scene,
        {"fileid": flawed, "sharpness": 20} | scene,
        {"fileid": good} | scene,
    )
    [found] = account.api("cleanup/shots")["scenes"]
    flaws = {shot["fileid"]: bool(shot["flaws"]) for shot in found["shots"]}
    assert (found["best"], flaws) == (best, {best: False, flawed: True, good: False})
    assert account.trash(best, flawed, what="shots")["trashed"] == [flawed]


def test_a_picked_or_kept_shot_never_goes(account, photos):
    """The page can be older than the choice, so the server checks again."""
    best, mine, kept = (account.file(f"m{n}.jpg") for n in range(3))
    flawed = {"motif": 1, "scene": 1, "sharpness": 20}
    account.stage(
        {"fileid": best, "best": 90, "shot": 90, "motif": 1, "scene": 1},
        {"fileid": mine} | flawed,
        {"fileid": kept} | flawed,
    )
    account.api("decide", {"what": "mine", "ids": [mine]})
    account.api("cleanup/keep", {"ids": [kept]})
    assert account.trash(mine, kept, what="shots")["trashed"] == []
    assert account.api("cleanup")["shots"] == 0


def _stays(account, photo, path, **more):
    done = account.trash(photo, **more)
    assert (done["trashed"], done["deleted"]) == ([], [])
    assert _path(photo) == path
    return done["refused"].get(str(photo))


@pytest.fixture
def pair(account, photos, request):
    """A copy in the folder of the test, ready for the trash."""
    name = request.node.name.translate(str.maketrans("[]", "--"))
    keeper = account.file(f"{name}-k.jpg", name)
    copy = account.file(f"{name}.jpg", name)
    account.copies(keeper, copy)
    return keeper, copy, f"files/zz/{name}.jpg"


def test_a_photo_in_an_album_stays(account, pair):
    _, copy, path = pair
    assert account.api("albums", {"name": "Keep", "ids": [copy]})["added"] == 1
    assert _stays(account, copy, path) == "in an album"


def test_a_photo_with_a_link_stays(account, pair):
    """The link of a file is dead as soon as the file is in the trash."""
    _, copy, path = pair
    status, text = account.http(
        "/ocs/v2.php/apps/files_sharing/api/v1/shares",
        {"path": path.removeprefix("files"), "shareType": 3},
    )
    assert status == 200, text[:300]
    assert _stays(account, copy, path) == "shared"


def test_a_photo_in_a_shared_folder_stays(account, photos):
    """The other person cannot open the file that stays."""
    for name in ("open", "shut"):
        account.folder(name)
    keeper, copy = account.file("shut/s.jpg", "s"), account.file("open/s.jpg", "s")
    beside = account.file("open/t.jpg", "s")
    status, text = account.http(
        "/ocs/v2.php/apps/files_sharing/api/v1/shares",
        {"path": "/zz/open", "shareType": 3},
    )
    assert status == 200, text[:300]
    account.copies(keeper, copy)
    assert _stays(account, copy, "files/zz/open/s.jpg") == "shared"
    account.copies(copy, beside)
    assert account.trash(beside)["trashed"] == [beside]


def test_a_copy_goes_when_the_better_file_is_in_the_top_folder(account, photos):
    path = f"/remote.php/dav/files/{USER}/top.jpg"
    assert account.http(path, b"top", method="PUT")[0] in {201, 204}
    keeper = int(
        psql(
            "SELECT f.fileid FROM oc_filecache f JOIN oc_storages s ON s.numeric_id = "
            f"f.storage WHERE s.id = 'home::{USER}' AND f.path = 'files/top.jpg';"
        )
    )
    copy = account.file("top.jpg", "top")
    account.copies(keeper, copy)
    assert account.trash(copy)["trashed"] == [copy]


def test_a_photo_in_an_album_of_another_user_stays(account, pair):
    _, copy, path = pair
    _write_sql(
        'WITH a AS (INSERT INTO oc_photos_albums (name, "user", created, location, '
        f"last_added_photo) VALUES ('zz other', '{ADMIN}', 0, '', 0) RETURNING "
        "album_id) INSERT INTO oc_photos_albums_files (album_id, file_id, added, "
        f"owner) SELECT album_id, {copy}, 0, '{USER}' FROM a;"
    )
    try:
        assert _stays(account, copy, path) == "in an album"
    finally:
        _write_sql(
            f"DELETE FROM oc_photos_albums_files WHERE file_id = {copy}; "
            "DELETE FROM oc_photos_albums WHERE name = 'zz other';"
        )


def test_a_favorite_of_another_user_stays(account, pair):
    _, copy, path = pair
    _write_sql(
        "WITH c AS (INSERT INTO oc_vcategory (uid, type, category) "
        "VALUES ('zz-other', 'files', '_$!<Favorite>!$_') RETURNING id) "
        "INSERT INTO oc_vcategory_to_object (objid, categoryid, type) "
        f"SELECT {copy}, id, 'files' FROM c;"
    )
    try:
        assert _stays(account, copy, path) == "favorite"
    finally:
        _write_sql(
            "DELETE FROM oc_vcategory_to_object o USING oc_vcategory c "
            "WHERE c.id = o.categoryid AND c.uid = 'zz-other'; "
            "DELETE FROM oc_vcategory WHERE uid = 'zz-other';"
        )


@pytest.mark.parametrize("changed", [0, 1], ids=["keeper", "copy"])
def test_a_file_that_changed_since_the_run_stays(account, pair, changed, request):
    name = _path(pair[changed]).removeprefix("files/zz/")
    account.file(name, request.node.name[::-1], **{"X-OC-Mtime": "946684800"})
    assert _stays(account, pair[1], pair[2]) == "changed since last night"


def test_a_copy_without_its_keeper_stays(account, pair):
    keeper, copy, path = pair
    name = urllib.parse.quote(_path(keeper).removeprefix("files/zz/"))
    assert account.http(f"{FILES}/{name}", method="DELETE")[0] == 204
    assert _stays(account, copy, path) == "no longer in this list"


@pytest.mark.parametrize("app", ["photos", "files_trashbin"])
def test_nothing_goes_without_the_app(account, pair, app):
    why = {"photos": "the albums cannot be read", "files_trashbin": "your trash is off"}
    _occ("app:disable", app)
    time.sleep(CACHE)
    try:
        assert _stays(account, pair[1], pair[2]) == why[app]
    finally:
        _occ("app:enable", app)
        time.sleep(CACHE)


@pytest.mark.parametrize("scope", ["user", "app"])
def test_a_file_larger_than_the_trash_stays(account, pair, scope):
    """The trash deletes such a file for good."""
    size = "files_trashbin", "trashbin_size"
    on, off = {
        "user": (("user:setting", USER, *size, "1"),
                 ("user:setting", USER, *size, "--delete")),
        "app": (("config:app:set", *size, "--value=1"), ("config:app:delete", *size)),
    }[scope]  # fmt: skip
    _occ(*on)
    time.sleep(CACHE)
    try:
        assert _stays(account, pair[1], pair[2]) == "larger than the trash takes"
    finally:
        _occ(*off)
        time.sleep(CACHE)


@pytest.mark.parametrize(
    "value", ['[" ZZ//pru\\u0308f/"]', '[["/a"]]', "/a"], ids=["case", "list", "text"]
)
def test_a_photo_in_a_protected_folder_stays(account, photos, value):
    """The umlaut is decomposed. A value that is no list of paths protects all."""
    account.folder("prüf")
    keeper, copy = account.file("pk.jpg", "p"), account.file("prüf/p.jpg", "p")
    account.copies(keeper, copy)
    _occ("config:app:set", "rueckschau", "protected_folders", f"--value={value}")
    time.sleep(CACHE)
    try:
        assert _stays(account, copy, "files/zz/prüf/p.jpg") == "in a protected folder"
    finally:
        _occ("config:app:delete", "rueckschau", "protected_folders")
        time.sleep(CACHE)


def test_a_failed_delete_leaves_the_file(account, photos):
    account.folder("ro")
    keeper, copy = account.file("rok.jpg", "r"), account.file("ro/r.jpg", "r")
    account.copies(keeper, copy)
    data = "$(php /var/www/html/occ config:system:get datadirectory)"
    folder = f"{data}/{USER}/files/zz/ro"
    assert www(f'chmod 555 "{folder}"').returncode == 0
    try:
        why = _stays(account, copy, "files/zz/ro/r.jpg")
    finally:
        assert www(f'chmod 755 "{folder}"').returncode == 0
    assert why == "the trash did not take the file"


def test_a_delete_for_good_is_reported(account, pair):
    done = account.trash(pair[1], **{"X-NC-Skip-Trashbin": "true"})
    assert (done["trashed"], done["deleted"]) == ([], [pair[1]])


def test_copies_of_one_name_all_go_to_the_trash(account, photos):
    """The trash deletes a file of the same name and second for good."""
    names = ("one", "two", "three", "four")
    for name in names:
        account.folder(name)
    keeper = account.file("samek.jpg", "s")
    copies = [account.file(f"{name}/same.jpg", "s") for name in names]
    account.copies(keeper, *copies)

    def _click(seconds):
        time.sleep(seconds)
        return account.trash(*copies)

    with ThreadPoolExecutor() as pool:
        first, second = pool.map(_click, (0, 1))
    assert first["trashed"] == copies
    assert "still running" in second["error"]
    paths = {_path(copy) for copy in copies}
    assert len(paths) == 4
    assert all(path.startswith("files_trashbin/files/same.jpg.d") for path in paths)


LIVE = (
    '<d:propertyupdate xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns"><d:set>'
    "<d:prop><nc:metadata-files-live-photo>{}</nc:metadata-files-live-photo></d:prop>"
    "</d:set></d:propertyupdate>"
)


def test_the_videos_of_live_photos_go_and_come_back(account, photos):
    """Nextcloud moves the video with the photo. The videos have one name."""
    copies, videos = [], []
    for ext in ("HEIC", "heif", "jpeg", "jpg"):
        account.folder(f"live{ext}")
        copy = account.file(f"live{ext}/l.{ext}", "l")
        video = account.file(f"live{ext}/l.MOV")
        for name, peer in ((f"l.{ext}", video), ("l.MOV", copy)):
            path = f"{FILES}/live{ext}/{name}"
            body = LIVE.format(peer).encode()
            assert account.http(path, body, method="PROPPATCH")[0] == 207
        copies.append(copy)
        videos.append(video)
    account.copies(account.file("livek.jpg", "l"), *copies)
    assert account.trash(*copies)["trashed"] == copies
    paths = {_path(video) for video in videos}
    assert len(paths) == 4
    assert all(path.startswith("files_trashbin/files/l.MOV.d") for path in paths)
    account.api("cleanup/restore", {"ids": copies})
    assert all(_path(i).startswith("files/zz/live") for i in copies + videos)


def test_only_an_admin_with_a_token_sets_the_protected_folders(account):
    path, data = "/apps/rueckschau/protected", {"folders": "/zz"}
    assert account.http(path, data)[0] == 403
    assert _http(path, data, token=False)[0] == 412
    stored = "config:app:get", "--default-value=", "rueckschau", "protected_folders"
    assert not _occ(*stored).strip()


def test_the_taste_does_nothing_when_the_user_turned_it_off(account):
    sharper, tasty = account.file("a.jpg"), account.file("b.jpg")
    account.stage(
        {"fileid": sharper, "motif": 1, "scene": 1, "shot": 80, "taste": 10},
        {"fileid": tasty, "motif": 1, "scene": 1, "shot": 79, "taste": 90},
    )
    assert _shown(account.api("collections/years:1999")) == [tasty]
    _occ("user:setting", USER, "rueckschau", "taste", "0")
    try:
        assert _shown(account.api("collections/years:1999")) == [sharper]
    finally:
        _occ("user:setting", USER, "rueckschau", "taste", "--delete")
