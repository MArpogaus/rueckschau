"""The Nextcloud app and host/rueckschau-bridge.sh against a Nextcloud stack.

Runs only with ``RUECKSCHAU_DEVSTACK=1``, the app enabled, and
``RUECKSCHAU_TEST_PASSWORD`` for the admin ``RUECKSCHAU_TEST_USER`` (admin) at
``RUECKSCHAU_URL`` (http://localhost). The containers come from the same
variables as in test_host.py. The tests restore the status file of the app
and leave no request and no report behind.
"""

import base64
import concurrent.futures
import json
import os
import subprocess
import time
import urllib.error
import urllib.parse
import urllib.request

import pytest
from conftest import REPO, www

pytestmark = pytest.mark.skipif(
    os.environ.get("RUECKSCHAU_DEVSTACK") != "1", reason="needs RUECKSCHAU_DEVSTACK=1"
)
PODMAN = os.environ.get("RUECKSCHAU_PODMAN", "podman")
APP = os.environ.get("RUECKSCHAU_APP_CONTAINER", "nextcloud-app")
URL = os.environ.get("RUECKSCHAU_URL", "http://localhost").rstrip("/")
USER = os.environ.get("RUECKSCHAU_TEST_USER", "admin")
BRIDGE = REPO / "host" / "rueckschau-bridge.sh"
REPORT = "zz-test"


def _occ(*args: str) -> str:
    cmd = [PODMAN, "exec", "-u", "www-data", APP, "php", "/var/www/html/occ", *args]
    return subprocess.run(cmd, capture_output=True, text=True, check=True).stdout


def _bridge(*args: str) -> subprocess.CompletedProcess:
    env = {**os.environ, "RUECKSCHAU_PODMAN": PODMAN, "RUECKSCHAU_APP_CONTAINER": APP}
    return subprocess.run(
        [str(BRIDGE), *args], env=env, capture_output=True, text=True, check=False
    )


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def _http(path: str, data: dict | None = None, csrf: bool = True) -> tuple[int, str]:
    password = os.environ.get("RUECKSCHAU_TEST_PASSWORD")
    if not password:
        pytest.fail("set RUECKSCHAU_TEST_PASSWORD for the admin of the stack")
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
    return _http("/apps/rueckschau/run", {"target": target}, csrf)[0]


@pytest.fixture(scope="module")
def enabled(bridge_dir):
    """Fail early unless the app is enabled on the stack."""
    apps = json.loads(_occ("app:list", "--output=json"))
    if "rueckschau" not in apps["enabled"]:
        pytest.fail("enable the app first: occ app:enable rueckschau")
    return bridge_dir


@pytest.fixture
def idle(enabled):
    """Leave a finished run, no request and no temporary file around the test."""
    _bridge("request")
    assert _bridge("status", "1999", "done").returncode == 0
    yield enabled
    _bridge("request")
    www('rm -f "$1/report-$2.txt" "$1"/trips-199[89].txt', enabled, REPORT)
    names = www('ls -A "$1"', enabled).stdout.split()
    temporary = [
        n for n in names if n.startswith(("request.", "status.json.")) or ".txt." in n
    ]
    assert temporary == []


def test_request_reaches_the_bridge_once(idle):
    """A run is requested once; the bridge reads it and removes it."""
    assert _run("1999") == 303
    assert _run("evaluate") == 409
    read = _bridge("request")
    assert read.returncode == 0
    assert read.stdout == "1999\n"
    assert _bridge("request").returncode == 2
    assert _run("evaluate") == 303
    assert _bridge("request").stdout == "evaluate\n"


def test_concurrent_requests_publish_one(idle):
    """Of 2 requests at the same time, exactly one is published whole."""
    with concurrent.futures.ThreadPoolExecutor(2) as pool:
        codes = sorted(pool.map(_run, ["1999", "evaluate"]))
    assert codes == [303, 409]
    assert _bridge("request").stdout in {"1999\n", "evaluate\n"}


