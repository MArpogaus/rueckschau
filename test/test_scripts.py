"""rueckschau-run.sh with stand-ins for podman, the engine and the bridge."""

import fcntl
import json
import os
import re
import shutil
import signal
import stat
import subprocess
import time

import pytest
from conftest import REPO

CONTRACT = (REPO / "test" / "golden" / "contract.txt").read_text().strip()

PODMAN = """#!/bin/bash
echo "$*" >>"$CALLS"
if [[ $1 == stop ]]; then
	[[ -f $CALLS.pid ]] || exit 1
	[[ -f $CALLS.stopped ]] || kill "$(cat "$CALLS.pid")"
	touch "$CALLS.stopped"; exit 0
fi
if [[ $1 == exec && $2 == -u ]]; then
	case "$*" in
	*rueckschau:users*) printf '%s' "${FEED_USERS-}"; exit "${USERS_RC-0}" ;;
	*"rueckschau:user "*)
		[[ ${*: -1} != "${USER_FAIL-}" ]] || exit 1
		printf '%s\n' "${USER_FILE-"{}"}"; exit 0 ;;
	esac
	echo abc123; exit 0
fi
if [[ $1 == exec ]]; then
	cat >"$CALLS.sql"; sleep "${EXPORT_SLEEP-0}"
	[[ -n ${EXPORT_EMPTY-} ]] || printf '1\\tx\\n2\\tx\\n'
	exit "$EXPORT_RC"
fi
if [[ ${*: -1} == contract ]]; then
	[[ $ENGINE == contract-block ]] && { echo $$ >"$CALLS.pid"; exec sleep 60; }
	[[ $ENGINE == contract-flood ]] && { yes 1 | head -c 100000000; exit 0; }
	[[ ${CONTRACT-1} == fail ]] && exit 1
	echo "${CONTRACT-1}"; exit 0
fi
st=$STATE
for a in "$@"; do [[ $a != *:/state:Z ]] || st=${a%:/state:Z}; done
if [[ $ENGINE == feed ]]; then
	[[ -z ${FEED_FAIL-} || $st != */"$FEED_FAIL" ]] || exit 1
	case ${*: -1} in
	evaluate) mkdir -p "$st/evaluate"; exit "${EVAL_RC-0}" ;;
	feed)
		mkdir -p "$st/feed"; echo '{"results": []}' >"$st/feed/results.json"
		printf 'result\tview\trank\tfileid\tscore\tkeeper\n' >"$st/feed/photos.tsv" ;;
	esac
	exit 0
fi
if [[ ${*: -1} == index ]]; then
	case $ENGINE in block | late | fail | exit2) ;; *) exit 0 ;; esac
fi
case $ENGINE in
block) echo $$ >"$CALLS.pid"; exec sleep 60 ;;
late) sleep 1; echo $$ >"$CALLS.pid"; exec sleep 60 ;;
fail) exit 1 ;;
exit2) exit 2 ;;
collection-*) [[ ${*: -2:1} != "${ENGINE#collection-}" ]] || exit 1 ;;
link)
	mkdir -p "$STATE/select"
	ln -s /etc/hostname "$STATE/select/2024-year.trips.txt"
	;;
fifo-*)
	mkdir -p "$STATE/select" "$STATE/evaluate"
	mkfifo "$STATE/${ENGINE#fifo-}"
	;;
badname)
	mkdir -p "$STATE/evaluate" && echo pass >"$STATE/evaluate/a;b.txt"
	;;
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
    """Return a function that runs a copy of rueckschau-run.sh with stand-ins."""
    bin_dir, state = tmp_path / "bin", tmp_path / "state"
    bin_dir.mkdir()
    state.mkdir()
    shutil.copy(REPO / "host" / "rueckschau-run.sh", bin_dir / "rueckschau-run.sh")
    log = tmp_path / "bridge.log"
    _executable(
        bin_dir / "rueckschau-bridge.sh",
        f'#!/bin/bash\necho "$*" >>{log}\n'
        '[[ $1 != trips ]] || exit "$TRIPS_RC"\n'
        '[[ $1 != photos ]] || exit "$PHOTOS_RC"\n'
        '[[ $1 != copies ]] || exit "$COPIES_RC"\n'
        '[[ $1 != report ]] || exit "$REPORT_RC"\n'
        '[[ $1 != feed ]] || exit "${FEED_RC:-0}"\n',
    )
    (bin_dir / "rueckschau-export.sql").write_text("SELECT 1;\n")
    _executable(bin_dir / "podman", PODMAN)
    calls_log = tmp_path / "podman.log"

    def _env(engine, export_rc=0, trips_rc=0, photos_rc=0, copies_rc=0,
             contract=CONTRACT, report_rc=0, extra=None):  # fmt: skip
        return {**os.environ, "RUECKSCHAU_IMAGE": "img", "RUECKSCHAU_USER": "admin",
               "RUECKSCHAU_STATE": str(state), "RUECKSCHAU_DATA": str(tmp_path),
               "RUECKSCHAU_PODMAN": str(bin_dir / "podman"), "STATE": str(state),
               "ENGINE": engine, "EXPORT_RC": str(export_rc),
               "TRIPS_RC": str(trips_rc), "PHOTOS_RC": str(photos_rc),
               "COPIES_RC": str(copies_rc), "CONTRACT": contract,
               "REPORT_RC": str(report_rc), "CALLS": str(calls_log),
               **(extra or {})}  # fmt: skip

    def _bridge_calls():
        return log.read_text().splitlines() if log.exists() else []

    def _run(target, engine, export_rc=0, trips_rc=0, photos_rc=0, copies_rc=0,
             contract=CONTRACT, report_rc=0, **extra):  # fmt: skip
        env = _env(engine, export_rc, trips_rc, photos_rc, copies_rc, contract,
                   report_rc, extra)  # fmt: skip
        proc = subprocess.run([str(bin_dir / "rueckschau-run.sh"), target], env=env,
                              capture_output=True, text=True, check=False,
                              timeout=60)  # fmt: skip
        return proc, _bridge_calls(), state

    _run.bridge_calls = _bridge_calls
    _run.state = state
    _run.start = lambda target, engine: subprocess.Popen(
        [str(bin_dir / "rueckschau-run.sh"), target], env=_env(engine),
        stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)  # fmt: skip

    _run.podman_calls = lambda: (
        calls_log.read_text().splitlines() if calls_log.exists() else []
    )
    return _run


def test_year_reports_running_then_ranked(run):
    """A year run reports running, trips, photos files, copies, then ranked."""
    proc, calls, state = run("2024", "year")
    assert proc.returncode == 0, proc.stderr
    year, trips = f"{state}/select/2024-year", f"{state}/select/2024-trips"
    photos = f"{year}.photos.tsv {year}.json {trips}.photos.tsv"
    assert calls == ["status 2024 running",
                     f"trips 2024 {trips}.trips.txt",
                     f"photos 2024 {photos}",
                     f"copies 2024 {year}.copies.tsv",
                     "status 2024 ranked"]  # fmt: skip


@pytest.mark.parametrize(
    ("contract", "shown"),
    [("2", "2"), ("", "none"), ("fail", "none"), (f"{CONTRACT}abc", "none")],
)
def test_other_contract_stops_before_the_export(run, contract, shown):
    """An image with another contract, or none, stops the run before the export."""
    proc, calls, _ = run("2024", "year", contract=contract)
    assert proc.returncode == 2
    assert (
        f"the image has the engine contract {shown}; this script needs {CONTRACT}: "
        f"use an image with contract {CONTRACT}, or the rueckschau release that fits "
        "the image" in proc.stderr
    )
    assert not any(c.startswith("exec -i") for c in run.podman_calls())
    assert calls == ["status 2024 running", "status 2024 failed"]


def test_contract_answer_is_cut_while_it_is_written(run):
    """An endless contract answer fills no disk: the script keeps 16 bytes."""
    proc, calls, state = run("2024", "contract-flood")
    assert proc.returncode == 2
    assert "the image has the engine contract none;" in proc.stderr
    assert (state / "contract.txt").stat().st_size == 16
    assert calls == ["status 2024 running", "status 2024 failed"]


def test_contract_call_is_locked_down(run):
    """The contract call runs without network, rights, writable root and mounts."""
    proc, _, _ = run("2024", "year")
    assert proc.returncode == 0, proc.stderr
    (call,) = [c.split() for c in run.podman_calls() if c.endswith(" contract")]
    assert re.fullmatch(r"rueckschau-2024-contract-\d+", call.pop(2))
    assert call == [
        "run", "--name", "--rm", "--cgroups=split", "--network=none",
        "--cap-drop=all", "--security-opt=no-new-privileges", "--read-only",
        "--pids-limit=512", "img", "contract",
    ]  # fmt: skip


def test_term_during_the_contract_call_stops_it(run):
    """TERM while the contract call runs stops that container; exit 143."""
    proc = _signal_during_engine(run, "contract-block", marker=" contract")
    (call,) = [c.split() for c in run.podman_calls() if c.endswith(" contract")]
    assert f"stop -t 30 {call[call.index('--name') + 1]}" in run.podman_calls()
    assert proc.returncode == 143


def _engine_calls(run):
    return [c.split() for c in run.podman_calls() if "--tmpfs" in c]


@pytest.mark.parametrize(
    ("target", "verbs"),
    [("2024", [["index"], ["collection", "year", "2024"],
               ["collection", "trips", "2024"]]),
     ("evaluate", [["index"], ["evaluate"]])],
)  # fmt: skip
def test_engine_calls_are_locked_down(run, tmp_path, target, verbs):
    """Each engine call runs without network, rights and writable root; index first."""
    proc, _, state = run(target, "year" if target == "2024" else "evaluate")
    assert proc.returncode == 0, proc.stderr
    calls = _engine_calls(run)
    assert [args[args.index("img") + 1 :] for args in calls] == verbs
    for args, verb in zip(calls, verbs, strict=True):
        assert re.fullmatch(rf"rueckschau-{target}-{verb[0]}-\d+", args.pop(2))
        assert args == [
            "run", "--name", "--rm", "--cgroups=split", "--network=none",
            "--cap-drop=all", "--security-opt=no-new-privileges", "--read-only",
            "--pids-limit=512", "--tmpfs", "/tmp:size=256m", "-e",
            "OMP_NUM_THREADS=3", "-e", "HOME=/tmp",
            "-e", "PHOTOSIEVE_INDEX_DIR=/index", "-v", f"{state}/index:/index:Z",
            "-v", f"{tmp_path}/appdata_abc123/preview:/previews:ro",
            "-v", f"{state}:/state:Z", "-v", f"{state}/export:/state/export:ro",
            "img", *verb,
        ]  # fmt: skip


def test_failed_index_stops_before_the_pick(run):
    """An index that exits 2 ends the run before the collection runs."""
    proc, calls, _ = run("2024", "exit2")
    assert proc.returncode == 2
    assert [args[-1] for args in _engine_calls(run)] == ["index"]
    assert calls == ["status 2024 running", "status 2024 failed"]


@pytest.mark.parametrize("name", ["year", "trips"])
def test_failed_collection_stops_the_run(run, name):
    """A collection that fails ends the run before any file goes to the app."""
    proc, calls, _ = run("2024", f"collection-{name}")
    assert proc.returncode != 0
    assert _engine_calls(run)[-1][-2:] == [name, "2024"]
    assert calls == ["status 2024 running", "status 2024 failed"]


def _signal_during_engine(run, engine="block", sig=signal.SIGTERM, marker="--tmpfs"):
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
    (engine,) = [c.split() for c in calls if "--tmpfs" in c]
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


def test_engine_exit_code_still_fails_the_run(run):
    """An engine that exits 2 ends the run with 2 and reports failed once."""
    proc, calls, _ = run("2024", "exit2")
    assert proc.returncode == 2
    assert calls == ["status 2024 running", "status 2024 failed"]


def test_export_feeds_the_sql_next_to_the_script_read_only(run, tmp_path):
    """The export pipes rueckschau-export.sql into a read-only psql, no image."""
    proc, _, _ = run("2024", "year")
    assert proc.returncode == 0, proc.stderr
    (export,) = [c for c in run.podman_calls() if c.startswith("exec -i -u postgres")]
    assert "PGOPTIONS=-c default_transaction_read_only=on" in export
    assert (tmp_path / "podman.log.sql").read_text() == "SELECT 1;\n"


def test_missing_export_sql_stops_before_podman(run, tmp_path):
    """Without rueckschau-export.sql next to the script the run exits 2 at once."""
    (tmp_path / "bin" / "rueckschau-export.sql").unlink()
    proc, calls, _ = run("2024", "year")
    assert proc.returncode == 2
    assert "rueckschau-export.sql is missing" in proc.stderr
    assert run.podman_calls() == []
    assert calls == []


@pytest.mark.parametrize("target", ["20245", "2024/..", "", "202", "evaluatex"])
def test_bad_target_stops_before_podman(run, target):
    """A target that is no year, evaluate or feed exits 2 before any podman call."""
    proc, calls, _ = run(target, "year")
    assert proc.returncode == 2
    assert "usage" in proc.stderr
    assert run.podman_calls() == []
    assert calls == []


def test_failed_trips_report_keeps_the_run(run):
    """A bridge that cannot take the trips table leaves the run ranked."""
    proc, calls, _ = run("2024", "year", trips_rc=2)
    assert proc.returncode == 0, proc.stderr
    assert calls[-1] == "status 2024 ranked"
    assert "cannot report the trips" in proc.stderr


def test_failed_photos_report_keeps_the_run(run):
    """A bridge that cannot take the photos files leaves the run ranked."""
    proc, calls, _ = run("2024", "year", photos_rc=2)
    assert proc.returncode == 0, proc.stderr
    assert calls[-1] == "status 2024 ranked"
    assert "cannot report the photos" in proc.stderr


def test_failed_copies_report_keeps_the_run(run):
    """A refused copies file is logged and the run still ends ranked."""
    proc, calls, _ = run("2024", "year", copies_rc=2)
    assert proc.returncode == 0, proc.stderr
    assert "cannot report the copies" in proc.stderr
    assert calls[-1] == "status 2024 ranked"


def test_evaluate_reports_the_tables_and_verdicts(run):
    """The backtest sends each table and reads each verdict from its last line."""
    proc, calls, state = run("evaluate", "evaluate")
    assert proc.returncode == 0, proc.stderr
    assert calls == ["status evaluate running",
                     f"report moment {state}/evaluate/moment.txt",
                     f"report topk {state}/evaluate/topk.txt",
                     "status evaluate done moment pass, topk fail"]  # fmt: skip


def test_evaluate_takes_no_verdict_from_a_refused_report(run):
    """A report that the bridge refuses counts as fail; the script does not read it."""
    proc, calls, _ = run("evaluate", "evaluate", report_rc=2)
    assert proc.returncode == 0, proc.stderr
    assert "cannot report moment" in proc.stderr
    assert calls[-1] == "status evaluate done moment fail, topk fail"


def test_evaluate_without_tables_reports_done(run):
    """No table gives done with an empty detail, not a literal glob."""
    proc, calls, _ = run("evaluate", "none")
    assert proc.returncode == 0, proc.stderr
    assert calls == ["status evaluate running", "status evaluate done "]


@pytest.mark.parametrize(("engine", "export_rc"), [("fail", 0), ("year", 1)])
def test_failure_reports_failed_once(run, engine, export_rc):
    """A failed engine or export reports failed once, without partial files."""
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


@pytest.mark.parametrize(
    ("target", "path"),
    [("2024", "select/2024-year.txt"), ("evaluate", "evaluate/moment.txt")],
)
def test_fifo_from_the_engine_fails_the_run(run, tmp_path, target, path):
    """A FIFO from the engine stops the run before a script reads it."""
    proc, calls, state = run(target, f"fifo-{path}")
    assert proc.returncode == 2
    assert f"special file is in the state: {state}/{path}" in proc.stderr
    assert calls == [f"status {target} running", f"status {target} failed"]


def test_report_without_a_variant_name_fails_the_run(run):
    """A report name outside the variant pattern ends the run as failed."""
    proc, calls, state = run("evaluate", "badname")
    assert proc.returncode == 2
    assert f"{state}/evaluate/a;b.txt has no variant name" in proc.stderr
    assert calls == ["status evaluate running", "status evaluate failed"]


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
    kept = tmp_path / "state" / "select" / "2023-year.txt"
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
echo "$*" >>"$CALLS"
[[ $1 == exec && $2 == -i && $3 == -u && $4 == www-data && $6 == php ]] || exit 1
if [[ $8 == rueckschau:albums ]]; then
	[[ $7 == /var/www/html/occ && $9 == admin ]] || exit 2
	[[ ${10} =~ ^[0-9]{4}$ && $# == 10 ]] || exit 2
	paste -sd, - >>"$CALLS"
	if [[ -n ${ALBUMS_FAIL:-} ]]; then
		echo "no valid photos-2024.tsv, tripphotos-2024.tsv and summary-2024.json"
		exit 2
	fi
	echo "3 albums, 5 added, 0 removed, 1 skipped"
	exit 0
fi
[[ $7 == /var/www/html/occ && $8 == rueckschau:apply ]] || exit 1
[[ $9 == admin && ${10} =~ ^rueckschau-[0-9]{4}$ && $# == 10 ]] || exit 2
mapfile -t ids
((${#ids[@]} > 0)) || { echo "no file ids on stdin"; exit 2; }
((${#ids[@]} <= 500)) || exit 2
for id in "${ids[@]}"; do [[ $id =~ ^[0-9]+$ ]] || exit 2; done
add=0 skip=0
for id in "${ids[@]}"; do
	if [[ $id == 2 ]]; then skip=$((skip + 1)); else add=$((add + 1)); fi
done
echo "$add added, 1 removed, $skip not changed"
"""


