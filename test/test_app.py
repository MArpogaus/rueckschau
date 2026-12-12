"""The Nextcloud app and host/photobook-bridge.sh against a Nextcloud stack.

Runs only with ``PHOTOBOOK_DEVSTACK=1``, the app enabled, and
``PHOTOBOOK_TEST_PASSWORD`` for the admin ``PHOTOBOOK_TEST_USER`` (admin) at
``PHOTOBOOK_URL`` (http://localhost). The containers come from the same
variables as in test_host.py. The tests restore the status file of the app
and leave no request and no report behind.
"""

import base64
import json
import os
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

import pytest
from conftest import REPO

pytestmark = pytest.mark.skipif(
    os.environ.get("PHOTOBOOK_DEVSTACK") != "1", reason="needs PHOTOBOOK_DEVSTACK=1"
)
PODMAN = os.environ.get("PHOTOBOOK_PODMAN", "podman")
APP = os.environ.get("PHOTOBOOK_APP_CONTAINER", "nextcloud-app")
URL = os.environ.get("PHOTOBOOK_URL", "http://localhost").rstrip("/")
USER = os.environ.get("PHOTOBOOK_TEST_USER", "admin")
BRIDGE = REPO / "host" / "photobook-bridge.sh"
REPORT = "zz-test"


def _www(script: str, *args: str, stdin: str = "") -> subprocess.CompletedProcess:
    cmd = [PODMAN, "exec", "-i", "-u", "www-data", APP, "sh", "-c", script, "sh", *args]
    return subprocess.run(cmd, input=stdin, capture_output=True, text=True)


def _occ(*args: str) -> str:
    cmd = [PODMAN, "exec", "-u", "www-data", APP, "php", "/var/www/html/occ", *args]
    return subprocess.run(cmd, capture_output=True, text=True, check=True).stdout


def _bridge(*args: str) -> subprocess.CompletedProcess:
    env = {**os.environ, "PHOTOBOOK_PODMAN": PODMAN, "PHOTOBOOK_APP_CONTAINER": APP}
    return subprocess.run([str(BRIDGE), *args], env=env, capture_output=True, text=True)


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def _http(path: str, data: dict | None = None, csrf: bool = True) -> tuple[int, str]:
    password = os.environ.get("PHOTOBOOK_TEST_PASSWORD")
    if not password:
        pytest.fail("set PHOTOBOOK_TEST_PASSWORD for the admin of the stack")
    auth = base64.b64encode(f"{USER}:{password}".encode()).decode()
    headers = {"Authorization": f"Basic {auth}"}
    if csrf:
        headers["OCS-APIRequest"] = "true"
    body = None if data is None else urllib.parse.urlencode(data).encode()
    request = urllib.request.Request(URL + path, data=body, headers=headers)
    opener = urllib.request.build_opener(_NoRedirect)
    try:
        with opener.open(request, timeout=30) as response:
            return response.status, response.read().decode()
    except urllib.error.HTTPError as error:
        return error.code, error.read().decode()


def _run(target: str, csrf: bool = True) -> int:
    return _http("/apps/photobook/run", {"target": target}, csrf)[0]


@pytest.fixture(scope="module")
def bridge_dir():
    """Yield the bridge directory and restore its status file afterwards."""
    apps = json.loads(_occ("app:list", "--output=json"))
    if "photobook" not in apps["enabled"]:
        pytest.fail("enable the app first: occ app:enable photobook")
    data = _occ("config:system:get", "datadirectory").strip()
    instanceid = _occ("config:system:get", "instanceid").strip()
    path = f"{data}/appdata_{instanceid}/photobook"
    saved = _www('cat "$1/status.json"', path)
    yield path
    if saved.returncode == 0:
        _www('cat >"$1/status.json"', path, stdin=saved.stdout)
    else:
        _www('rm -f "$1/status.json"', path)


@pytest.fixture
def idle(bridge_dir):
    """Leave a finished run and no request before and after the test."""
    _bridge("request")
    assert _bridge("status", "1999", "done").returncode == 0
    yield bridge_dir
    _bridge("request")
    _www('rm -f "$1/report-$2.txt"', bridge_dir, REPORT)


def test_request_reaches_the_bridge_once(idle):
    """A run is requested once; the bridge reads it and removes it."""
    assert _run("1999") == 303
    assert _run("evaluate") == 409
    read = _bridge("request")
    assert read.returncode == 0 and read.stdout == "1999\n"
    assert _bridge("request").returncode == 2
    assert _run("evaluate") == 303
    assert _bridge("request").stdout == "evaluate\n"


@pytest.mark.parametrize("target", ["", "19999", "2024; reboot", "../x"])
def test_bad_target_is_refused(idle, target):
    """Anything but a year or evaluate is refused and requests nothing."""
    assert _run(target) == 400
    assert _bridge("request").returncode == 2


def test_post_needs_the_csrf_check(idle):
    """A request without the token or the OCS header is refused."""
    assert _run("1999", csrf=False) == 412
    assert _bridge("request").returncode == 2


def test_running_refuses_until_stale(idle):
    """A running run blocks requests; one older than the run limit does not."""
    assert _bridge("status", "1999", "running").returncode == 0
    assert _run("1999") == 409
    old = int(time.time()) - 38 * 3600
    status = {"target": "1999", "state": "running", "time": old, "detail": ""}
    _www('cat >"$1/status.json"', idle, stdin=json.dumps(status))
    assert _run("1999") == 303


def test_page_shows_status_and_report(idle, tmp_path):
    """The settings page shows the last status and the backtest reports."""
    assert _bridge("status", "1999", "done", "+3 -1, 0 not untagged").returncode == 0
    (tmp_path / "report.txt").write_text("recall@2fav <test & report>\n")
    assert _bridge("report", REPORT, str(tmp_path / "report.txt")).returncode == 0
    code, page = _http("/settings/admin/photobook")
    assert code == 200
    assert "+3 -1, 0 not untagged" in page
    assert "recall@2fav &lt;test &amp; report&gt;" in page
    assert 'name="requesttoken"' in page


@pytest.mark.parametrize(
    "args",
    [
        ("status", "1999", "done", 'a"b'),
        ("status", "1999", "paused"),
        ("status", "../x", "done"),
        ("report", "../x", "/dev/null"),
    ],  # fmt: skip
)
def test_bridge_refuses_bad_values(idle, args):
    """The bridge writes nothing for a bad target, state, detail or variant."""
    assert _bridge(*args).returncode == 2
