"""The copies review against a Nextcloud stack, with files that the tests make.

Runs only with ``RUECKSCHAU_DEVSTACK=1``, the app enabled and
``RUECKSCHAU_TEST_PASSWORD`` for the admin, like test_app.py. The tests
upload four small files into the folder ``rs-copies-test`` of the admin, seed
the copies file of the year 1999 and move files to the trash and back. The
folder, its trash entries, the copies file, the protected folders and the
skipped groups are removed again.
"""

import base64
import json
import os
import re
import time
import xml.etree.ElementTree as ET

import pytest
from conftest import www
from test_app import URL, USER, _bridge, _http, _occ
from test_app import _post as _redirect

pytestmark = pytest.mark.skipif(
    os.environ.get("RUECKSCHAU_DEVSTACK") != "1", reason="needs RUECKSCHAU_DEVSTACK=1"
)
FOLDER = "rs-copies-test"
FILES = f"/remote.php/dav/files/{USER}/"
TRASH = f"/remote.php/dav/trashbin/{USER}/"
JPEG = base64.b64decode(
    "/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////"
    "////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgB"
    "AQABPxA="
)
HEADER = "group\tfileid\tkeeper\tcos\tw\th\n"
PAGE = "/apps/rueckschau/copies/1999"
PROPFIND = {"Depth": "0", "Content-Type": "application/xml"}
FILEID = (
    b'<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
    b"<d:prop><oc:fileid/></d:prop></d:propfind>"
)
LOCATION = (
    b'<d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns">'
    b"<d:prop><nc:trashbin-original-location/></d:prop></d:propfind>"
)
FAVORITE = (
    b'<d:propertyupdate xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
    b"<d:set><d:prop><oc:favorite>1</oc:favorite></d:prop></d:set></d:propertyupdate>"
)


def _dav(method, path, data=None, headers=None):
    return _http(path, data, method=method, headers=headers)


def _upload(name):
    status, _ = _dav("PUT", FILES + f"{FOLDER}/{name}", JPEG + name.encode())
    assert status in (201, 204), (name, status)
    status, body = _dav("PROPFIND", FILES + f"{FOLDER}/{name}", FILEID, PROPFIND)
    return int(re.search(r"<oc:fileid>(\d+)</oc:fileid>", body)[1])


def _trash():
    status, body = _dav("PROPFIND", TRASH + "trash", LOCATION, {"Depth": "1"})
    assert status == 207, status
    found = {}
    for item in ET.fromstring(body):
        href = item.findtext("{DAV:}href")
        where = (
            item.findtext(".//{http://nextcloud.org/ns}trashbin-original-location")
            or ""
        )
        where = where.lstrip("/")
        if where and where.startswith(FOLDER):
            found[where] = href
    return found


def _purge_trash():
    for href in _trash().values():
        _dav("DELETE", href)


def _seed(tmp_path, rows):
    text = HEADER + "".join("\t".join(str(c) for c in row) + "\n" for row in rows)
    (tmp_path / "copies.tsv").write_text(text)
    assert _bridge("copies", "1999", str(tmp_path / "copies.tsv")).returncode == 0


def _rows(ids, member_size="400\t300"):
    keeper, *members = ids
    return [f"{keeper}\t{keeper}\t1\t1.0\t800\t600".split("\t")] + [
        f"{keeper}\t{m}\t0\t0.99\t{member_size}".split("\t") for m in members
    ]


def _wait(done):
    for _ in range(40):
        if done():
            return
        time.sleep(3)
    pytest.fail("the stack did not follow the app state")


def _exists(name):
    return _dav("GET", FILES + f"{FOLDER}/{name}")[0] == 200


def _post(group, action, ids=(), csrf=True):
    return _http(
        f"{PAGE}/{group}", {"action": action, "ids[]": [str(i) for i in ids]}, csrf
    )


def _cleanup(enabled):
    _dav("DELETE", FILES + FOLDER)
    _purge_trash()
    _dav("DELETE", TRASH + "trash/" + FOLDER)
    www('rm -f "$1/copies-1999.tsv"', enabled)
    _occ("config:app:delete", "rueckschau", "protected_folders")
    _occ("user:setting", USER, "rueckschau", "skipped-1999", "--delete")
    _occ("user:setting", USER, "files_trashbin", "trashbin_size", "--delete")