@pytest.fixture
def apply(tmp_path):
    """Return a function that runs a copy of rueckschau-apply.sh with stand-ins."""
    bin_dir, state = tmp_path / "bin", tmp_path / "state"
    for d in (bin_dir, state / "export", state / "select"):
        d.mkdir(parents=True)
    shutil.copy(REPO / "host" / "rueckschau-apply.sh", bin_dir / "rueckschau-apply.sh")
    log, calls = tmp_path / "bridge.log", tmp_path / "podman.log"
    _executable(bin_dir / "rueckschau-bridge.sh", f'#!/bin/bash\necho "$*" >>{log}\n')
    _executable(bin_dir / "podman", APPLY_PODMAN)
    (state / "export" / "manifest.tsv").write_text("1\tx\n2\tx\n3\tx\n")

    def _run(selected, user="admin", albums_fail="", trips="3\n"):
        (state / "select" / "2024-year.txt").write_text(selected)
        if trips is not None:
            (state / "select" / "2024-trips.txt").write_text(trips)
        env = {**os.environ, "RUECKSCHAU_STATE": str(state), "CALLS": str(calls),
               "RUECKSCHAU_PODMAN": str(bin_dir / "podman"),
               "RUECKSCHAU_APP_CONTAINER": "nextcloud-app",
               "ALBUMS_FAIL": albums_fail}  # fmt: skip
        env.pop("RUECKSCHAU_USER", None)
        if user:
            env["RUECKSCHAU_USER"] = user
        proc = subprocess.run([str(bin_dir / "rueckschau-apply.sh"), "2024"], env=env,
                              capture_output=True, text=True, check=False,
                              timeout=30)  # fmt: skip
        lines = lambda p: p.read_text().splitlines() if p.exists() else []  # noqa: E731
        return proc, lines(log), lines(calls)

    return _run


