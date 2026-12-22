"""Host side against a Nextcloud stack: export.sql and rueckschau-apply.sh.

Runs only with ``RUECKSCHAU_DEVSTACK=1`` and a running stack. The containers
and the user come from ``RUECKSCHAU_PODMAN`` (podman), ``RUECKSCHAU_APP_CONTAINER``
(nextcloud-app), ``RUECKSCHAU_DB_CONTAINER`` (nextcloud-db) and
``RUECKSCHAU_TEST_USER`` (admin). ``RUECKSCHAU_IMAGE`` is the engine image that
checks the exported manifest. The app must be enabled. The tests add and remove
the tag ``rueckschau-1999``, restore the status file of the app, append lines to
its apply journal, and change nothing else.
"""

import os
import subprocess

import pytest
from conftest import MANIFEST_COLUMNS, PHOTO_COLUMNS, REPO, psql, www

pytestmark = pytest.mark.skipif(
    os.environ.get("RUECKSCHAU_DEVSTACK") != "1", reason="needs RUECKSCHAU_DEVSTACK=1"
)
PODMAN = os.environ.get("RUECKSCHAU_PODMAN", "podman")
APP = os.environ.get("RUECKSCHAU_APP_CONTAINER", "nextcloud-app")
DB = os.environ.get("RUECKSCHAU_DB_CONTAINER", "nextcloud-db")
USER = os.environ.get("RUECKSCHAU_TEST_USER", "admin")
TAG = "rueckschau-1999"


def _occ(*args: str) -> str:
    cmd = [PODMAN, "exec", "-u", "www-data", APP, "php", "/var/www/html/occ", *args]
    return subprocess.run(cmd, capture_output=True, text=True, check=True).stdout


def _sql(sql: str) -> None:
    cmd = [PODMAN, "exec", "-i", "-u", "postgres", DB, "psql", "-U", "nextcloud",
           "-d", "nextcloud", "-v", "ON_ERROR_STOP=1", "-c", sql]  # fmt: skip
    subprocess.run(cmd, capture_output=True, text=True, check=True)


def _snapshot() -> tuple[str, str]:
    """Favorites and all tag assignments except the test tag."""
    favorites = psql(
        "SELECT c.uid, o.objid FROM oc_vcategory_to_object o JOIN oc_vcategory c "
        "ON c.id = o.categoryid ORDER BY 1, 2;"
    )
    tags = psql(
        "SELECT t.name, t.visibility, t.editable, m.objectid "
        "FROM oc_systemtag_object_mapping m JOIN oc_systemtag t "
        f"ON t.id = m.systemtagid WHERE t.name <> '{TAG}' ORDER BY 1, 2, 3, 4;"
    )
    return favorites, tags


def _members() -> list[str]:
    return psql(
        "SELECT m.objectid FROM oc_systemtag_object_mapping m JOIN oc_systemtag t "
        f"ON t.id = m.systemtagid WHERE t.name = '{TAG}' AND t.visibility = 1 "
        "AND t.editable = 0 ORDER BY 1;"
    ).split()


@pytest.fixture(scope="module")
def manifest(tmp_path_factory):
    """Run export.sql for the test user and write the manifest."""
    state = tmp_path_factory.mktemp("host-state")
    (state / "export").mkdir()
    out = psql(
        (REPO / "sql" / "export.sql").read_text(), "-v", f"uid={USER}", "-v", "shares=0"
    )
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


def _places(town: int, country: int) -> str:
    return (
        "INSERT INTO oc_memories_planet (osm_id, name, admin_level) VALUES "
        "(-901, E'Test\\tland', 2), (-902, 'Test town', 8), "
        "(-903, 'Test quarter', 10), (-904, 'Europe/Test', -7);\n"
        "INSERT INTO oc_memories_places (fileid, osm_id) VALUES "
        f"({town}, -901), ({town}, -902), ({town}, -903), ({town}, -904), "
        f"({country}, -901), ({country}, -904);\n"
    )


def test_export_place_is_the_smallest_named_area(manifest):
    """Town over country; quarters and time zones never; tabs become spaces."""
    ids = [int(r["fileid"]) for r in _rows(manifest / "export" / "manifest.tsv")]
    town, country = ids[:2]
    path = manifest / "export" / "places.tsv"
    path.write_text(
        _rolled_back(_places(town, country), "export.sql", "-v", "shares=0")
    )
    assert _engine_rejects(path) == ""
    place = {int(r["fileid"]): r["place"] for r in _rows(path)}
    assert place[town] == "Test town"
    assert place[country] == "Test land"
    assert {v for k, v in place.items() if k not in (town, country)} == {""}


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


def test_export_shares_count_only_when_asked_for_and_accepted(manifest, tmp_path):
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
    path.write_text(
        _rolled_back(setup, "export.sql", "-v", f"uid={GUEST}", "-v", "shares=1")
    )
    assert _engine_rejects(path) == ""
    assert {int(r["fileid"]) for r in _rows(path)} == mine | ours | {single}
    assert {r["own"] for r in _rows(path)} == {"f"}
    assert {r["own"] for r in _rows(manifest / "export" / "manifest.tsv")} == {"t"}
    assert not _rolled_back(setup, "export.sql", "-v", f"uid={GUEST}", "-v", "shares=0")
    owner = _rolled_back(setup, "export.sql", "-v", "shares=1")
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
    out = _rolled_back(setup, "export.sql", "-v", f"uid={GUEST}", "-v", "shares=1")
    assert not {int(line.split("\t")[0]) for line in out.splitlines()} & ids
    assert _rolled_back(_share(-9111, 0, GUEST, fid), "export.sql", "-v",
                        f"uid={GUEST}", "-v", "shares=1")  # fmt: skip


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


