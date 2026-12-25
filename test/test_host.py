"""Host side against a Nextcloud stack: export.sql and inventory.sql.

Runs only with ``RUECKSCHAU_DEVSTACK=1`` and a running stack. The containers
and the user come from ``RUECKSCHAU_PODMAN`` (podman), ``RUECKSCHAU_APP_CONTAINER``
(nextcloud-app), ``RUECKSCHAU_DB_CONTAINER`` (nextcloud-db) and
``RUECKSCHAU_TEST_USER`` (admin). ``RUECKSCHAU_IMAGE`` is the engine image that
checks the exported manifest. The tests change nothing in the stack.
"""

import json
import os
import subprocess

import pytest
from conftest import MANIFEST_COLUMNS, REPO, psql

pytestmark = pytest.mark.skipif(
    os.environ.get("RUECKSCHAU_DEVSTACK") != "1", reason="needs RUECKSCHAU_DEVSTACK=1"
)
PODMAN = os.environ.get("RUECKSCHAU_PODMAN", "podman")
APP = os.environ.get("RUECKSCHAU_APP_CONTAINER", "nextcloud-app")
DB = os.environ.get("RUECKSCHAU_DB_CONTAINER", "nextcloud-db")
USER = os.environ.get("RUECKSCHAU_TEST_USER", "admin")


def _occ(*args: str) -> str:
    cmd = [PODMAN, "exec", "-u", "www-data", APP, "php", "/var/www/html/occ", *args]
    return subprocess.run(cmd, capture_output=True, text=True, check=True).stdout


@pytest.fixture(scope="module")
def manifest(tmp_path_factory):
    """Run export.sql for the test user and write the manifest."""
    state = tmp_path_factory.mktemp("host-state")
    (state / "export").mkdir()
    out = psql((REPO / "sql" / "export.sql").read_text(), "-v", f"uid={USER}")
    (state / "export" / "manifest.tsv").write_text(out)
    return state


def _engine_rejects(path) -> str:
    """Return the error of the engine's ``read_manifest`` for a file, or ``""``.

    The dev stack tests need ``RUECKSCHAU_IMAGE``: without it the test fails.
    """
    image = os.environ.get("RUECKSCHAU_IMAGE")
    assert image, "set RUECKSCHAU_IMAGE to the engine image for the dev stack tests"
    code = "from pathlib import Path; from photosieve.data import read_manifest; "
    code += f"read_manifest(Path('/m/{path.name}'))"
    cmd = [PODMAN, "run", "--rm", "--network", "none", "--entrypoint", "python",
           "-v", f"{path.parent}:/m:ro,Z", image, "-c", code]  # fmt: skip
    proc = subprocess.run(cmd, capture_output=True, text=True, check=False)
    return "" if proc.returncode == 0 else proc.stderr or f"exit {proc.returncode}"


def _rows(path) -> list[dict[str, str]]:
    return [
        dict(zip(MANIFEST_COLUMNS, line.split("\t"), strict=True))
        for line in path.read_text().splitlines()
    ]


def test_export_parses_and_previews_exist(manifest):
    """export.sql output has the golden format; its previews exist."""
    path = manifest / "export" / "manifest.tsv"
    rows = _rows(path)
    assert len(rows) > 0
    assert _engine_rejects(path) == ""
    instanceid = _occ("config:system:get", "instanceid").strip()
    root = f"/var/www/html/data/appdata_{instanceid}/preview"
    for row in rows:
        rel = row["preview"]
        if rel:
            subprocess.run(
                [PODMAN, "exec", APP, "test", "-f", f"{root}/{rel}"], check=True
            )


def _rolled_back(setup: str, script: str, *args: str) -> str:
    """Run setup and a script of the repo in one transaction, then roll back.

    ``args`` are more psql options; the default user is the test user.
    """
    sql = f"BEGIN;\n{setup}\n{(REPO / 'sql' / script).read_text()}\nROLLBACK;\n"
    cmd = [PODMAN, "exec", "-i", "-u", "postgres", DB, "psql", "-q", "-U",
           "nextcloud", "-d", "nextcloud", "-At", "-F", "\t", "-v",
           "ON_ERROR_STOP=1", "-v", f"uid={USER}", *args]  # fmt: skip
    out = subprocess.run(cmd, input=sql, capture_output=True, text=True, check=True)
    assert psql("SELECT count(*) FROM oc_memories_planet WHERE osm_id < 0;") == "0\n"
    assert psql("SELECT count(*) FROM oc_share WHERE id < 0;") == "0\n"
    return out.stdout