def test_apply_makes_one_occ_call_and_counts_not_changed(apply):
    """The tag gets the year picks; the albums get them, a gap, the trip picks."""
    proc, bridge, calls = apply("2\n3\n")
    assert proc.returncode == 0, proc.stderr
    occ = "nextcloud-app php /var/www/html/occ"
    assert calls == [
        f"exec -i -u www-data {occ} rueckschau:apply admin rueckschau-2024",
        f"exec -i -u www-data {occ} rueckschau:albums admin 2024",
        "2,3,,3",
    ]
    summary = (
        "tag 1 added, 1 removed, 1 not changed, 2 suggestions, "
        "albums 3, 5 added, 0 removed, 1 skipped"
    )
    assert bridge == [f"status 2024 done {summary}"]
    assert proc.stdout.strip().endswith(f"done apply rueckschau-2024: {summary}")


def test_apply_without_skips_omits_not_changed(apply):
    """The summary names not changed only when some id was skipped."""
    proc, bridge, _ = apply("1\n3\n")
    assert proc.returncode == 0, proc.stderr
    summary = (
        "tag 2 added, 1 removed, 2 suggestions, albums 3, 5 added, 0 removed, 1 skipped"
    )
    assert bridge == [f"status 2024 done {summary}"]


@pytest.mark.parametrize(
    ("selected", "user", "trips", "message"),
    [("1\n9\n", "admin", "1\n", "not in the manifest"),
     ("1\n\n3\n", "admin", "1\n", "bad fileid"),
     ("1\n", "admin", "3\n9\n", "not in the manifest"),
     ("1\n", "admin", "3\nx\n", "bad fileid in select/2024-trips.txt"),
     ("1\n", "admin", "1\n" * 7, "select/2024-trips.txt is larger than the manifest"),
     ("1\n" * 7, "admin", "1\n", "select/2024-year.txt is larger than the manifest"),
     ("1\n", "admin", "1\n" * 4, "2024-trips.txt has more lines than the manifest"),
     ("1\n", "", "1\n", "RUECKSCHAU_USER")],
)  # fmt: skip
def test_apply_stops_before_occ(apply, selected, user, trips, message):
    """A bad id, an unknown id or a missing user exits 2 before the occ call."""
    proc, bridge, calls = apply(selected, user, trips=trips)
    assert proc.returncode == 2
    assert message in proc.stderr
    assert calls == []
    assert bridge == ["status 2024 failed"]