@pytest.fixture
def tree(bridge_dir, tmp_path):
    """Upload four files, seed one group of them, remove everything after."""
    _cleanup(bridge_dir)
    for path in (FOLDER, f"{FOLDER}/prot"):
        assert _dav("MKCOL", FILES + path)[0] == 201
    ids = {n: _upload(n) for n in ("keep.jpg", "a.jpg", "b.jpg", "prot/c.jpg")}
    order = [ids[n] for n in ("keep.jpg", "a.jpg", "b.jpg", "prot/c.jpg")]
    _seed(tmp_path, _rows(order))
    yield ids
    _cleanup(bridge_dir)


def _journal(bridge_dir):
    found = www('cat "$1/journal.tsv"', bridge_dir).stdout
    return [r.split("\t")[1:] for r in found.splitlines() if "\ttrash:1999:" in r]


def test_trash_moves_a_member_to_the_trash_and_it_restores(tree, bridge_dir):
    """A trashed member is in the trash of the owner, and a restore brings it back."""
    code, page = _http(PAGE, csrf=False)
    assert code == 200
    assert len(re.findall(r"<input type=\"checkbox\"[^>]* checked", page)) == 3
    assert "Photos that can go to the trash: 3" in page
    code, _ = _post(tree["keep.jpg"], "trash", [tree["a.jpg"]], csrf=False)
    assert code == 412
    assert _exists("a.jpg")
    status, _ = _post(tree["keep.jpg"], "trash", [tree["a.jpg"]])
    assert status == 303
    assert not _exists("a.jpg")
    assert _exists("keep.jpg")
    (href,) = [v for k, v in _trash().items() if k.endswith("/a.jpg")]
    name = href.rsplit("/", 1)[1]
    status, _ = _dav(
        "MOVE", href, headers={"Destination": URL + TRASH + "restore/" + name}
    )
    assert status == 201
    assert _exists("a.jpg")
    assert _journal(bridge_dir)[-1] == [
        f"trash:1999:{tree['keep.jpg']}",
        str(tree["a.jpg"]),
        "",
    ]


def test_favorite_member_is_refused(tree):
    """A favorite is shown without a checkbox and stays after a post for it."""
    status, _ = _dav("PROPPATCH", FILES + f"{FOLDER}/b.jpg", FAVORITE)
    assert status == 207
    page = _http(PAGE)[1]
    assert "Not offered: favorite" in page
    assert len(re.findall(r"<input type=\"checkbox\"[^>]* checked", page)) == 2
    status, _ = _post(tree["keep.jpg"], "trash", [tree["b.jpg"]])
    assert status == 303
    assert _exists("b.jpg")
    assert _trash() == {}


def test_protected_folder_member_is_refused(tree):
    """The admin form sets the folders; a member below one is never trashed."""
    status, _ = _http("/apps/rueckschau/protected", {"folders": f"/{FOLDER}/prot/\n"})
    assert status == 303
    stored = _occ("config:app:get", "rueckschau", "protected_folders").strip()
    assert json.loads(stored) == [f"/{FOLDER}/prot"]
    assert "Not offered: protected folder" in _http(PAGE)[1]
    _post(tree["keep.jpg"], "trash", [tree["prot/c.jpg"]])
    assert _exists("prot/c.jpg")
    assert _trash() == {}
    assert _http("/apps/rueckschau/protected", {"folders": "/a/../b"})[0] == 400


@pytest.mark.parametrize("size", ["1600\t1200", "800\t600"])
def test_member_without_fewer_pixels_than_the_keeper_is_refused(tree, tmp_path, size):
    """A member with more or equal pixels is not offered and stays."""
    _seed(tmp_path, _rows(list(tree.values()), size))
    assert "No group is left" in _http(PAGE)[1]
    _post(tree["keep.jpg"], "trash", [tree["a.jpg"]])
    assert _exists("a.jpg")
    assert _trash() == {}


TRASH_SIZE = "files_trashbin", "trashbin_size"