def _places(town: int, country: int, names: str = "") -> str:
    return (
        "INSERT INTO oc_memories_planet (osm_id, name, other_names, admin_level) "
        f"VALUES (-901, E'Test\\tland', '{names}', 2), "
        "(-902, 'Test town', '{\"de\": \"Stadt\"}', 8), "
        "(-903, 'Test quarter', NULL, 10), (-904, 'Europe/Test', NULL, -7);\n"
        "INSERT INTO oc_memories_places (fileid, osm_id) VALUES "
        f"({town}, -901), ({town}, -902), ({town}, -903), ({town}, -904), "
        f"({country}, -901), ({country}, -904);\n"
    )


def test_export_place_is_the_smallest_named_area(manifest):
    """Town over country; quarters and time zones never; tabs become spaces."""
    ids = [int(r["fileid"]) for r in _rows(manifest / "export" / "manifest.tsv")]
    town, country = ids[:2]
    path = manifest / "export" / "places.tsv"
    path.write_text(_rolled_back(_places(town, country), "export.sql"))
    assert _engine_rejects(path) == ""
    place = {int(r["fileid"]): r["place"] for r in _rows(path)}
    assert place[town] == "Test town"
    assert place[country] == "Test land"
    assert {v for k, v in place.items() if k not in (town, country)} == {""}


@pytest.mark.parametrize(
    ("lang", "names", "name"),
    [
        ("de_DE", '{"en": "Testland", "de": "Test\\tstaat"}', "Test staat"),
        ("fr", '{"en": "Testland", "de": "Teststaat"}', "Testland"),
        (None, '{"en": "Testland"}', "Testland"),
        ("de", '{"de": ""}', "Test land"),
        ("de", "[]", "Test land"),
        ("de", "no json", "Test land"),
    ],
)
def test_export_country_has_the_language_of_the_user(manifest, lang, names, name):
    """The user's language, then English, then the local name; no error on bad JSON."""
    ids = [int(r["fileid"]) for r in _rows(manifest / "export" / "manifest.tsv")]
    town, country = ids[:2]
    setup = (
        f"DELETE FROM oc_preferences WHERE userid = '{USER}' AND appid = 'core' "
        "AND configkey = 'lang';\n"
    )
    if lang is not None:
        setup += (
            "INSERT INTO oc_preferences (userid, appid, configkey, configvalue) "
            f"VALUES ('{USER}', 'core', 'lang', '{lang}');\n"
        )
    path = manifest / "export" / "country.tsv"
    path.write_text(_rolled_back(setup + _places(town, country, names), "export.sql"))
    rows = {int(r["fileid"]): r for r in _rows(path)}
    assert rows[town]["country"] == rows[country]["country"] == name
    assert rows[town]["place"] == "Test town"
    assert {r["country"] for i, r in rows.items() if i not in (town, country)} == {""}


def test_export_names_the_people_of_the_user(manifest):
    """Each named person counts once per photo; other users and no name never."""
    ids = [int(r["fileid"]) for r in _rows(manifest / "export" / "manifest.tsv")]
    first, second = ids[:2]
    clusters = ((-901, "Test\tBo", USER), (-902, "Test Ada", USER),
                (-903, "", USER), (-904, "Test Eve", "other"))  # fmt: skip
    faces = ((first, -901, USER), (first, -902, USER), (first, -902, USER),
             (first, -903, USER), (first, -904, "other"),
             (second, -903, USER))  # fmt: skip
    setup = "".join(
        "INSERT INTO oc_recognize_face_clusters (id, title, user_id) "
        f"VALUES ({cid}, '{title}', '{user}');\n"
        for cid, title, user in clusters
    ) + "".join(
        "INSERT INTO oc_recognize_face_detections "
        "(id, user_id, file_id, x, y, height, width, cluster_id, face_vector) "
        f"VALUES ({-901 - i}, '{user}', {fid}, 0, 0, 0, 0, {cid}, '[]');\n"
        for i, (fid, cid, user) in enumerate(faces)
    )
    path = manifest / "export" / "people.tsv"
    path.write_text(_rolled_back(setup, "export.sql"))
    assert _engine_rejects(path) == ""
    rows = {int(r["fileid"]): json.loads(r["people"]) for r in _rows(path)}
    shown = {name for name in rows[first] if name.startswith("Test")}
    assert shown == {"Test\tBo", "Test Ada"}
    assert len(rows[first]) == len(set(rows[first]))
    assert not [name for name in rows[second] if name.startswith("Test")]


