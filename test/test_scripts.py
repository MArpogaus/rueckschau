"""photobook-run.sh with stand-ins for podman, the engine and the bridge."""

import fcntl
import os
import re
import shutil
import signal
import stat
import subprocess
import time

import pytest
from conftest import REPO

PODMAN = """#!/bin/bash
echo "$*" >>"$CALLS"
if [[ $1 == stop ]]; then
	[[ -f $CALLS.pid ]] || exit 1
	[[ -f $CALLS.stopped ]] || kill "$(cat "$CALLS.pid")"
	touch "$CALLS.stopped"; exit 0
fi
if [[ $1 == exec && $2 == -u ]]; then echo abc123; exit 0; fi
if [[ $1 == exec ]]; then cat >/dev/null; printf '1\\tx\\n2\\tx\\n'; exit 0; fi
if [[ " $* " == *" --entrypoint cat "* ]]; then
	if [[ $ENGINE == slow ]]; then
		sleep 60 &
		trap 'kill $!; sleep 1; echo gone >>"$CALLS.gone"; exit 143' TERM
		echo $$ >"$CALLS.pid"
		wait $!
	fi
	echo "SELECT 1;"; exit "$EXPORT_RC"
fi
case $ENGINE in
block) echo $$ >"$CALLS.pid"; exec sleep 60 ;;
late) sleep 1; echo $$ >"$CALLS.pid"; exec sleep 60 ;;
fail) exit 1 ;;
exit2) exit 2 ;;
year)
	mkdir -p "$STATE/select" && printf '1\\n2\\n3\\n' >"$STATE/select/2024.txt"
	echo "Trips of 2024: none found." >"$STATE/select/2024.trips.txt"
	;;
link) mkdir -p "$STATE/select" && ln -s /etc/hostname "$STATE/select/2024.trips.txt" ;;
evaluate)
	e=$STATE/evaluate && mkdir -p "$e"
	printf 'table\\nmargin recall@2fav: +0.27: pass\\n' >"$e/moment.txt"
	printf 'table\\nmargin: fail (only a per-moment variant can pass)\\n' >"$e/topk.txt"
	;;
esac
"""


def _executable(path, body):
    path.write_text(body)
    path.chmod(path.stat().st_mode | stat.S_IXUSR)


@pytest.fixture
def run(tmp_path):
    """Return a function that runs a copy of photobook-run.sh with stand-ins."""
    bin_dir, state = tmp_path / "bin", tmp_path / "state"
    bin_dir.mkdir()
    state.mkdir()
    shutil.copy(REPO / "host" / "photobook-run.sh", bin_dir / "photobook-run.sh")
    log = tmp_path / "bridge.log"
    _executable(
        bin_dir / "photobook-bridge.sh",
        f'#!/bin/bash\necho "$*" >>{log}\n[[ $1 != trips ]] || exit "$TRIPS_RC"\n',
    )
    _executable(bin_dir / "podman", PODMAN)
    calls_log = tmp_path / "podman.log"

    def _env(engine, export_rc=0, trips_rc=0):
        return {**os.environ, "PHOTOBOOK_IMAGE": "img", "PHOTOBOOK_USER": "admin",
               "PHOTOBOOK_STATE": str(state), "PHOTOBOOK_DATA": str(tmp_path),
               "PHOTOBOOK_PODMAN": str(bin_dir / "podman"), "STATE": str(state),
               "ENGINE": engine, "EXPORT_RC": str(export_rc),
               "TRIPS_RC": str(trips_rc), "CALLS": str(calls_log)}  # fmt: skip

    def _bridge_calls():
        return log.read_text().splitlines() if log.exists() else []

    def _run(target, engine, export_rc=0, trips_rc=0):
        env = _env(engine, export_rc, trips_rc)
        proc = subprocess.run([str(bin_dir / "photobook-run.sh"), target], env=env,
                              capture_output=True, text=True, check=False)  # fmt: skip
        return proc, _bridge_calls(), state

    _run.bridge_calls = _bridge_calls
    _run.start = lambda target, engine: subprocess.Popen(
        [str(bin_dir / "photobook-run.sh"), target], env=_env(engine),
        stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)  # fmt: skip

    _run.podman_calls = lambda: (
        calls_log.read_text().splitlines() if calls_log.exists() else []
    )
    return _run