@pytest.mark.parametrize(
    ("year", "trips", "message"),
    [(500, 600, ""), (501, 0, "501 suggestions, more than 500")],
)
def test_only_the_year_file_has_a_count_cap(apply, tmp_path, year, trips, message):
    """The trips collection picks per trip, so its file has no count cap."""

    def picks(n, end="\n"):
        return "".join(f"{i}{end}" for i in range(1, n + 1))

    (tmp_path / "state" / "export" / "manifest.tsv").write_text(picks(700, "\tx\n"))
    proc, _, calls = apply(picks(year), trips=picks(trips))
    assert proc.returncode == (2 if message else 0), proc.stderr
    assert message in proc.stderr
    if not message:
        assert calls[-1] == picks(500, ",") + "," + picks(600, ",")[:-1]


@pytest.mark.parametrize("kind", ["fifo", "missing"])
def test_apply_reads_only_a_regular_pick_file(apply, tmp_path, kind):
    """A planted FIFO or a missing trips file stops apply before it reads."""
    if kind == "fifo":
        os.mkfifo(tmp_path / "state" / "select" / "2024-trips.txt")
    proc, bridge, calls = apply("1\n", trips=None)
    assert proc.returncode == 2
    assert "select/2024-trips.txt is missing or no regular file" in proc.stderr
    assert calls == []
    assert bridge == ["status 2024 failed"]


def test_failed_albums_keep_the_tag_and_report_failed(apply):
    """The albums step runs after the tag; its failure reports failed, once."""
    proc, bridge, calls = apply("1\n3\n", albums_fail="1")
    assert proc.returncode == 2
    assert "the tag is set" in proc.stderr
    assert (
        "no valid photos-2024.tsv, tripphotos-2024.tsv and summary-2024.json"
        in proc.stderr
    )
    assert len(calls) == 3
    assert bridge == ["status 2024 failed"]
    assert "done apply" not in proc.stdout


def test_apply_reports_failed_when_occ_fails(apply, tmp_path):
    """An occ failure exits 2 and reports failed once, with no done line."""
    (tmp_path / "bin" / "podman").write_text("#!/bin/bash\nexit 1\n")
    proc, bridge, _ = apply("1\n")
    assert proc.returncode == 2
    assert bridge == ["status 2024 failed"]
    assert "done apply" not in proc.stdout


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


def test_apply_reports_an_empty_selection_as_failed(apply):
    """An empty select file stops with the command's message and status failed."""
    proc, bridge, _ = apply("")
    assert proc.returncode == 2
    assert "no file ids on stdin" in proc.stderr
    assert bridge == ["status 2024 failed"]


COLUMNS = (REPO / "test" / "golden" / "photo_columns.txt").read_text().split()
PODMAN_BRIDGE = """#!/bin/bash
if [[ $6 == php ]]; then
	case $9 in datadirectory) echo "$DATADIR" ;; instanceid) echo abc123 ;; esac
	exit 0
fi
[[ -z ${FAIL_MV:-} || $8 != *"mv -f"* ]] || exit 1
shift 5
exec "$@"
"""


SUMMARY = json.dumps({"year": 2024, "trips": [{"start": "2024-06-01"}]})
TABLE = "\t".join(COLUMNS) + "\n1\t0\t-1\t0\t\t\t0.5\tkept\tfavorite kept\n"
TRIPS = "\t".join(COLUMNS) + "\n5\t0\t0\t0\t\t\t0.7\texploit\ttop of the trip\n"
FILES = ["photos-2024.tsv", "summary-2024.json", "tripphotos-2024.tsv"]