GUEST = "rueckschau-test-guest"


def _share(sid: int, kind: int, to: str, source: int, **extra: object) -> str:
    """One row of ``oc_share`` from the test user; ``extra`` overrides columns."""
    row = {"id": sid, "share_type": kind, "share_with": f"'{to}'",
           "uid_owner": f"'{USER}'", "item_type": "'folder'",
           "file_source": source, "permissions": 31, "accepted": 1}  # fmt: skip
    row.update(extra)
    cols, vals = ", ".join(row), ", ".join(str(v) for v in row.values())
    return f"INSERT INTO oc_share ({cols}) VALUES ({vals});\n"


def _under(folder: str) -> tuple[int, set[int]]:
    """The file id of a folder of the test user and the photos below it."""
    home = f"(SELECT numeric_id FROM oc_storages WHERE id = 'home::{USER}')"
    fid = psql(f"SELECT fileid FROM oc_filecache WHERE storage = {home} "
               f"AND path = 'files/{folder}';")  # fmt: skip
    ids = psql(
        "SELECT m.fileid FROM oc_memories m "
        "JOIN oc_filecache fc ON fc.fileid = m.fileid "
        f"WHERE fc.storage = {home} AND fc.path LIKE 'files/{folder}/%' "
        "AND NOT m.isvideo AND NOT m.orphan;"
    )
    return int(fid), {int(i) for i in ids.split()}


def test_export_shares_count_only_when_accepted(manifest, tmp_path):
    """Shares to the user or a group of the user count; refused or pending do not.

    Only the files in the home storage of a user are own files of that user.
    """
    folders = [_under(f"Synthetic/{year}") for year in (2021, 2022, 2023, 2024)]
    if any(not ids for _, ids in folders):
        pytest.skip("needs photos in Synthetic/2021 to Synthetic/2024 of the test user")
    (user, mine), (group, ours), (refused, _), (pending, later) = folders
    single = min(later)
    setup = (
        "INSERT INTO oc_group_user (gid, uid) VALUES ('rueckschau-test', "
        f"'{GUEST}');\n"
        + _share(-9101, 0, GUEST, user)
        + _share(-9102, 1, "rueckschau-test", group)
        + _share(-9103, 1, "rueckschau-test", refused)
        + _share(-9104, 2, GUEST, refused, parent=-9103, permissions=0)
        + _share(-9105, 0, GUEST, pending, accepted=0)
        + _share(-9106, 0, GUEST, pending, expiration="now() - interval '1 day'")
        + _share(-9107, 0, GUEST, single, item_type="'file'")
        + _share(-9108, 0, "rueckschau-test-other", pending)
    )
    path = tmp_path / "shares.tsv"
    path.write_text(_rolled_back(setup, "export.sql", "-v", f"uid={GUEST}"))
    assert _engine_rejects(path) == ""
    assert {int(r["fileid"]) for r in _rows(path)} == mine | ours | {single}
    assert {r["own"] for r in _rows(path)} == {"f"}
    assert {r["own"] for r in _rows(manifest / "export" / "manifest.tsv")} == {"t"}
    owner = _rolled_back(setup, "export.sql")
    assert owner == (manifest / "export" / "manifest.tsv").read_text()