@pytest.mark.parametrize(
    ("limit", "unlimit"),
    [
        (("user:setting", USER, *TRASH_SIZE, "1"),
         ("user:setting", USER, *TRASH_SIZE, "--delete")),
        (("config:app:set", *TRASH_SIZE, "--value=1"),
         ("config:app:delete", *TRASH_SIZE)),
    ],
    ids=["user", "app"],
)  # fmt: skip
def test_a_file_larger_than_the_trash_takes_stays(tree, bridge_dir, limit, unlimit):
    """A file at the trash size limit stays; a delete would remove it for good.

    The web process caches app values for 3 s, so the test waits after each change.
    """
    _occ(*limit)
    time.sleep(4)
    try:
        _post(tree["keep.jpg"], "trash", [tree["a.jpg"]])
    finally:
        _occ(*unlimit)
        time.sleep(4)
    assert _exists("a.jpg")
    assert _trash() == {}
    assert _journal(bridge_dir)[-1] == [
        f"trash:1999:{tree['keep.jpg']}",
        "",
        str(tree["a.jpg"]),
    ]


def test_a_member_deleted_for_good_is_reported(tree, bridge_dir):
    """A member that the trash does not keep counts as deleted, not as trashed."""
    admin = {"user": USER, "password": os.environ["RUECKSCHAU_TEST_PASSWORD"]}
    query = _redirect(
        admin,
        f"{PAGE}/{tree['keep.jpg']}",
        {"action": "trash", "ids[]": [tree["a.jpg"]]},
        {"X-NC-Skip-Trashbin": "true"},
    )[1]
    assert (query["trashed"], query["deleted"]) == (["0"], ["1"])
    assert not _exists("a.jpg")
    assert _trash() == {}
    lines = www('cat "$1/journal.tsv"', bridge_dir).stdout.splitlines()
    assert lines[-1].split("\t")[1:] == [
        f"deleted:1999:{tree['keep.jpg']}",
        str(tree["a.jpg"]),
        "",
    ]
    page = _http(PAGE + "?trashed=0&deleted=1")[1]
    assert "1 deleted for good: the trash did not keep them." in page
    assert "Nothing selected" not in page


def test_a_member_changed_since_the_run_is_refused(tree, bridge_dir):
    """A member that is newer than the copies file is refused and not trashed."""
    time.sleep(2)
    status, _ = _dav("PUT", FILES + f"{FOLDER}/a.jpg", JPEG + b"changed")
    assert status in (201, 204)
    _post(tree["keep.jpg"], "trash", [tree["a.jpg"], tree["b.jpg"]])
    assert _exists("a.jpg")
    assert not _exists("b.jpg")
    (trashed,) = _trash()
    assert trashed.endswith("/b.jpg")
    assert _journal(bridge_dir)[-1] == [
        f"trash:1999:{tree['keep.jpg']}",
        str(tree["b.jpg"]),
        str(tree["a.jpg"]),
    ]


def test_a_changed_keeper_refuses_the_whole_group(tree):
    """A keeper that is newer than the copies file stops every member."""
    time.sleep(2)
    status, _ = _dav("PUT", FILES + f"{FOLDER}/keep.jpg", JPEG + b"changed")
    assert status in (201, 204)
    page = _http(PAGE)[1]
    assert "No group is left" in page
    _post(tree["keep.jpg"], "trash", [tree["a.jpg"]])
    assert _exists("a.jpg")
    assert _trash() == {}


def test_a_repeated_id_is_trashed_once(tree, bridge_dir):
    """The same id twice in one post counts once."""
    _post(tree["keep.jpg"], "trash", [tree["a.jpg"], tree["a.jpg"]])
    assert not _exists("a.jpg")
    assert _journal(bridge_dir)[-1] == [
        f"trash:1999:{tree['keep.jpg']}",
        str(tree["a.jpg"]),
        "",
    ]


def test_a_member_of_two_groups_goes_once(tree, tmp_path, bridge_dir):
    """After the first group trashed the file, the second group refuses it."""
    keep, a, b = tree["keep.jpg"], tree["a.jpg"], tree["b.jpg"]
    _seed(tmp_path, _rows([keep, a]) + _rows([b, a]))
    assert "Groups left: 2" in _http(PAGE)[1]
    _post(keep, "trash", [a])
    assert not _exists("a.jpg")
    _post(b, "trash", [a])
    assert _journal(bridge_dir)[-2:] == [
        [f"trash:1999:{keep}", str(a), ""],
        [f"trash:1999:{b}", "", str(a)],
    ]
    assert len(_trash()) == 1


