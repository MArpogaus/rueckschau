"""Shared helpers: the manifest columns of the golden file and the stack's app."""

import os
import subprocess
from pathlib import Path

import pytest

REPO = Path(__file__).resolve().parents[1]
MANIFEST_COLUMNS = tuple((REPO / "test" / "golden" / "columns.txt").read_text().split())


def www(script: str, *args: str, stdin: str = "") -> subprocess.CompletedProcess:
    """Run a shell script as www-data in the Nextcloud container of the stack."""
    podman = os.environ.get("RUECKSCHAU_PODMAN", "podman")
    app = os.environ.get("RUECKSCHAU_APP_CONTAINER", "nextcloud-app")
    cmd = [podman, "exec", "-i", "-u", "www-data", app, "sh", "-c", script, "sh", *args]
    return subprocess.run(cmd, input=stdin, capture_output=True, text=True, check=False)


@pytest.fixture(scope="module")
def bridge_dir():
    """Yield the app's bridge directory on the stack; restore its status file after."""
    occ = "php /var/www/html/occ config:system:get"
    found = www(f'echo "$({occ} datadirectory)/appdata_$({occ} instanceid)/rueckschau"')
    assert found.returncode == 0, found.stderr
    path = found.stdout.strip()
    saved = www('cat "$1/status.json"', path)
    yield path
    if saved.returncode == 0:
        www('cat >"$1/status.json"', path, stdin=saved.stdout)
    else:
        www('rm -f "$1/status.json"', path)
