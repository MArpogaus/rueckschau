"""The shell lines of the root unit, run with stand-ins for systemd."""

import configparser
import os
import shlex
import stat
import subprocess

import pytest
from conftest import REPO

ENV = {"RUECKSCHAU_SERVICE_USER": "nextcloud", "RUECKSCHAU_SERVICE_HOME": "/home/nc"}


def _command(key: str) -> list[str]:
    parser = configparser.ConfigParser(interpolation=None, strict=False)
    parser.read(REPO / "host" / "rueckschau-feed.service")
    line = parser["Service"][key].removeprefix("-")
    for name, value in ENV.items():
        line = line.replace("${" + name + "}", value)
    return shlex.split(line.replace("$$", "$"))


def _stub(path, body):
    path.write_text("#!/bin/bash\n" + body)
    path.chmod(path.stat().st_mode | stat.S_IXUSR)


@pytest.fixture
def systemd(tmp_path):
    """Return a function that runs a command with logging stand-ins in PATH.

    ``user_active`` is what ``list-units`` prints for the service user's
    manager; ``list_rc`` is its exit code. ``inner_rc`` is the exit code of
    ``is-active`` for the inner unit: 0 while it runs, else 3.
    """
    log = tmp_path / "calls.log"

    def _run(command, user_active="", result="success", list_rc=0, inner_rc=0):
        listed = f'[[ $* == *--user*list-units* ]] && printf "%s" {user_active!r}'
        _stub(tmp_path / "systemd-run", f'echo "systemd-run $*" >>{log}\n')
        inner = f"[[ $* == *is-active* ]] && exit {inner_rc}"
        _stub(
            tmp_path / "systemctl",
            f'echo "systemctl $*" >>{log}\n{listed} && exit {list_rc}\n'
            f"{inner}\nexit 0\n",
        )
        env = {**os.environ, **ENV, "SERVICE_RESULT": result,
               "PATH": f"{tmp_path}:{os.environ['PATH']}"}  # fmt: skip
        proc = subprocess.run(
            command, env=env, capture_output=True, text=True, check=False
        )
        calls = log.read_text().splitlines() if log.exists() else []
        log.unlink(missing_ok=True)
        return proc, calls

    return _run


LISTING = "list-units --plain --no-legend --state=active,activating,deactivating"
CONDITION = _command("ExecCondition")


@pytest.mark.parametrize(
    ("user_active", "list_rc", "expect"),
    [
        ("", 0, 0),
        ("rueckschau-run.service loaded", 0, 1),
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


STOP = _command("ExecStopPost")


def test_stop_names_the_inner_unit_that_the_run_starts():
    """ExecStopPost stops exactly the inner unit that the run starts."""
    start = " ".join(_command("ExecStart"))
    assert "--unit=rueckschau-run " in start
    assert " -p KillMode=mixed " in start
    assert " -p OOMPolicy=continue " in start
    assert start.endswith("/home/nc/bin/rueckschau-run.sh")
    assert "stop rueckschau-run.service;" in STOP[2]


ACTIVE = (
    "systemctl --machine=nextcloud@ --user is-active --quiet rueckschau-run.service"
)


def test_skip_stops_nothing(systemd):
    """A skipped run stops nothing and writes no status."""
    proc, calls = systemd(STOP, result="exec-condition")
    assert proc.returncode == 0
    assert calls == []


def test_success_or_manual_stop_stops_the_inner_units(systemd):
    """A manual stop ends with result success; the inner unit stops too.

    The status stays: the run script reports its own end.
    """
    proc, calls = systemd(STOP, result="success")
    assert proc.returncode == 0
    assert calls == [
        ACTIVE,
        "systemctl --machine=nextcloud@ --user stop rueckschau-run.service",
    ]


def test_a_run_that_ended_is_not_stopped(systemd):
    """The inner unit of a normal end is gone; a stop would log an error."""
    proc, calls = systemd(STOP, result="success", inner_rc=3)
    assert proc.returncode == 0
    assert calls == [ACTIVE]


def test_failure_stops_its_own_inner_units_and_reports(systemd):
    """A failed run stops its user unit and reports failed."""
    proc, calls = systemd(STOP, result="timeout")
    assert proc.returncode == 0
    stop = "systemctl --machine=nextcloud@ --user stop rueckschau-run.service"
    assert calls[:2] == [ACTIVE, stop]
    assert calls[2].startswith("systemd-run --machine=nextcloud@ --user ")
    assert calls[2].endswith(
        "/home/nc/bin/rueckschau-bridge.sh status failed the unit failed"
    )


def test_feed_timer_starts_the_feed_unit():
    """The nightly timer starts the feed unit."""
    text = (REPO / "host" / "rueckschau-feed.timer").read_text()
    assert "\nUnit=rueckschau-feed.service\n" in text
    assert "\nOnCalendar=*-*-* 03:30:00\n" in text