def test_only_groups_with_an_offered_member_count(tree, tmp_path):
    """A group whose members are all refused is neither counted nor shown."""
    keep, a, b, c = (tree[n] for n in ("keep.jpg", "a.jpg", "b.jpg", "prot/c.jpg"))
    _seed(tmp_path, _rows([keep, a]) + _rows([b, c]))
    status, _ = _dav("PROPPATCH", FILES + f"{FOLDER}/a.jpg", FAVORITE)
    assert status == 207
    page = _http(PAGE)[1]
    assert "Groups left: 1" in page
    assert "Photos that can go to the trash: 1" in page
    assert f'alt="Photo {b}"' in page
    assert f'alt="Photo {a}"' not in page


def test_a_member_of_two_groups_follows_the_keeper_of_each(tree, tmp_path):
    """The page checks a member of two groups against the keeper of each group."""
    a, b = tree["a.jpg"], tree["b.jpg"]
    gone = 2**31 - 1
    _seed(tmp_path, _rows([gone, a]) + _rows([b, a]))
    page = _http(PAGE)[1]
    assert "Groups left: 1" in page
    assert f'alt="Photo {b}"' in page


def test_the_page_after_a_post_says_what_happened(tree):
    """Reasons are counted by key; an empty submit and a stale group have a message."""
    assert _post(tree["keep.jpg"], "trash")[0] == 303
    assert "Nothing selected" in _http(PAGE + "?trashed=0")[1]
    page = _http(PAGE + "?trashed=1&why[favorite]=2&why[x]=5")[1]
    assert "1 moved to the trash, 2 refused: 2 favorite." in page
    assert _post(424242, "trash", [1])[0] == 303
    assert "not in the file any more" in _http(PAGE + "?stale=1")[1]


def test_the_keeper_and_foreign_ids_are_refused(tree):
    """Only members of the group can go; the keeper and other ids stay."""
    _post(tree["keep.jpg"], "trash", [tree["keep.jpg"], 1])
    assert _exists("keep.jpg")
    assert _trash() == {}


def test_skip_hides_the_group(tree):
    """A skipped group is gone from the page and the count."""
    assert _post(tree["keep.jpg"], "skip")[0] == 303
    page = _http(PAGE)[1]
    assert "Groups left: 0" in page
    assert "No group is left" in page
    assert _post(tree["keep.jpg"], "other")[0] == 400


def test_nothing_goes_without_the_trash_app(tree):
    """With the trash app disabled every member is refused and no file is deleted."""
    _occ("app:disable", "files_trashbin")
    try:
        _wait(lambda: "No group is left" in _http(PAGE)[1])
        _post(tree["keep.jpg"], "trash", [tree["a.jpg"]])
        assert _exists("a.jpg")
    finally:
        _occ("app:enable", "files_trashbin")
        _wait(lambda: _dav("PROPFIND", TRASH + "trash", LOCATION)[0] == 207)
    assert _trash() == {}


def test_copies_page_is_for_admins_only(tree):
    """A user outside the admin group gets 403 on the page and on the POST."""
    user = os.environ.get("RUECKSCHAU_TEST_NONADMIN")
    password = os.environ.get("RUECKSCHAU_TEST_NONADMIN_PASSWORD")
    if not (user and password):
        pytest.skip(
            "set RUECKSCHAU_TEST_NONADMIN and RUECKSCHAU_TEST_NONADMIN_PASSWORD"
        )
    assert _http(PAGE, user=user, password=password)[0] == 403
    data = {"action": "trash", "ids[]": [str(tree["a.jpg"])]}
    group = tree["keep.jpg"]
    status = _http(f"{PAGE}/{group}", data, user=user, password=password)[0]
    assert status == 403
    assert _exists("a.jpg")


def test_year_without_a_copies_file_is_not_found(bridge_dir):
    """A year with no copies file gives 404."""
    assert _http("/apps/rueckschau/copies/1997")[0] == 404