def _journal(bridge_dir: str) -> list[list[str]]:
    found = www('cat "$1/journal.tsv" 2>/dev/null || true', bridge_dir)
    return [line.split("\t") for line in found.stdout.splitlines()]


def test_apply_changes_only_its_tag(manifest, bridge_dir):
    """Apply sets exactly the suggestions; a rerun and favorites stay unchanged."""
    ids = [line.split("\t")[0] for line in
           (manifest / "export" / "manifest.tsv").read_text().splitlines()]  # fmt: skip
    assert len(ids) >= 4, "the stack needs at least 4 indexed photos"
    (manifest / "select").mkdir(exist_ok=True)
    env = {**os.environ, "RUECKSCHAU_STATE": str(manifest), "RUECKSCHAU_PODMAN": PODMAN,
           "RUECKSCHAU_APP_CONTAINER": APP, "RUECKSCHAU_USER": USER}  # fmt: skip
    apply = [str(REPO / "host" / "rueckschau-apply.sh"), "1999"]
    before = _snapshot()
    header = "\t".join(PHOTO_COLUMNS)

    def seed(picks):
        (manifest / "select" / "1999-year.txt").write_text("\n".join(picks) + "\n")
        (manifest / "select" / "1999-trips.txt").write_text("")
        rows = "".join(f"{i}\t1\t-1\t0\t\t\t1\tkept\tx\n" for i in picks)
        www('cat >"$1/photos-1999.tsv"', bridge_dir, stdin=f"{header}\n{rows}")

    www('cat >"$1/summary-1999.json"', bridge_dir, stdin='{"trips": []}')
    www('cat >"$1/tripphotos-1999.tsv"', bridge_dir, stdin=f"{header}\n")
    try:
        for wanted, expect, albums in [
            (ids[:3], "3 added, 0 removed, 3", "albums 1, 3 added, 0 removed, 0 sk"),
            (ids[:3], "0 added, 0 removed, 3", "albums 1, 0 added, 0 removed, 0 sk"),
            (ids[1:4], "1 added, 1 removed, 3", "albums 1, 1 added, 1 removed, 0 sk"),
        ]:  # fmt: skip
            seed(wanted)
            proc = subprocess.run(
                apply, env=env, capture_output=True, text=True, check=False
            )
            assert proc.returncode == 0, proc.stderr
            assert expect in proc.stdout
            assert albums in proc.stdout
            assert _members() == sorted(wanted)
        assert _snapshot() == before
        rows = [r for r in _journal(bridge_dir) if r[1] == TAG]
        assert [r[2:] for r in rows[-3:]] == [
            [",".join(ids[:3]), ""], ["", ""], [ids[3], ids[0]]
        ]  # fmt: skip
        gone = "999999999"
        with (manifest / "export" / "manifest.tsv").open("a") as out:
            out.write(f"{gone}\tx\n")
        seed([*ids[1:4], gone])
        proc = subprocess.run(
            apply, env=env, capture_output=True, text=True, check=False
        )
        assert proc.returncode == 0, proc.stderr
        assert "0 added, 0 removed, 1 not changed, 4 suggestions" in proc.stdout
        assert "albums 1, 0 added, 0 removed, 1 skipped" in proc.stdout
        assert _members() == sorted(ids[1:4])
        seed(["999999998"])
        proc = subprocess.run(
            apply, env=env, capture_output=True, text=True, check=False
        )
        assert proc.returncode == 2
        assert "not in the manifest" in proc.stderr
    finally:
        www(
            'rm -f "$1"/photos-1999.tsv "$1"/summary-1999.json '
            '"$1"/tripphotos-1999.tsv',
            bridge_dir,
        )
        _sql(
            "DELETE FROM oc_photos_albums_files WHERE album_id IN (SELECT album_id "
            "FROM oc_photos_albums WHERE name = 'Rückschau 1999');"
            "DELETE FROM oc_photos_albums WHERE name = 'Rückschau 1999';"
        )
        tags = psql(f"SELECT id FROM oc_systemtag WHERE name = '{TAG}';").split()
        for tag_id in tags:
            _occ("tag:delete", tag_id)


@pytest.mark.parametrize(
    ("tag", "stdin", "error"),
    [
        ("rueckschau-1999\n", "1\n", "tag must match"),
        ("photobook-1999", "1\n", "tag must match"),
        (TAG, "", "no file ids"),
        (TAG, "1\n\n", "digits only"),
        (TAG, "1x\n", "digits only"),
        (TAG, "1\n" * 501, "more than 500"),
    ],
)
def test_apply_command_rejects_bad_input(tag, stdin, error):
    """The occ command exits 2 on a bad tag or bad ids and changes nothing."""
    before = _snapshot()
    cmd = [PODMAN, "exec", "-i", "-u", "www-data", APP, "php",
           "/var/www/html/occ", "rueckschau:apply", USER, tag]  # fmt: skip
    proc = subprocess.run(cmd, input=stdin, capture_output=True, text=True, check=False)
    assert proc.returncode == 2
    assert error in proc.stdout + proc.stderr
    assert _snapshot() == before