@pytest.fixture
def photos(tmp_path):
    """Return a function that runs the photos verb with a local stand-in podman."""
    _executable(tmp_path / "podman", PODMAN_BRIDGE)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    target = tmp_path / "data" / "appdata_abc123" / "rueckschau"

    def _photos(text, summary=SUMMARY, year="2024", mkfile=True, link=None, fail_mv="",
                trips=TRIPS):  # fmt: skip
        env["FAIL_MV"] = fail_mv
        tsv, json_file = tmp_path / "photos.tsv", tmp_path / "summary.json"
        trip_tsv = tmp_path / "trips.tsv"
        if mkfile:
            tsv.write_text(text)
            json_file.write_text(summary)
            trip_tsv.write_text(trips)
        cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), "photos", year,
               str(link or tsv), str(json_file), str(trip_tsv)]  # fmt: skip
        proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
        return proc, target

    return _photos


def test_photos_verb_writes_the_three_files(photos):
    """The two tables and the summary land together, no temp file stays."""
    proc, target = photos(TABLE)
    assert proc.returncode == 0, proc.stderr
    assert (target / "photos-2024.tsv").read_text() == TABLE
    assert (target / "summary-2024.json").read_text() == SUMMARY
    assert (target / "tripphotos-2024.tsv").read_text() == TRIPS
    assert sorted(p.name for p in target.iterdir()) == FILES


HEADER = "\t".join(COLUMNS) + "\n"


@pytest.mark.parametrize(
    ("text", "summary", "year", "message"),
    [
        ("", SUMMARY, "2024", "missing or empty"),
        (TABLE, "", "2024", "missing or empty"),
        ("fileid\tslot\n1\tkept\n", SUMMARY, "2024", "wrong header"),
        ("\t".join(COLUMNS[::-1]) + "\n", SUMMARY, "2024", "wrong header"),
        (HEADER + "x" * 4194304, SUMMARY, "2024", "too large"),
        (TABLE, '{"trips": [], "x": "' + "x" * 1048576 + '"}', "2024", "too large"),
        (TABLE, "not json", "2024", "not a summary"),
        (TABLE, '{"year": 2024}', "2024", "not a summary"),
        (TABLE, '{"trips": {"a": 1}}', "2024", "not a summary"),
        (TABLE, "[]", "2024", "not a summary"),
        (TABLE, SUMMARY, "../x", "bad year"),
        (TABLE, SUMMARY, "evaluate", "bad year"),
    ],
)
def test_photos_verb_refuses_bad_input(photos, text, summary, year, message):
    """A bad table or summary or a bad year writes nothing."""
    proc, target = photos(text, summary, year)
    assert proc.returncode == 2
    assert message in proc.stderr
    assert not target.exists()


def test_photos_verb_keeps_the_old_files_when_one_file_is_bad(photos):
    """A bad summary is refused and the old files stay."""
    assert photos(TABLE)[0].returncode == 0
    proc, target = photos(HEADER + "2\t0\t-1\t0\t\t\t0.5\tkept\tr\n", "not json")
    assert proc.returncode == 2
    assert (target / "photos-2024.tsv").read_text() == TABLE
    assert (target / "summary-2024.json").read_text() == SUMMARY
    assert sorted(p.name for p in target.iterdir()) == FILES


@pytest.mark.parametrize(
    ("trips", "message"),
    [("", "missing or empty"),
     ("fileid\tslot\n5\texploit\n", "wrong header"),
     (HEADER + "x" * 4194304, "too large")],
)  # fmt: skip
def test_photos_verb_refuses_a_bad_trip_table(photos, trips, message):
    """A bad table of the trips collection is refused and the old files stay."""
    assert photos(TABLE)[0].returncode == 0
    proc, target = photos(HEADER + "2\t0\t-1\t0\t\t\t0.5\tkept\tr\n", trips=trips)
    assert proc.returncode == 2
    assert message in proc.stderr
    assert (target / "photos-2024.tsv").read_text() == TABLE
    assert (target / "tripphotos-2024.tsv").read_text() == TRIPS
    assert sorted(p.name for p in target.iterdir()) == FILES


def test_photos_verb_leaves_no_temp_file_when_the_move_fails(photos):
    """A failed move exits 2, removes the temp files and keeps the old files."""
    assert photos(TABLE)[0].returncode == 0
    proc, target = photos(HEADER + "2\t0\t-1\t0\t\t\t0.5\tkept\tr\n", fail_mv="1")
    assert proc.returncode == 2
    assert "cannot replace the files" in proc.stderr
    assert (target / "photos-2024.tsv").read_text() == TABLE
    assert sorted(p.name for p in target.iterdir()) == FILES


def test_photos_verb_refuses_a_missing_file(photos):
    """A path that does not exist writes nothing."""
    proc, target = photos("", mkfile=False)
    assert proc.returncode == 2
    assert not target.exists()


def test_photos_verb_measures_the_target_of_a_symlink(photos, tmp_path):
    """A symlink to a file over the cap is refused like the file itself."""
    big = tmp_path / "big.tsv"
    big.write_text(HEADER + "x" * 4194304)
    link = tmp_path / "link.tsv"
    link.symlink_to(big)
    proc, _ = photos(TABLE, link=link)
    assert proc.returncode == 2
    assert "too large" in proc.stderr


def test_photo_columns_match_the_golden_file():
    """The bridge script, the PHP class and the test list use the engine's header."""
    golden = (REPO / "test" / "golden" / "photo_columns.txt").read_text().rstrip("\n")
    script = (REPO / "host" / "rueckschau-bridge.sh").read_text()
    header = re.search(r"photos_header=\$'([^']*)'", script).group(1)
    assert header.replace("\\t", "\t") == golden
    php = (REPO / "app/rueckschau/lib/Service/Bridge.php").read_text()
    const = re.search(r"PHOTO_COLUMNS = \[([^\]]*)\]", php).group(1)
    assert "\t".join(re.findall(r"'([^']*)'", const)) == golden
    assert "\t".join(COLUMNS) == golden


COPY_COLUMNS = (REPO / "test" / "golden" / "copies_columns.txt").read_text().split()
COPY_HEADER = "\t".join(COPY_COLUMNS) + "\n"
COPIES = COPY_HEADER + "1\t1\t1\t1.0\t800\t600\n1\t2\t0\t0.99\t400\t300\n"