def test_year_reports_running_then_ranked(run):
    """A year run reports running, the trips, then ranked with the count."""
    proc, calls, state = run("2024", "year")
    assert proc.returncode == 0, proc.stderr
    assert calls == ["status 2024 running",
                     f"trips 2024 {state}/select/2024.trips.txt",
                     "status 2024 ranked 3 suggestions"]  # fmt: skip


@pytest.mark.parametrize("target", ["2024", "evaluate"])
def test_engine_call_is_locked_down(run, tmp_path, target):
    """The engine runs without network, rights and writable root; target is last."""
    proc, _, state = run(target, "year" if target == "2024" else "evaluate")
    assert proc.returncode == 0, proc.stderr
    (engine,) = [c for c in run.podman_calls() if "--read-only --tmpfs" in c]
    args = engine.split()
    assert re.fullmatch(rf"photobook-{target}-\d+", args.pop(2))
    assert args == [
        "run", "--name", "--rm", "--cgroups=split", "--network=none", "--cap-drop=all",
        "--security-opt=no-new-privileges", "--read-only", "--tmpfs",
        "/tmp:size=256m", "--pids-limit=512", "-e", "OMP_NUM_THREADS=3",
        "-e", "HOME=/tmp",
        "-v", f"{tmp_path}/appdata_abc123/preview:/previews:ro",
        "-v", f"{state}:/state:Z", "-v", f"{state}/export:/state/export:ro",
        "img", target,
    ]  # fmt: skip


def _signal_during_engine(
    run, engine="block", sig=signal.SIGTERM, marker="--read-only --tmpfs"
):
    started = time.monotonic()
    proc = run.start("2024", engine)
    try:
        while not any(marker in c for c in run.podman_calls()):
            assert time.monotonic() - started < 10, "container never started"
            time.sleep(0.05)
        proc.send_signal(sig)
        proc.wait(timeout=5)
    except subprocess.TimeoutExpired:
        pass
    finally:
        proc.kill()
    return proc


@pytest.mark.parametrize("sig", [signal.SIGTERM, signal.SIGINT])
def test_signal_stops_the_named_engine(run, sig):
    """TERM or INT during the engine stops that container; exit 143, failed."""
    proc = _signal_during_engine(run, sig=sig)
    calls = run.podman_calls()
    (engine,) = [c.split() for c in calls if "--read-only --tmpfs" in c]
    name = engine[engine.index("--name") + 1]
    assert f"stop -t 30 {name}" in calls
    assert proc.returncode == 143
    assert run.bridge_calls() == ["status 2024 running", "status 2024 failed"]


def test_term_before_the_container_exists_still_stops_it(run):
    """A failing stop is retried until the container exists; the run ends at once."""
    started = time.monotonic()
    proc = _signal_during_engine(run, "late")
    assert proc.returncode == 143
    assert time.monotonic() - started < 10
    assert len([c for c in run.podman_calls() if c.startswith("stop -t 30")]) > 1


def test_run_ends_only_after_the_container_is_gone(run, tmp_path):
    """The exit, and so the lock, comes after the container has ended."""
    proc = _signal_during_engine(run, "slow", marker="--entrypoint cat")
    assert proc.returncode == 143
    assert (tmp_path / "podman.log.gone").exists()


def test_engine_exit_code_still_fails_the_run(run):
    """An engine that exits 2 ends the run with 2 and reports failed once."""
    proc, calls, _ = run("2024", "exit2")
    assert proc.returncode == 2
    assert calls == ["status 2024 running", "status 2024 failed"]


