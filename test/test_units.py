"""The shell lines of the root units, run with stand-ins for systemd."""

import configparser
import os
import shlex
import stat
import subprocess

import pytest
from conftest import REPO

ENV = {"PHOTOBOOK_SERVICE_USER": "nextcloud", "PHOTOBOOK_SERVICE_HOME": "/home/nc"}


def _command(unit: str, key: str, instance: str = "") -> list[str]:
    parser = configparser.ConfigParser(interpolation=None, strict=False)
    parser.read(REPO / "host" / unit)
    line = parser["Service"][key].removeprefix("-")
    for name, value in ENV.items():
        line = line.replace("${" + name + "}", value)
    return shlex.split(line.replace("%i", instance).replace("$$", "$"))


def _stub(path, body):
    path.write_text("#!/bin/bash\n" + body)
    path.chmod(path.stat().st_mode | stat.S_IXUSR)


@pytest.fixture
def systemd(tmp_path):
    """Return a function that runs a command with logging stand-ins in PATH."""
    log = tmp_path / "calls.log"

    def _run(command, request="", bridge_rc=0, active="", result="success", user_rc=3):
        (tmp_path / "request").write_text(request)
        listed = (f'[[ $1 == list-units ]] && printf "%s" {active!r}\n'
                  f"[[ $* == *is-active* ]] && exit {user_rc}")  # fmt: skip
        _stub(tmp_path / "systemd-run",
              f'echo "systemd-run $*" >>{log}\ncat {tmp_path / "request"}\n'
              f"exit {bridge_rc}\n")  # fmt: skip
        _stub(
            tmp_path / "systemctl", f'echo "systemctl $*" >>{log}\n{listed}\nexit 0\n'
        )
        _stub(tmp_path / "sleep", f'echo "sleep $*" >>{log}\n')
        env = {**os.environ, **ENV, "SERVICE_RESULT": result,
               "PATH": f"{tmp_path}:{os.environ['PATH']}"}  # fmt: skip
        proc = subprocess.run(command, env=env, capture_output=True, text=True)
        calls = log.read_text().splitlines() if log.exists() else []
        log.unlink(missing_ok=True)
        return proc, calls

    return _run


REQUEST = _command("nextcloud-photobook-request.service", "ExecStart")


def _starts(calls):
    return [c for c in calls if c.startswith("systemctl start")]


def test_valid_request_starts_the_run(systemd):
    """A year starts exactly that instance, without blocking."""
    proc, calls = systemd(REQUEST, "2024\n")
    assert proc.returncode == 0
    start = "systemctl start --no-block nextcloud-photobook@2024.service"
    assert _starts(calls) == [start]


@pytest.mark.parametrize(
    "request_text", ["2024; reboot", "../x", "20245", "", "2024\nevaluate"]
)
def test_bad_request_starts_nothing(systemd, request_text):
    """Anything but a year or evaluate starts no unit."""
    proc, calls = systemd(REQUEST, request_text)
    assert proc.returncode == 2 and _starts(calls) == []


def test_failed_read_waits_and_starts_nothing(systemd):
    """A failed read starts no unit and waits before the path unit retries."""
    proc, calls = systemd(REQUEST, "2024", bridge_rc=2)
    assert proc.returncode == 0 and _starts(calls) == []
    assert "sleep 30" in calls


def test_active_run_drops_the_request(systemd):
    """While a run is active or stopping, a request starts nothing."""
    proc, calls = systemd(REQUEST, "evaluate",
                          active="nextcloud-photobook@2024.service loaded")  # fmt: skip
    assert _starts(calls) == [] and "dropped evaluate" in proc.stdout
    listing = [c for c in calls if " list-units " in c]
    assert "--state=active,activating,deactivating" in listing[0]


CONDITION = _command("nextcloud-photobook@.service", "ExecCondition", "2024")


@pytest.mark.parametrize(("user_rc", "expect"), [(3, 0), (0, 1)])
def test_condition_skips_while_the_user_units_run(systemd, user_rc, expect):
    """The unit skips while photobook-run or photobook-apply is active."""
    proc, calls = systemd(CONDITION, user_rc=user_rc)
    assert proc.returncode == expect
    assert calls == ["systemctl --machine=nextcloud@ --user is-active --quiet "
                     "photobook-run.service photobook-apply.service"]  # fmt: skip


STOP = _command("nextcloud-photobook@.service", "ExecStopPost", "2024")


@pytest.mark.parametrize("result", ["success", "exec-condition"])
def test_success_or_skip_leaves_the_status(systemd, result):
    """A successful or skipped run stops nothing and writes no status."""
    proc, calls = systemd(STOP, result=result)
    assert proc.returncode == 0 and calls == []


def test_failure_stops_the_inner_units_and_reports(systemd):
    """A failed run stops the user units and reports failed to the app."""
    proc, calls = systemd(STOP, result="timeout")
    assert proc.returncode == 0
    assert calls[0] == ("systemctl --machine=nextcloud@ --user stop "
                        "photobook-run.service photobook-apply.service")  # fmt: skip
    assert calls[1].startswith("systemd-run --machine=nextcloud@ --user ")
    assert calls[1].endswith(
        "/home/nc/bin/photobook-bridge.sh status 2024 failed the unit failed"
    )