@pytest.fixture
def copies(tmp_path):
    """Return a function that runs the copies verb with a local stand-in podman."""
    _executable(tmp_path / "podman", PODMAN_BRIDGE)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    target = tmp_path / "data" / "appdata_abc123" / "rueckschau"

    def _copies(text, year="2024", mkfile=True, link=None, fail_mv=""):
        env["FAIL_MV"] = fail_mv
        tsv = tmp_path / "copies.tsv"
        if mkfile:
            tsv.write_text(text)
        cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), "copies", year,
               str(link or tsv)]  # fmt: skip
        proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
        return proc, target

    return _copies


def test_copies_verb_writes_the_file(copies):
    """The table lands under its year, no temp file stays."""
    proc, target = copies(COPIES)
    assert proc.returncode == 0, proc.stderr
    assert (target / "copies-2024.tsv").read_text() == COPIES
    assert [p.name for p in target.iterdir()] == ["copies-2024.tsv"]


@pytest.mark.parametrize(
    ("text", "year", "message"),
    [
        ("", "2024", "missing or empty"),
        ("group\tfileid\n1\t1\n", "2024", "wrong header"),
        ("\t".join(COPY_COLUMNS[::-1]) + "\n", "2024", "wrong header"),
        (COPY_HEADER + "x" * 4194304, "2024", "too large"),
        (COPIES, "../x", "bad year"),
        (COPIES, "evaluate", "bad year"),
    ],
)
def test_copies_verb_refuses_bad_input(copies, text, year, message):
    """A bad table or a bad year writes nothing."""
    proc, target = copies(text, year)
    assert proc.returncode == 2
    assert message in proc.stderr
    assert not target.exists()


def test_copies_verb_refuses_a_missing_file(copies):
    """A path that does not exist writes nothing."""
    proc, target = copies("", mkfile=False)
    assert proc.returncode == 2
    assert not target.exists()


def test_copies_verb_leaves_no_temp_file_when_the_move_fails(copies):
    """A failed move exits 2, removes the temp file and keeps the old file."""
    assert copies(COPIES)[0].returncode == 0
    proc, target = copies(COPY_HEADER + "5\t5\t1\t1.0\t8\t6\n", fail_mv="1")
    assert proc.returncode == 2
    assert "cannot replace the copies file" in proc.stderr
    assert (target / "copies-2024.tsv").read_text() == COPIES
    assert [p.name for p in target.iterdir()] == ["copies-2024.tsv"]


def test_copies_verb_measures_the_target_of_a_symlink(copies, tmp_path):
    """A symlink to a file over the cap is refused like the file itself."""
    big = tmp_path / "big.tsv"
    big.write_text(COPY_HEADER + "x" * 4194304)
    link = tmp_path / "link.tsv"
    link.symlink_to(big)
    proc, _ = copies(COPIES, link=link)
    assert proc.returncode == 2
    assert "too large" in proc.stderr


@pytest.mark.parametrize(("verb", "name"), [("trips", "2024"), ("report", "moment")])
def test_text_verbs_refuse_a_large_file(tmp_path, verb, name):
    """The trips and report verbs refuse a file over 1 MiB and write nothing."""
    _executable(tmp_path / "podman", PODMAN_BRIDGE)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    big = tmp_path / "big.txt"
    big.write_text("x" * 1048577)
    cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), verb, name, str(big)]
    proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
    assert proc.returncode == 2
    assert "too large" in proc.stderr
    assert not (tmp_path / "data").exists()


def test_copy_columns_match_the_golden_file():
    """The bridge script, the PHP class and the test list use the engine's header."""
    golden = "\t".join(COPY_COLUMNS)
    script = (REPO / "host" / "rueckschau-bridge.sh").read_text()
    header = re.search(r"copies_header=\$'([^']*)'", script).group(1)
    assert header.replace("\\t", "\t") == golden
    php = (REPO / "app/rueckschau/lib/Service/Bridge.php").read_text()
    const = re.search(r"COPY_COLUMNS = \[([^\]]*)\]", php).group(1)
    assert "\t".join(re.findall(r"'([^']*)'", const)) == golden
    assert COPY_COLUMNS == ["group", "fileid", "keeper", "cos", "w", "h"]


def _feed(run, users="anna\nbob\n", **extra):
    state = run.state
    (state / "params.yaml").write_text("years: [2024]\n")
    return run("feed", "feed", FEED_USERS=users, **extra)


def test_feed_runs_each_user_in_an_own_state(run):
    """Each user gets a scopes file and an export; one index; then each feed."""
    file = '{"scopes":[],"book_years":[2022,2023]}'
    proc, calls, state = _feed(run, USER_FILE=file)
    assert proc.returncode == 0, proc.stderr
    for uid in ("anna", "bob"):
        home = state / "users" / uid
        assert (home / "scopes.yaml").read_text() == file + "\n"
        assert (home / "params.yaml").read_text() == "years: [2024]\n"
        assert (home / "export" / "manifest.tsv").read_text() == "1\tx\n2\tx\n"
    exports = [c for c in run.podman_calls() if c.startswith("exec -i")]
    assert [re.findall(r"-v (uid=\S+|shares=\S+)", c) for c in exports] == [
        ["uid=anna", "shares=1"], ["uid=bob", "shares=1"],
    ]  # fmt: skip
    verbs = [a[a.index("img") + 1 :] for a in _engine_calls(run)]
    assert [v[0] for v in verbs] == ["index", *["evaluate", "feed"] * 2]
    assert verbs[0][1:3] == ["--all-years", "--deadline"]
    union = state / "union"
    assert f"{union}:/state:Z" in _engine_calls(run)[0]
    assert (union / "export" / "manifest.tsv").read_text() == "1\tx\n2\tx\n"
    assert (union / "params.yaml").read_text() == "years: [2024]\n"
    for uid, call in zip(("anna", "bob"), _engine_calls(run)[1::2], strict=True):
        assert f"{state}/users/{uid}:/state:Z" in call
    assert all(f"{state}/index:/index:Z" in call for call in _engine_calls(run))
    users = [c for c in run.podman_calls() if "rueckschau:user " in c]
    assert [c.split()[-2:] for c in users] == [["--", "anna"], ["--", "bob"]]
    feed = [f"feed {u} {state}/users/{u}/feed/results.json "
            f"{state}/users/{u}/feed/photos.tsv" for u in ("anna", "bob")]  # fmt: skip
    assert calls == ["status feed running", *feed, "status feed done 2 users in 0 min"]


def test_the_index_gets_the_rest_of_the_budget(run):
    """One index call gets the budget that the exports left."""
    _feed(run, RUECKSCHAU_FEED_BUDGET="1000", EXPORT_SLEEP="1")
    deadlines = [int(a[a.index("--deadline") + 1]) for a in _engine_calls(run)
                 if "--deadline" in a]  # fmt: skip
    assert len(deadlines) == 1
    assert 990 <= deadlines[0] <= 998


