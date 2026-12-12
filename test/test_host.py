"""Host side against a Nextcloud stack: export.sql and photobook-apply.sh.

Runs only with ``PHOTOBOOK_DEVSTACK=1`` and a running stack. The containers
and the user come from ``PHOTOBOOK_PODMAN`` (podman), ``PHOTOBOOK_APP_CONTAINER``
(nextcloud-app), ``PHOTOBOOK_DB_CONTAINER`` (nextcloud-db) and
``PHOTOBOOK_TEST_USER`` (admin). The tests add and remove the tag
``photobook-1999``, restore the status file of the app, and change nothing else.
"""

import os
import subprocess

import pytest
from conftest import REPO

from photobook.data import read_manifest

pytestmark = pytest.mark.skipif(
    os.environ.get("PHOTOBOOK_DEVSTACK") != "1", reason="needs PHOTOBOOK_DEVSTACK=1"
)
PODMAN = os.environ.get("PHOTOBOOK_PODMAN", "podman")
APP = os.environ.get("PHOTOBOOK_APP_CONTAINER", "nextcloud-app")
DB = os.environ.get("PHOTOBOOK_DB_CONTAINER", "nextcloud-db")
USER = os.environ.get("PHOTOBOOK_TEST_USER", "admin")
TAG = "photobook-1999"


def _psql(sql: str, *args: str) -> str:
    cmd = [PODMAN, "exec", "-i", "-u", "postgres", "-e",
           "PGOPTIONS=-c default_transaction_read_only=on", DB, "psql",
           "-U", "nextcloud", "-d", "nextcloud", "-At", "-F", "\t",
           "-v", "ON_ERROR_STOP=1", *args]  # fmt: skip
    return subprocess.run(
        cmd, input=sql, capture_output=True, text=True, check=True
    ).stdout


def _occ(*args: str) -> str:
    cmd = [PODMAN, "exec", "-u", "www-data", APP, "php", "/var/www/html/occ", *args]
    return subprocess.run(cmd, capture_output=True, text=True, check=True).stdout


def _snapshot() -> tuple[str, str]:
    """Favorites and all tag assignments except the test tag."""
    favorites = _psql(
        "SELECT c.uid, o.objid FROM oc_vcategory_to_object o JOIN oc_vcategory c "
        "ON c.id = o.categoryid ORDER BY 1, 2;"
    )
    tags = _psql(
        "SELECT t.name, t.visibility, t.editable, m.objectid "
        "FROM oc_systemtag_object_mapping m JOIN oc_systemtag t "
        f"ON t.id = m.systemtagid WHERE t.name <> '{TAG}' ORDER BY 1, 2, 3, 4;"
    )
    return favorites, tags


def _members() -> list[str]:
    return _psql(
        "SELECT m.objectid FROM oc_systemtag_object_mapping m JOIN oc_systemtag t "
        f"ON t.id = m.systemtagid WHERE t.name = '{TAG}' AND t.visibility = 1 "
        "AND t.editable = 0 ORDER BY 1;"
    ).split()


@pytest.fixture(scope="module")
def manifest(tmp_path_factory):
    """Run export.sql for the test user and write the manifest."""
    state = tmp_path_factory.mktemp("host-state")
    (state / "export").mkdir()
    out = _psql((REPO / "sql" / "export.sql").read_text(), "-v", f"uid={USER}")
    (state / "export" / "manifest.tsv").write_text(out)
    return state


def test_export_parses_and_previews_exist(manifest):
    """export.sql output passes the engine's validation; its previews exist."""
    df = read_manifest(manifest / "export" / "manifest.tsv")
    assert len(df) > 0
    instanceid = _occ("config:system:get", "instanceid").strip()
    root = f"/var/www/html/data/appdata_{instanceid}/preview"
    for rel in df.loc[df["preview"] != "", "preview"]:
        subprocess.run([PODMAN, "exec", APP, "test", "-f", f"{root}/{rel}"], check=True)


def test_inventory_runs():
    """inventory.sql runs for the test user."""
    out = _psql((REPO / "sql" / "inventory.sql").read_text(), "-v", f"uid={USER}")
    assert "Photos of the user per year" in out


def test_apply_changes_only_its_tag(manifest, bridge_dir):
    """Apply sets exactly the suggestions; a rerun and favorites stay unchanged."""
    ids = [line.split("\t")[0] for line in
           (manifest / "export" / "manifest.tsv").read_text().splitlines()]  # fmt: skip
    assert len(ids) >= 4, "the stack needs at least 4 indexed photos"
    (manifest / "select").mkdir(exist_ok=True)
    env = {**os.environ, "PHOTOBOOK_STATE": str(manifest), "PHOTOBOOK_PODMAN": PODMAN,
           "PHOTOBOOK_APP_CONTAINER": APP, "PHOTOBOOK_DB_CONTAINER": DB}  # fmt: skip
    apply = [str(REPO / "host" / "photobook-apply.sh"), "1999"]
    before = _snapshot()
    try:
        for wanted, expect in [(ids[:3], "3 added, 0 removed, 3"),
                               (ids[:3], "0 added, 0 removed, 3"),
                               (ids[1:4], "1 added, 1 removed, 3")]:  # fmt: skip
            (manifest / "select" / "1999.txt").write_text("\n".join(wanted) + "\n")
            proc = subprocess.run(apply, env=env, capture_output=True, text=True)
            assert proc.returncode == 0, proc.stderr
            assert expect in proc.stdout
            assert _members() == sorted(wanted)
        assert _snapshot() == before
        (manifest / "select" / "1999.txt").write_text("999999999\n")
        proc = subprocess.run(apply, env=env, capture_output=True, text=True)
        assert proc.returncode == 2 and "not in the manifest" in proc.stderr
    finally:
        tags = _psql(f"SELECT id FROM oc_systemtag WHERE name = '{TAG}';").split()
        for tag_id in tags:
            _occ("tag:delete", tag_id)
