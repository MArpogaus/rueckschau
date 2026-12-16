"""The shell lines of the root units, run with stand-ins for systemd."""

import configparser
import os
import shlex
import stat
import subprocess

import pytest
from conftest import REPO

ENV = {"RUECKSCHAU_SERVICE_USER": "nextcloud", "RUECKSCHAU_SERVICE_HOME": "/home/nc"}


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
    """Return a function that runs a command with logging stand-ins in PATH.

    ``active`` and ``user_active`` are what ``list-units`` prints for the
    root and the service user's manager; ``list_rc`` is its exit code.
    """
    log = tmp_path / "calls.log"

    def _run(command, request="", bridge_rc=0, active="", user_active="",
             result="success", list_rc=0):  # fmt: skip
        (tmp_path / "request").write_text(request)
        user = f'[[ $* == *--user*list-units* ]] && printf "%s" {user_active!r}'
        root = f'[[ $1 == list-units ]] && printf "%s" {active!r}'
        listed = f"{user} && exit {list_rc}\n{root} && exit {list_rc}"
        _stub(tmp_path / "systemd-run",
              f'echo "systemd-run $*" >>{log}\ncat {tmp_path / "request"}\n'
              f"exit {bridge_rc}\n")  # fmt: skip
        _stub(
            tmp_path / "systemctl", f'echo "systemctl $*" >>{log}\n{listed}\nexit 0\n'
        )
        _stub(tmp_path / "sleep", f'echo "sleep $*" >>{log}\n')
        env = {**os.environ, **ENV, "SERVICE_RESULT": result,
               "PATH": f"{tmp_path}:{os.environ['PATH']}"}  # fmt: skip
        proc = subprocess.run(
            command, env=env, capture_output=True, text=True, check=False
        )
        calls = log.read_text().splitlines() if log.exists() else []
        log.unlink(missing_ok=True)
        return proc, calls

    return _run


REQUEST = _command("rueckschau-request.service", "ExecStart")
LISTING = "list-units --plain --no-legend --state=active,activating,deactivating"


def _starts(calls):
    return [c for c in calls if c.startswith("systemctl start")]


def _reads(calls):
    return [c for c in calls if c.startswith("systemd-run")]


@pytest.mark.parametrize("target", ["2024", "evaluate"])
def test_valid_request_starts_the_run(systemd, target):
    """A year or evaluate starts exactly that instance, without blocking."""
    proc, calls = systemd(REQUEST, f"{target}\n")
    assert proc.returncode == 0
    start = f"systemctl start --no-block rueckschau@{target}.service"
    assert _starts(calls) == [start]


@pytest.mark.parametrize(
    "request_text",
    ["2024; reboot", "../x", "20245", "", "2024\nevaluate", "feed", "feed x"],
)
def test_bad_request_starts_nothing(systemd, request_text):
    """Anything but a year or evaluate starts no unit; the timer starts the feed."""
    proc, calls = systemd(REQUEST, request_text)
    assert proc.returncode == 2
    assert _starts(calls) == []


def test_failed_read_waits_and_starts_nothing(systemd):
    """A failed read starts no unit and waits before the path unit retries."""
    proc, calls = systemd(REQUEST, "2024", bridge_rc=2)
    assert proc.returncode == 0
    assert _starts(calls) == []
    assert "sleep 30" in calls


@pytest.mark.parametrize(
    "running",
    [
        {"active": "rueckschau@2024.service loaded"},
        {"user_active": "rueckschau-run.service loaded"},
    ],
)
def test_active_run_leaves_the_request_waiting(systemd, running):
    """While a unit run or a run by hand is active, the request stays unread."""
    proc, calls = systemd(REQUEST, "evaluate", **running)
    assert proc.returncode == 0
    assert _starts(calls) == []
    assert _reads(calls) == []
    assert "sleep 30" in calls
    assert f"systemctl {LISTING} rueckschau@*.service" in calls


CONDITION = _command("rueckschau@.service", "ExecCondition", "2024")


@pytest.mark.parametrize(
    ("user_active", "list_rc", "expect"),
    [
        ("", 0, 0),
        ("rueckschau-run.service loaded", 0, 1),
        ("rueckschau-apply-2023.service loaded", 0, 1),
        ("", 1, 0),
    ],
)
def test_condition_skips_while_a_user_run_is_active(
    systemd, user_active, list_rc, expect
):
    """The unit skips (1) while any rueckschau-* user unit runs; else it runs (0).

    An unreachable user manager lets the unit run; its systemd-run then
    fails, and ExecStopPost reports the failure.
    """
    proc, calls = systemd(CONDITION, user_active=user_active, list_rc=list_rc)
    assert proc.returncode == expect
    assert calls == [f"systemctl --machine=nextcloud@ --user {LISTING} rueckschau-*"]


STOP = _command("rueckschau@.service", "ExecStopPost", "2024")


def test_stop_names_the_inner_units_that_the_run_starts():
    """ExecStopPost stops exactly the inner units that this instance starts."""
    start = " ".join(_command("rueckschau@.service", "ExecStart", "2024"))
    post = " ".join(_command("rueckschau@.service", "ExecStartPost", "2024"))
    assert "--unit=rueckschau-run-2024 " in start
    assert " -p KillMode=mixed " in start
    assert "--unit=rueckschau-apply-2024 " in post
    assert "--setenv=RUECKSCHAU_USER=${RUECKSCHAU_USER}" in post
    assert "stop rueckschau-run-2024.service rueckschau-apply-2024.service;" in STOP[2]


def test_skip_stops_nothing(systemd):
    """A skipped run stops nothing and writes no status."""
    proc, calls = systemd(STOP, result="exec-condition")
    assert proc.returncode == 0
    assert calls == []


def test_success_or_manual_stop_stops_the_inner_units(systemd):
    """A manual stop ends with result success; the inner units stop too.

    The status stays: the run script reports its own end.
    """
    proc, calls = systemd(STOP, result="success")
    assert proc.returncode == 0
    units = "rueckschau-run-2024.service rueckschau-apply-2024.service"
    assert calls == [f"systemctl --machine=nextcloud@ --user stop {units}"]


def test_failure_stops_its_own_inner_units_and_reports(systemd):
    """A failed run stops only its own user units and reports failed."""
    proc, calls = systemd(STOP, result="timeout")
    assert proc.returncode == 0
    units = "rueckschau-run-2024.service rueckschau-apply-2024.service"
    assert calls[0] == f"systemctl --machine=nextcloud@ --user stop {units}"
    assert calls[1].startswith("systemd-run --machine=nextcloud@ --user ")
    assert calls[1].endswith(
        "/home/nc/bin/rueckschau-bridge.sh status 2024 failed the unit failed"
    )


def test_feed_timer_starts_the_feed_unit():
    """The nightly timer starts the run unit with the target feed."""
    text = (REPO / "host" / "rueckschau-feed.timer").read_text()
    assert "\nUnit=rueckschau@feed.service\n" in text
    assert "\nOnCalendar=*-*-* 03:30:00\n" in text
