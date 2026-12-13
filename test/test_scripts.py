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

PODMAN = """#!/bin/bash
echo "$*" >>"$CALLS"
if [[ $1 == stop ]]; then
	[[ -f $CALLS.pid ]] || exit 1
	[[ -f $CALLS.stopped ]] || kill "$(cat "$CALLS.pid")"
	touch "$CALLS.stopped"; exit 0
fi
if [[ $1 == exec && $2 == -u ]]; then echo abc123; exit 0; fi
if [[ $1 == exec ]]; then
	cat >"$CALLS.sql"; printf '1\\tx\\n2\\tx\\n'; exit "$EXPORT_RC"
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
        '[[ $1 != summary ]] || exit "$SUMMARY_RC"\n',
    )
    (bin_dir / "rueckschau-export.sql").write_text("SELECT 1;\n")
    _executable(bin_dir / "podman", PODMAN)
    calls_log = tmp_path / "podman.log"

    def _env(engine, export_rc=0, trips_rc=0, photos_rc=0, summary_rc=0):
        return {**os.environ, "RUECKSCHAU_IMAGE": "img", "RUECKSCHAU_USER": "admin",
               "RUECKSCHAU_STATE": str(state), "RUECKSCHAU_DATA": str(tmp_path),
               "RUECKSCHAU_PODMAN": str(bin_dir / "podman"), "STATE": str(state),
               "ENGINE": engine, "EXPORT_RC": str(export_rc),
               "TRIPS_RC": str(trips_rc), "PHOTOS_RC": str(photos_rc),
               "SUMMARY_RC": str(summary_rc),
               "CALLS": str(calls_log)}  # fmt: skip

    def _bridge_calls():
        return log.read_text().splitlines() if log.exists() else []

    def _run(target, engine, export_rc=0, trips_rc=0, photos_rc=0, summary_rc=0):
        env = _env(engine, export_rc, trips_rc, photos_rc, summary_rc)
        proc = subprocess.run([str(bin_dir / "rueckschau-run.sh"), target], env=env,
                              capture_output=True, text=True, check=False)  # fmt: skip
        return proc, _bridge_calls(), state

    _run.bridge_calls = _bridge_calls
    _run.start = lambda target, engine: subprocess.Popen(
        [str(bin_dir / "rueckschau-run.sh"), target], env=_env(engine),
        stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)  # fmt: skip

    _run.podman_calls = lambda: (
        calls_log.read_text().splitlines() if calls_log.exists() else []
    )
    return _run


def test_year_reports_running_then_ranked(run):
    """A year run reports running, the trips, the photos, the summary, then ranked."""
    proc, calls, state = run("2024", "year")
    assert proc.returncode == 0, proc.stderr
    assert calls == ["status 2024 running",
                     f"trips 2024 {state}/select/2024.trips.txt",
                     f"photos 2024 {state}/select/2024.photos.tsv",
                     f"summary 2024 {state}/select/2024.json",
                     "status 2024 ranked 3 suggestions"]  # fmt: skip


@pytest.mark.parametrize("target", ["2024", "evaluate"])
def test_engine_call_is_locked_down(run, tmp_path, target):
    """The engine runs without network, rights and writable root; target is last."""
    proc, _, state = run(target, "year" if target == "2024" else "evaluate")
    assert proc.returncode == 0, proc.stderr
    (engine,) = [c for c in run.podman_calls() if "--read-only --tmpfs" in c]
    args = engine.split()
    assert re.fullmatch(rf"rueckschau-{target}-\d+", args.pop(2))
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


def test_failed_photos_report_keeps_the_run(run):
    """A bridge that cannot take the photos table leaves the run ranked."""
    proc, calls, _ = run("2024", "year", photos_rc=2)
    assert proc.returncode == 0, proc.stderr
    assert calls[-1] == "status 2024 ranked 3 suggestions"
    assert "cannot report the photos" in proc.stderr


def test_failed_summary_report_keeps_the_run(run):
    """A bridge that cannot take the summary file leaves the run ranked."""
    proc, calls, _ = run("2024", "year", summary_rc=2)
    assert proc.returncode == 0, proc.stderr
    assert calls[-1] == "status 2024 ranked 3 suggestions"
    assert "cannot report the summary" in proc.stderr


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
echo "$*" >>"$CALLS"
if [[ $7 == rueckschau:albums ]]; then
	[[ $1 == exec && $2 == -u && $3 == www-data && $5 == php ]] || exit 1
	[[ $6 == /var/www/html/occ && $7 == rueckschau:albums ]] || exit 1
	[[ $8 == admin && $9 =~ ^[0-9]{4}$ && $# == 9 ]] || exit 2
	[[ -z ${ALBUMS_FAIL:-} ]] || { echo "no valid photos and summary files"; exit 2; }
	echo "3 albums, 5 added, 0 removed, 1 skipped"
	exit 0
fi
[[ $1 == exec && $2 == -i && $3 == -u && $4 == www-data && $6 == php ]] || exit 1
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

    def _run(selected, user="admin", albums_fail=""):
        (state / "select" / "2024.txt").write_text(selected)
        env = {**os.environ, "RUECKSCHAU_STATE": str(state), "CALLS": str(calls),
               "RUECKSCHAU_PODMAN": str(bin_dir / "podman"),
               "ALBUMS_FAIL": albums_fail}  # fmt: skip
        if user:
            env["RUECKSCHAU_USER"] = user
        proc = subprocess.run([str(bin_dir / "rueckschau-apply.sh"), "2024"], env=env,
                              capture_output=True, text=True, check=False)  # fmt: skip
        lines = lambda p: p.read_text().splitlines() if p.exists() else []  # noqa: E731
        return proc, lines(log), lines(calls)

    return _run


def test_apply_makes_one_occ_call_and_counts_not_changed(apply):
    """The whole set goes to one occ call; a skipped id is counted, not fatal."""
    proc, bridge, calls = apply("2\n3\n")
    assert proc.returncode == 0, proc.stderr
    occ = "nextcloud-app php /var/www/html/occ"
    assert calls == [
        f"exec -i -u www-data {occ} rueckschau:apply admin rueckschau-2024",
        f"exec -u www-data {occ} rueckschau:albums admin 2024",
    ]
    summary = (
        "1 added, 1 removed, 1 not changed, 2 suggestions, "
        "3 albums, 5 added, 0 removed, 1 skipped"
    )
    assert bridge == [f"status 2024 done {summary}"]
    assert proc.stdout.strip().endswith(f"done apply rueckschau-2024: {summary}")


def test_apply_without_skips_omits_not_changed(apply):
    """The summary names not changed only when some id was skipped."""
    proc, bridge, _ = apply("1\n3\n")
    assert proc.returncode == 0, proc.stderr
    summary = (
        "2 added, 1 removed, 2 suggestions, 3 albums, 5 added, 0 removed, 1 skipped"
    )
    assert bridge == [f"status 2024 done {summary}"]


@pytest.mark.parametrize(
    ("selected", "user", "message"),
    [("1\n9\n", "admin", "not in the manifest"),
     ("1\n\n3\n", "admin", "bad fileid"),
     ("1\n", "", "RUECKSCHAU_USER")],
)  # fmt: skip
def test_apply_stops_before_occ(apply, selected, user, message):
    """A bad id, an unknown id or a missing user exits 2 before the occ call."""
    proc, bridge, calls = apply(selected, user)
    assert proc.returncode == 2
    assert message in proc.stderr
    assert calls == []
    assert bridge == ["status 2024 failed"]


def test_failed_albums_keep_the_tag_and_report_failed(apply):
    """The albums step runs after the tag; its failure reports failed, once."""
    proc, bridge, calls = apply("1\n3\n", albums_fail="1")
    assert proc.returncode == 2
    assert "the tag is set" in proc.stderr
    assert "no valid photos and summary files" in proc.stderr
    assert len(calls) == 2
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
shift 5
exec "$@"
"""