def test_spent_budget_waits_with_the_backtest(run):
    """After the budget the index gets 60 s and the backtest waits a night."""
    proc, calls, _ = _feed(
        run, users="anna\n", USER_FILE='{"book_years":[2022,2023]}',
        RUECKSCHAU_FEED_BUDGET="0",
    )  # fmt: skip
    assert proc.returncode == 0, proc.stderr
    verbs = [a[a.index("img") + 1 :] for a in _engine_calls(run)]
    assert [v[0] for v in verbs] == ["index", "feed"]
    assert verbs[0][3] == "60"
    assert "the backtest of anna waits for the next night" in proc.stdout
    assert calls[-1] == "status feed done 1 user in 0 min"


@pytest.mark.parametrize(
    ("extra", "step"),
    [({"USER_FAIL": "anna"}, "no export"), ({"export_rc": 1}, "no engine")],
)
def test_failed_settings_or_export_fail_the_user(run, extra, step):
    """A user whose settings or export fail gets no index and no feed."""
    proc, calls, state = _feed(run, users="anna\n", **extra)
    assert proc.returncode == 0, proc.stderr
    assert "the feed of anna failed" in proc.stderr
    assert not _engine_calls(run)
    assert calls == [
        "status feed running",
        "status feed done 0 users in 0 min, failed: anna",
    ]
    exports = [c for c in run.podman_calls() if c.startswith("exec -i")]
    assert len(exports) == (0 if step == "no export" else 1)
    assert not (state / "users" / "anna" / "export" / "manifest.tsv").exists()


def test_user_without_photos_is_done(run):
    """A user with an empty export gets no engine run and no failure."""
    proc, calls, _ = _feed(run, users="anna\n", EXPORT_EMPTY="1")
    assert proc.returncode == 0, proc.stderr
    assert "anna has no photos" in proc.stdout
    assert not _engine_calls(run)
    assert calls == ["status feed running", "status feed done 1 user in 0 min"]


def test_users_without_the_feed_lose_their_state(run):
    """The run deletes the state of each user who is no longer in the list."""
    for uid in ("gone", ".gone"):
        old = run.state / "users" / uid / "export"
        old.mkdir(parents=True)
        (old / "manifest.tsv").write_text("1\tx\n")
    proc, _, state = _feed(run, users="anna\n")
    assert proc.returncode == 0, proc.stderr
    assert sorted(p.name for p in (state / "users").iterdir()) == ["anna"]


def test_failed_user_keeps_the_others(run):
    """A user whose run fails is named in the status; the others go on."""
    proc, calls, _ = _feed(run, users="anna\nbob\ncarl\n", FEED_FAIL="bob")
    assert proc.returncode == 0, proc.stderr
    assert "the feed of bob failed" in proc.stderr
    assert [c.split()[1] for c in calls if c.startswith("feed ")] == ["anna", "carl"]
    assert calls[-1] == "status feed done 2 users in 0 min, failed: bob"


def test_refused_feed_files_fail_the_user(run):
    """A user whose feed files the bridge refuses is named in the status."""
    proc, calls, _ = _feed(run, users="anna\nbob\n", FEED_RC="2")
    assert proc.returncode == 0, proc.stderr
    assert "the feed of anna failed" in proc.stderr
    assert calls[-1] == "status feed done 0 users in 0 min, failed: anna bob"


def test_failed_index_keeps_the_feeds(run):
    """A failed shared index is named in the status; each feed still runs."""
    proc, calls, _ = _feed(run, FEED_FAIL="union")
    assert proc.returncode == 0, proc.stderr
    assert "the index of the users failed" in proc.stderr
    verbs = [a[a.index("img") + 1] for a in _engine_calls(run)]
    assert verbs == ["index", "feed", "feed"]
    assert [c.split()[1] for c in calls if c.startswith("feed ")] == ["anna", "bob"]
    assert calls[-1] == "status feed done 2 users in 0 min, failed: index"


@pytest.mark.parametrize("uid", ["..", ".", "a b", "a/b", "-"])
def test_bad_user_id_is_skipped(run, uid):
    """A user id outside the rule gets no state directory and no engine call."""
    proc, calls, state = _feed(run, users=f"{uid}\nanna\n")
    assert proc.returncode == 0, proc.stderr
    if uid == "-":
        assert calls[-1] == "status feed done 2 users in 0 min"
        return
    assert calls[-1] == "status feed done 1 user in 0 min, failed: bad-id"
    assert sorted(p.name for p in (state / "users").iterdir()) == ["anna"]


def test_no_users_is_done(run):
    """Without users the feed run reports done with 0 users."""
    proc, calls, _ = _feed(run, users="")
    assert proc.returncode == 0, proc.stderr
    assert calls == ["status feed running", "status feed done 0 users in 0 min"]
    assert not _engine_calls(run)


def test_user_list_failure_fails_the_run(run):
    """When occ cannot list the users, the run fails."""
    proc, calls, _ = _feed(run, USERS_RC="1")
    assert proc.returncode == 2
    assert "cannot list the users of the feed" in proc.stderr
    assert calls == ["status feed running", "status feed failed"]


def test_feed_needs_params(run):
    """Without params.yaml in the state the feed run stops."""
    proc, _, state = run("feed", "feed", FEED_USERS="anna\n")
    assert proc.returncode == 2
    assert f"{state}/params.yaml is missing" in proc.stderr


def test_backtest_runs_on_a_change_or_after_a_week(run):
    """The backtest of a user runs when the years change or after a week."""
    years = '{"book_years":[2022,2023,2024]}'
    _feed(run, users="anna\n", USER_FILE=years)
    _feed(run, users="anna\n", USER_FILE=years)
    verbs = [a[a.index("img") + 1] for a in _engine_calls(run)]
    assert verbs == ["index", "evaluate", "feed", "index", "feed"]
    last = run.state / "users" / "anna" / "evaluate" / "years.json"
    os.utime(last, (time.time() - 8 * 86400,) * 2)
    _feed(run, users="anna\n", USER_FILE=years)
    _feed(run, users="anna\n", USER_FILE='{"book_years":[2023,2024]}')
    assisted = '{"book_years":[2023,2024],"assisted_years":[2024]}'
    _feed(run, users="anna\n", USER_FILE=assisted)
    verbs = [a[a.index("img") + 1] for a in _engine_calls(run)]
    assert verbs[5:] == ["index", "evaluate", "feed"] * 3


