"""Shared helpers: the php runner and the Nextcloud stack."""

import json
import os
import shutil
import subprocess
from pathlib import Path

import pytest

REPO = Path(__file__).resolve().parents[1]
PODMAN = os.environ.get("RUECKSCHAU_PODMAN", "podman")
LIB = REPO / "app" / "rueckschau" / "lib"
needs_php = pytest.mark.skipif(shutil.which("php") is None, reason="needs php")


def php_call(code: str, payload: object = None, *files: Path) -> object:
    """Run PHP code after it requires the files; return what it echoes as JSON.

    The code reads the payload as ``$input`` and echoes one JSON value.
    """
    prelude = (
        "foreach (array_slice($argv, 1) as $file) { require $file; } "
        "$input = json_decode(stream_get_contents(STDIN), true); "
    )
    done = subprocess.run(
        ["php", "-r", prelude + code, *map(str, files)],
        input=json.dumps(payload),
        capture_output=True,
        text=True,
        check=True,
    )
    return json.loads(done.stdout)


def psql(sql: str, *args: str) -> str:
    """Run SQL in a read-only session of the stack's database; return the rows."""
    db = os.environ.get("RUECKSCHAU_DB_CONTAINER", "nextcloud-db")
    cmd = [PODMAN, "exec", "-i", "-u", "postgres", "-e",
           "PGOPTIONS=-c default_transaction_read_only=on", db, "psql",
           "-U", "nextcloud", "-d", "nextcloud", "-At", "-F", "\t",
           "-v", "ON_ERROR_STOP=1", *args]  # fmt: skip
    return subprocess.run(
        cmd, input=sql, capture_output=True, text=True, check=True
    ).stdout


def www(script: str, *args: str, stdin: str = "") -> subprocess.CompletedProcess:
    """Run a shell script as www-data in the Nextcloud container of the stack."""
    app = os.environ.get("RUECKSCHAU_APP_CONTAINER", "nextcloud-app")
    cmd = [PODMAN, "exec", "-i", "-u", "www-data", app, "sh", "-c", script, "sh", *args]
    return subprocess.run(cmd, input=stdin, capture_output=True, text=True, check=False)
