"""Shared helpers: the manifest columns of the golden file and the stack's app."""

import os
import subprocess
from pathlib import Path

import pytest

REPO = Path(__file__).resolve().parents[1]
MANIFEST_COLUMNS = tuple((REPO / "test" / "golden" / "columns.txt").read_text().split())
PHOTO_COLUMNS = tuple(
    (REPO / "test" / "golden" / "photo_columns.txt").read_text().split()
)


def psql(sql: str, *args: str) -> str:
    """Run SQL in a read-only session of the stack's database; return the rows."""
    podman = os.environ.get("RUECKSCHAU_PODMAN", "podman")
    db = os.environ.get("RUECKSCHAU_DB_CONTAINER", "nextcloud-db")
    cmd = [podman, "exec", "-i", "-u", "postgres", "-e",
           "PGOPTIONS=-c default_transaction_read_only=on", db, "psql",
           "-U", "nextcloud", "-d", "nextcloud", "-At", "-F", "\t",
           "-v", "ON_ERROR_STOP=1", *args]  # fmt: skip
    return subprocess.run(
        cmd, input=sql, capture_output=True, text=True, check=True
    ).stdout


def www(script: str, *args: str, stdin: str = "") -> subprocess.CompletedProcess:
    """Run a shell script as www-data in the Nextcloud container of the stack."""
    podman = os.environ.get("RUECKSCHAU_PODMAN", "podman")
    app = os.environ.get("RUECKSCHAU_APP_CONTAINER", "nextcloud-app")
    cmd = [podman, "exec", "-i", "-u", "www-data", app, "sh", "-c", script, "sh", *args]
    return subprocess.run(cmd, input=stdin, capture_output=True, text=True, check=False)


@pytest.fixture(scope="module")
def bridge_dir():
    """Yield the app's bridge directory on the stack; restore its status files after."""
    occ = "php /var/www/html/occ config:system:get"
    found = www(f'echo "$({occ} datadirectory)/appdata_$({occ} instanceid)/rueckschau"')
    assert found.returncode == 0, found.stderr
    path = found.stdout.strip()
    names = ("status.json", "status-feed.json")
    saved = {name: www('cat "$1/$2"', path, name) for name in names}
    yield path
    for name, kept in saved.items():
        if kept.returncode == 0:
            www('cat >"$1/$2"', path, name, stdin=kept.stdout)
        else:
            www('rm -f "$1/$2"', path, name)