def test_new_scopes_keep_the_verdict(run):
    """A change of the scopes alone keeps the verdict, also without budget."""
    _feed(run, users="anna\n", USER_FILE='{"book_years":[2022,2023]}')
    proc, _, state = _feed(
        run, users="anna\n", RUECKSCHAU_FEED_BUDGET="0",
        USER_FILE='{"scopes":[],"book_years":[2022,2023]}',
    )  # fmt: skip
    assert proc.returncode == 0, proc.stderr
    assert (state / "users" / "anna" / "evaluate").is_dir()
    verbs = [a[a.index("img") + 1] for a in _engine_calls(run)]
    assert verbs == ["index", "evaluate", "feed", "index", "feed"]


@pytest.mark.parametrize(
    "file",
    ["{}", '{"book_years":[]}', '{"scopes":[{"name":"book_years"}]}'],
)
def test_no_book_years_drop_the_backtest(run, file):
    """A user without book years gets no backtest; an old one goes away."""
    _feed(run, users="anna\n", USER_FILE='{"book_years":[2022,2023,2024]}')
    assert (run.state / "users" / "anna" / "evaluate").is_dir()
    _feed(run, users="anna\n", USER_FILE=file)
    assert not (run.state / "users" / "anna" / "evaluate").exists()
    verbs = [a[a.index("img") + 1] for a in _engine_calls(run)]
    assert verbs == ["index", "evaluate", "feed", "index", "feed"]


def test_failed_backtest_keeps_the_feed(run):
    """A backtest that fails leaves no verdict, and the feed still runs."""
    proc, calls, state = _feed(
        run, users="anna\n", USER_FILE='{"book_years":[2024]}', EVAL_RC="2"
    )
    assert proc.returncode == 0, proc.stderr
    assert "no taste for anna" in proc.stderr
    assert not (state / "users" / "anna" / "evaluate").exists()
    assert calls[-1] == "status feed done 1 user in 0 min"


@pytest.mark.parametrize(
    ("target", "name"),
    [
        ("feed", "status-feed.json"),
        ("2024", "status.json"),
        ("evaluate", "status.json"),
    ],
)
def test_the_feed_has_its_own_status_file(tmp_path, target, name):
    """The feed writes status-feed.json, so it keeps the status of a year run."""
    _executable(tmp_path / "podman", PODMAN_BRIDGE)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), "status", target, "done"]
    proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
    assert proc.returncode == 0, proc.stderr
    folder = tmp_path / "data" / "appdata_abc123" / "rueckschau"
    assert [p.name for p in folder.iterdir()] == [name]
    assert json.loads((folder / name).read_text())["target"] == target


FEED_HEADER = (
    "\t".join((REPO / "test" / "golden" / "feed_columns.txt").read_text().split())
    + "\n"
)
FEED_JSON = '{"results": []}'


@pytest.fixture
def feed_verb(tmp_path):
    """Return a function that runs the feed verb with a local stand-in podman."""
    _executable(tmp_path / "podman", PODMAN_BRIDGE)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    users = tmp_path / "data" / "appdata_abc123" / "rueckschau" / "users"

    def _feed_verb(text=FEED_HEADER, summary=FEED_JSON, uid="anna", fail_mv=""):
        env["FAIL_MV"] = fail_mv
        tsv, json_file = tmp_path / "photos.tsv", tmp_path / "results.json"
        tsv.write_text(text)
        json_file.write_text(summary)
        cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), "feed", uid,
               str(json_file), str(tsv)]  # fmt: skip
        proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
        return proc, users

    return _feed_verb


def test_feed_verb_writes_the_files_of_the_user(feed_verb):
    """Both files land in the directory of the user, no temp file stays."""
    text = FEED_HEADER + "year:2024\tpicks\t1\t5\t0.5\t0\n"
    proc, users = feed_verb(text)
    assert proc.returncode == 0, proc.stderr
    assert (users / "anna" / "photos.tsv").read_text() == text
    assert (users / "anna" / "results.json").read_text() == FEED_JSON
    assert sorted(p.name for p in (users / "anna").iterdir()) == [
        "photos.tsv", "results.json",
    ]  # fmt: skip


@pytest.mark.parametrize(
    ("text", "summary", "uid", "message"),
    [
        (FEED_HEADER, FEED_JSON, "..", "bad user id"),
        (FEED_HEADER, FEED_JSON, "a/b", "bad user id"),
        (FEED_HEADER, FEED_JSON, "", "bad user id"),
        (FEED_HEADER, '{"results": {}}', "anna", "not a feed with a results list"),
        (FEED_HEADER, "[]", "anna", "not a feed with a results list"),
        (FEED_HEADER, "", "anna", "missing or empty"),
        ("", FEED_JSON, "anna", "missing or empty"),
        ("result\tview\n", FEED_JSON, "anna", "wrong header"),
        (FEED_HEADER + "x" * 67108864, FEED_JSON, "anna", "too large"),
    ],
)
def test_feed_verb_refuses_bad_input(feed_verb, text, summary, uid, message):
    """A bad user id or a bad file writes nothing."""
    proc, users = feed_verb(text, summary, uid)
    assert proc.returncode == 2
    assert message in proc.stderr
    assert not users.exists()


def test_feed_verb_keeps_the_old_files_when_the_move_fails(feed_verb):
    """A failed move exits 2, removes the temp files and keeps the old files."""
    assert feed_verb()[0].returncode == 0
    proc, users = feed_verb(FEED_HEADER + "a:1\tbest\t1\t1\t0.1\n", fail_mv="1")
    assert proc.returncode == 2
    assert "cannot replace the files" in proc.stderr
    assert (users / "anna" / "photos.tsv").read_text() == FEED_HEADER
    assert sorted(p.name for p in (users / "anna").iterdir()) == [
        "photos.tsv", "results.json",
    ]  # fmt: skip


@pytest.mark.parametrize("target", ["evaluate", "feed"])
def test_apply_has_nothing_to_do_for_evaluate_and_feed(target, tmp_path):
    """Apply exits 0 for evaluate and feed, before it reads any variable."""
    cmd = [str(REPO / "host" / "rueckschau-apply.sh"), target]
    env = {"PATH": os.environ["PATH"], "HOME": str(tmp_path)}
    proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
    assert proc.returncode == 0, proc.stderr
    assert proc.stdout == f"rueckschau: {target} has nothing to apply\n"