def test_withdraw_removes_the_request(idle):
    """A withdrawn request is gone; withdraw needs the CSRF check too."""
    assert _run("1999") == 303
    assert _http("/apps/rueckschau/withdraw", {}, csrf=False)[0] == 412
    assert _http("/apps/rueckschau/withdraw", {})[0] == 303
    assert _bridge("request").returncode == 2
    assert _run("evaluate") == 303


@pytest.mark.parametrize("target", ["", "19999", "2024; reboot", "../x"])
def test_bad_target_is_refused(idle, target):
    """Anything but a year or evaluate is refused and requests nothing."""
    assert _run(target) == 400
    assert _bridge("request").returncode == 2


def test_unwritable_directory_is_no_busy_run(idle):
    """A bridge directory that the app cannot write gives 500, not 409."""
    www('chmod 0550 "$1"', idle)
    try:
        assert _run("1999") == 500
    finally:
        www('chmod 0750 "$1"', idle)
    assert _bridge("request").returncode == 2


def test_post_needs_the_csrf_check(idle):
    """A request without the token or the OCS header is refused."""
    assert _run("1999", csrf=False) == 412
    assert _bridge("request").returncode == 2


@pytest.mark.parametrize("state", ["running", "ranked"])
def test_working_run_refuses_until_stale(idle, state):
    """A working run blocks requests; one older than the run limit does not."""
    assert _bridge("status", "1999", state).returncode == 0
    assert _run("1999") == 409
    old = int(time.time()) - 38 * 3600
    status = {"target": "1999", "state": state, "time": old, "detail": ""}
    www('cat >"$1/status.json"', idle, stdin=json.dumps(status))
    assert "counts as stale" in _http("/settings/admin/rueckschau")[1]
    assert _run("1999") == 303


def test_page_shows_status_and_report(idle, tmp_path):
    """The settings page shows the last status and the backtest reports."""
    assert _bridge("status", "1999", "done", "3 added, 1 removed").returncode == 0
    (tmp_path / "report.txt").write_text("recall@2fav <test & report>\n")
    assert _bridge("report", REPORT, str(tmp_path / "report.txt")).returncode == 0
    code, page = _http("/settings/admin/rueckschau")
    assert code == 200
    assert "3 added, 1 removed" in page
    assert "rueckschau-1999</code> holds the suggestions" in page
    assert f"variant {REPORT}" in page
    assert "recall@2fav &lt;test &amp; report&gt;" in page
    assert 'name="requesttoken"' in page


def test_page_shows_the_trips(idle, tmp_path):
    """The trips tables show escaped under their year, the newest year first."""
    for year in ("1998", "1999"):
        (tmp_path / "trips.txt").write_text(f"Trips of {year}: 1.\n<Porto & Braga>\n")
        assert _bridge("trips", year, str(tmp_path / "trips.txt")).returncode == 0
    page = _http("/settings/admin/rueckschau")[1]
    assert "&lt;Porto &amp; Braga&gt;" in page
    newer = page.index("Trips in 1999, from the run of")
    assert newer < page.index("Trips in 1998, from the run of")


def test_bridge_refuses_an_empty_trips_table(idle, tmp_path):
    """An empty trips file writes nothing."""
    (tmp_path / "empty.txt").write_text("")
    assert _bridge("trips", "1999", str(tmp_path / "empty.txt")).returncode == 2
    assert www('test -e "$1/trips-1999.txt"', idle).returncode == 1


@pytest.mark.parametrize(
    "args",
    [
        ("status", "1999", "done", 'a"b'),
        ("status", "1999", "paused"),
        ("status", "../x", "done"),
        ("report", "../x", "/dev/null"),
        ("trips", "evaluate", "/dev/null"),
        ("trips", "1999", "/nonexistent"),
    ],
)
def test_bridge_refuses_bad_values(idle, args):
    """The bridge writes nothing for a bad target, state, detail, variant or year."""
    assert _bridge(*args).returncode == 2