def test_export_skips_a_shared_folder_in_the_trash(manifest):
    """A share whose folder is in the trash of its owner counts no photo."""
    fid, ids = _under("Synthetic/2021")
    if not ids:
        pytest.skip("needs photos in Synthetic/2021 of the test user")
    home = f"(SELECT numeric_id FROM oc_storages WHERE id = 'home::{USER}')"
    old = "files/Synthetic/2021"
    setup = _share(-9111, 0, GUEST, fid) + (
        f"UPDATE oc_filecache SET path = 'files_trashbin/files/2021.d1' || "
        f"substr(path, {len(old) + 1}) WHERE storage = {home} "
        f"AND (path = '{old}' OR path LIKE '{old}/%');\n"
    )
    out = _rolled_back(setup, "export.sql", "-v", f"uid={GUEST}")
    assert not {int(line.split("\t")[0]) for line in out.splitlines()} & ids
    assert _rolled_back(_share(-9111, 0, GUEST, fid), "export.sql", "-v",
                        f"uid={GUEST}")  # fmt: skip


def test_export_marks_the_favorites_made_in_the_feed(manifest, tmp_path):
    """A favorite with a record of the feed is a feed favorite; nothing else is."""
    _, ids = _under("Synthetic/2021")
    if len(ids) < 3:
        pytest.skip("needs 3 photos in Synthetic/2021 of the test user")
    a, b, c = sorted(ids)[:3]
    category = (
        f"SELECT id FROM oc_vcategory WHERE uid = '{USER}' AND type = 'files' "
        "AND category = '_$!<Favorite>!$_'"
    )
    setup = (
        f"INSERT INTO oc_vcategory (uid, type, category) SELECT '{USER}', 'files', "
        f"'_$!<Favorite>!$_' WHERE NOT EXISTS ({category});\n"
        f"DELETE FROM oc_vcategory_to_object WHERE categoryid = ({category}) "
        f"AND objid IN ({a}, {b}, {c});\n"
        "INSERT INTO oc_vcategory_to_object (objid, categoryid, type) "
        f"SELECT f, ({category}), 'files' FROM unnest(ARRAY[{a}, {b}]) f;\n"
        "INSERT INTO oc_rueckschau_decisions (user_id, kind, object) VALUES "
        f"('{USER}', 'favorite-feed', '{a}'), ('{USER}', 'favorite-feed', '{c}'), "
        f"('{GUEST}', 'favorite-feed', '{b}');\n"
    )
    path = tmp_path / "favorites.tsv"
    path.write_text(_rolled_back(setup, "export.sql"))
    assert _engine_rejects(path) == ""
    rows = {int(r["fileid"]): (r["favorite"], r["feed_favorite"]) for r in _rows(path)}
    assert [rows[a], rows[b], rows[c]] == [("t", "t"), ("t", "f"), ("f", "f")]
    assert {r[1] for i, r in rows.items() if i not in (a, b, c)} == {"f"}


def test_inventory_counts_gps_and_places(manifest):
    """with_gps counts photos with a position, with_place those with a place."""
    rows = _rows(manifest / "export" / "manifest.tsv")
    year = {int(r["fileid"]): int(r["year"]) for r in rows}
    town, country = list(year)[:2]
    ids = ",".join(map(str, year))
    setup = _places(town, country) + (
        f"UPDATE oc_memories SET lat = NULL, lon = NULL WHERE fileid IN ({ids});"
        f"UPDATE oc_memories SET lat = 41.15, lon = -8.61 WHERE fileid = {town};"
    )
    inventory = [
        line.split("\t")
        for line in _rolled_back(setup, "inventory.sql").splitlines()
        if line[:4].isdigit()
    ]
    gps, place = {}, {}
    for row in inventory[: len(set(year.values()))]:
        gps[int(row[0])], place[int(row[0])] = int(row[-2]), int(row[-1])
    want_place = {y: [year[town], year[country]].count(y) for y in place}
    assert gps == {y: int(y == year[town]) for y in gps}
    assert place == want_place


def test_inventory_runs():
    """inventory.sql runs for the test user."""
    out = psql((REPO / "sql" / "inventory.sql").read_text(), "-v", f"uid={USER}")
    assert "Photos of the user per year" in out