def test_export_call_is_locked_down(run):
    """The export reads the SQL from the image without network or rights."""
    proc, _, _ = run("2024", "year")
    assert proc.returncode == 0, proc.stderr
    (export,) = [c for c in run.podman_calls() if "--entrypoint cat" in c]
    args = export.split()
    assert re.fullmatch(r"photobook-export-\d+", args.pop(2))
    assert args == [
        "run", "--name", "--rm", "--network=none", "--cap-drop=all",
        "--security-opt=no-new-privileges", "--read-only",
        "--entrypoint", "cat", "img", "/opt/photosieve/sql/export.sql",
    ]  # fmt: skip


@pytest.mark.parametrize("target", ["20245", "2024/..", "", "202", "evaluatex"])
def test_bad_target_stops_before_podman(run, target):
    """A target that is no year or evaluate exits 2 before any podman call."""
    proc, calls, _ = run(target, "year")
    assert proc.returncode == 2
    assert "usage" in proc.stderr
    assert run.podman_calls() == []
    assert calls == []


def test_failed_trips_report_keeps_the_run(run):
    """A bridge that cannot take the trips table leaves the run ranked."""
    proc, calls, _ = run("2024", "year", trips_rc=2)
    assert proc.returncode == 0, proc.stderr
    assert calls[-1] == "status 2024 ranked 3 suggestions"
    assert "cannot report the trips" in proc.stderr


def test_evaluate_reports_the_tables_and_verdicts(run):
    """The backtest sends each table and reads each verdict from its last line."""
    proc, calls, state = run("evaluate", "evaluate")
    assert proc.returncode == 0, proc.stderr
    assert calls == ["status evaluate running",
                     f"report moment {state}/evaluate/moment.txt",
                     f"report topk {state}/evaluate/topk.txt",
                     "status evaluate done moment pass, topk fail"]  # fmt: skip


def test_evaluate_without_tables_reports_done(run):
    """No table gives done with an empty detail, not a literal glob."""
    proc, calls, _ = run("evaluate", "none")
    assert proc.returncode == 0, proc.stderr
    assert calls == ["status evaluate running", "status evaluate done "]


@pytest.mark.parametrize(
    ("engine", "export_rc"), [("fail", 0), ("year", 1), ("none", 0)]
)
def test_failure_reports_failed_once(run, engine, export_rc):
    """A failed engine, export or count reports failed once, without partial files."""
    proc, calls, state = run("2024", engine, export_rc)
    assert proc.returncode != 0
    assert calls == ["status 2024 running", "status 2024 failed"]
    assert not (state / "export" / "manifest.tsv.tmp").exists()


def test_held_lock_reports_nothing(run, tmp_path):
    """A second run while the lock is held stops before it reports a status."""
    (tmp_path / "state").mkdir(exist_ok=True)
    fd = os.open(tmp_path / "state", os.O_RDONLY)
    try:
        fcntl.flock(fd, fcntl.LOCK_EX)
        proc, calls, _ = run("2024", "year")
    finally:
        os.close(fd)
    assert proc.returncode == 2
    assert "another run" in proc.stderr
    assert calls == []


def test_lock_follows_no_symlink(run, tmp_path):
    """A planted .lock symlink is not opened, so its target keeps its bytes."""
    victim = tmp_path / "victim"
    victim.write_text("keep")
    (tmp_path / "state" / ".lock").symlink_to(victim)
    proc, _, _ = run("2024", "year")
    assert "symlink" in proc.stderr
    assert victim.read_text() == "keep"


def test_symlink_from_the_engine_fails_the_run(run):
    """A symlink in the state stops the run before the bridge copies a file."""
    proc, calls, _ = run("2024", "link")
    assert proc.returncode == 2
    assert "symlink" in proc.stderr
    assert calls == ["status 2024 running", "status 2024 failed"]