@pytest.fixture
def photos(tmp_path):
    """Return a function that runs the photos verb with a local stand-in podman."""
    _executable(tmp_path / "podman", PODMAN_BRIDGE)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    target = tmp_path / "data" / "appdata_abc123" / "rueckschau"

    def _photos(text, year="2024", mkfile=True):
        file = tmp_path / "photos.tsv"
        if mkfile:
            file.write_text(text)
        cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), "photos", year, str(file)]
        proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
        return proc, target

    return _photos


def test_photos_verb_writes_the_file(photos):
    """A table with the engine header lands as photos-<year>.tsv, no temp file stays."""
    text = "\t".join(COLUMNS) + "\n1\t0\t-1\t0\t\t\t0.5\tkept\tfavorite kept\n"
    proc, target = photos(text)
    assert proc.returncode == 0, proc.stderr
    path = target / "photos-2024.tsv"
    assert path.read_text() == text
    assert [p.name for p in target.iterdir()] == ["photos-2024.tsv"]


@pytest.mark.parametrize(
    ("text", "year", "message"),
    [
        ("", "2024", "missing or empty"),
        ("fileid\tslot\n1\tkept\n", "2024", "wrong header"),
        ("\t".join(COLUMNS[::-1]) + "\n", "2024", "wrong header"),
        ("\t".join(COLUMNS) + "\n" + "x" * 4194304, "2024", "too large"),
        ("\t".join(COLUMNS) + "\n", "../x", "bad year"),
        ("\t".join(COLUMNS) + "\n", "evaluate", "bad year"),
    ],
)
def test_photos_verb_refuses_bad_input(photos, text, year, message):
    """A wrong header, an empty or large file or a bad year writes nothing."""
    proc, target = photos(text, year)
    assert proc.returncode == 2
    assert message in proc.stderr
    assert not target.exists()


