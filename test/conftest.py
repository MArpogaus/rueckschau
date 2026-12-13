"""Shared helpers: the stack's app status and the manifest format of the golden file."""

import hashlib
import os
import re
import subprocess
from pathlib import Path

import pytest

REPO = Path(__file__).resolve().parents[1]
MANIFEST_COLUMNS = tuple((REPO / "test" / "golden" / "columns.txt").read_text().split())
FORMATS = {
    "fileid": r"[0-9]+",
    "etag": r"[0-9a-f]{32}",
    "year": r"[0-9]{4}",
    "datetaken": r"[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}",
    "epoch": r"[0-9]+",
    "w": r"[0-9]+",
    "h": r"[0-9]+",
    "lat": r"(-?[0-9]+\.[0-9]+)?",
    "lon": r"(-?[0-9]+\.[0-9]+)?",
    "favorite": r"[tf]",
    "preview": r"(([0-9a-f]/){7}[0-9]+/[0-9]+-[0-9]+\.(jpg|png|webp))?",
    "faces": r"[0-9]+",
    "face_max_area": r"[0-9.]+",
    "place": r"[^\t]*",
}


def _preview_ok(fileid: str, preview: str) -> bool:
    digest = hashlib.md5(fileid.encode()).hexdigest()[:7]
    return f"/{fileid}/" in preview and preview[:13:2] == digest


def _row_problems(number: int, fields: list[str]) -> list[str]:
    if len(fields) != len(MANIFEST_COLUMNS):
        return [f"row {number}: {len(fields)} fields"]
    problems = [
        f"row {number}: bad {name} {value!r}"
        for name, value in zip(MANIFEST_COLUMNS, fields, strict=True)
        if not re.fullmatch(FORMATS[name], value)
    ]
    if fields[10] and not _preview_ok(fields[0], fields[10]):
        problems.append(f"row {number}: preview does not match the fileid")
    return problems


def manifest_problems(text: str) -> list[str]:
    """Return one message per row or field of a manifest that breaks the format."""
    problems = []
    seen = set()
    for number, line in enumerate(text.splitlines(), 1):
        fields = line.split("\t")
        problems += _row_problems(number, fields)
        if fields[0] in seen:
            problems.append(f"row {number}: repeated fileid {fields[0]}")
        seen.add(fields[0])
    return problems


def www(script: str, *args: str, stdin: str = "") -> subprocess.CompletedProcess:
    """Run a shell script as www-data in the Nextcloud container of the stack."""
    podman = os.environ.get("PHOTOBOOK_PODMAN", "podman")
    app = os.environ.get("PHOTOBOOK_APP_CONTAINER", "nextcloud-app")
    cmd = [podman, "exec", "-i", "-u", "www-data", app, "sh", "-c", script, "sh", *args]
    return subprocess.run(cmd, input=stdin, capture_output=True, text=True, check=False)


@pytest.fixture(scope="module")
def bridge_dir():
    """Yield the app's bridge directory on the stack; restore its status file after."""
    occ = "php /var/www/html/occ config:system:get"
    found = www(f'echo "$({occ} datadirectory)/appdata_$({occ} instanceid)/photobook"')
    assert found.returncode == 0, found.stderr
    path = found.stdout.strip()
    saved = www('cat "$1/status.json"', path)
    yield path
    if saved.returncode == 0:
        www('cat >"$1/status.json"', path, stdin=saved.stdout)
    else:
        www('rm -f "$1/status.json"', path)