def test_evaluate_drops_old_tables(run, tmp_path):
    """A table of a variant that the run no longer makes is not reported."""
    old = tmp_path / "state" / "evaluate"
    old.mkdir(parents=True)
    (old / "event.txt").write_text("table\nmargin: pass\n")
    proc, calls, _ = run("evaluate", "evaluate")
    assert proc.returncode == 0, proc.stderr
    assert not any("event" in c for c in calls)


def test_cleanup_is_scoped_to_evaluate_tables(run, tmp_path):
    """A year run keeps evaluate files; an evaluate run drops only the txt."""
    old = tmp_path / "state" / "evaluate"
    old.mkdir(parents=True)
    (old / "x.txt").write_text("t\n")
    (old / "x.json").write_text("{}")
    kept = tmp_path / "state" / "select" / "2023.txt"
    kept.parent.mkdir(parents=True, exist_ok=True)
    kept.write_text("1\n")
    proc, _, _ = run("2024", "year")
    assert proc.returncode == 0, proc.stderr
    assert sorted(p.name for p in old.iterdir()) == ["x.json", "x.txt"]
    proc, _, _ = run("evaluate", "none")
    assert proc.returncode == 0, proc.stderr
    assert sorted(p.name for p in old.iterdir()) == ["x.json"]
    assert kept.read_text() == "1\n"


APPLY_PODMAN = """#!/bin/bash
if [[ $* == *psql* ]]; then cat >/dev/null; echo 1; exit 0; fi
if [[ $* == *tag:files:add* && $* == *" 2 "* ]]; then exit 1; fi
exit 0
"""


def test_apply_counts_a_failed_add_and_goes_on(tmp_path):
    """A suggestion deleted after the export does not stop the apply."""
    bin_dir, state = tmp_path / "bin", tmp_path / "state"
    for d in (bin_dir, state / "export", state / "select"):
        d.mkdir(parents=True)
    shutil.copy(REPO / "host" / "photobook-apply.sh", bin_dir / "photobook-apply.sh")
    log = tmp_path / "bridge.log"
    _executable(bin_dir / "photobook-bridge.sh", f'#!/bin/bash\necho "$*" >>{log}\n')
    _executable(bin_dir / "podman", APPLY_PODMAN)
    (state / "export" / "manifest.tsv").write_text("1\tx\n2\tx\n3\tx\n")
    (state / "select" / "2024.txt").write_text("2\n3\n")
    env = {**os.environ, "PHOTOBOOK_STATE": str(state),
           "PHOTOBOOK_PODMAN": str(bin_dir / "podman")}  # fmt: skip
    proc = subprocess.run([str(bin_dir / "photobook-apply.sh"), "2024"], env=env,
                          capture_output=True, text=True, check=False)  # fmt: skip
    assert proc.returncode == 0, proc.stderr
    assert "cannot tag 2" in proc.stderr
    assert log.read_text().splitlines() == [
        "status 2024 done 1 added, 1 removed, 1 not changed, 2 suggestions"
    ]


def test_evaluate_follows_no_planted_directory_link(run, tmp_path):
    """A planted evaluate link stops the run before any table is removed."""
    victim = tmp_path / "victim"
    victim.mkdir()
    (victim / "notes.txt").write_text("keep")
    (tmp_path / "state" / "evaluate").symlink_to(victim)
    proc, calls, _ = run("evaluate", "evaluate")
    assert proc.returncode == 2
    assert "symlink" in proc.stderr
    assert (victim / "notes.txt").read_text() == "keep"
    assert calls == ["status evaluate running", "status evaluate failed"]


def test_export_follows_no_planted_link(run, tmp_path):
    """A planted export link stops the run before the manifest is written."""
    victim = tmp_path / "victim"
    victim.mkdir()
    (tmp_path / "state" / "export").symlink_to(victim)
    proc, calls, _ = run("2024", "year")
    assert proc.returncode == 2
    assert "symlink" in proc.stderr
    assert list(victim.iterdir()) == []
    assert calls == ["status 2024 running", "status 2024 failed"]