def test_photos_verb_refuses_a_missing_file(photos):
    """A path that does not exist writes nothing."""
    proc, target = photos("", mkfile=False)
    assert proc.returncode == 2
    assert not target.exists()


def test_photos_verb_measures_the_target_of_a_symlink(photos, tmp_path):
    """A symlink to a file over the cap is refused like the file itself."""
    big = tmp_path / "big.tsv"
    big.write_text("\t".join(COLUMNS) + "\n" + "x" * 4194304)
    link = tmp_path / "link.tsv"
    link.symlink_to(big)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), "photos", "2024", str(link)]
    proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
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


SUMMARY = json.dumps({"year": 2024, "trips": [{"start": "2024-06-01"}]})


@pytest.fixture
def summary(tmp_path):
    """Return a function that runs the summary verb with a local stand-in podman."""
    _executable(tmp_path / "podman", PODMAN_BRIDGE)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    target = tmp_path / "data" / "appdata_abc123" / "rueckschau"

    def _summary(text, year="2024", mkfile=True):
        file = tmp_path / "summary.json"
        if mkfile:
            file.write_text(text)
        cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), "summary", year, str(file)]
        proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
        return proc, target

    return _summary


def test_summary_verb_writes_the_file(summary):
    """A JSON with a trips list lands as summary-<year>.json, no temp file stays."""
    proc, target = summary(SUMMARY)
    assert proc.returncode == 0, proc.stderr
    assert (target / "summary-2024.json").read_text() == SUMMARY
    assert [p.name for p in target.iterdir()] == ["summary-2024.json"]


@pytest.mark.parametrize(
    ("text", "year", "message"),
    [
        ("", "2024", "missing or empty"),
        ("not json", "2024", "not a summary"),
        ('{"year": 2024}', "2024", "not a summary"),
        ('{"trips": {"a": 1}}', "2024", "not a summary"),
        ("[]", "2024", "not a summary"),
        ('{"trips": [], "x": "' + "x" * 1048576 + '"}', "2024", "too large"),
        (SUMMARY, "../x", "bad year"),
        (SUMMARY, "evaluate", "bad year"),
    ],
)
def test_summary_verb_refuses_bad_input(summary, text, year, message):
    """A bad or large file, a missing trips list or a bad year writes nothing."""
    proc, target = summary(text, year)
    assert proc.returncode == 2
    assert message in proc.stderr
    assert not target.exists()


def test_summary_verb_refuses_a_missing_file(summary):
    """A path that does not exist writes nothing."""
    proc, target = summary("", mkfile=False)
    assert proc.returncode == 2
    assert not target.exists()
