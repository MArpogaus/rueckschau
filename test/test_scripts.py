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
		printf '%s\\n' "${USER_FILE-"{}"}"; exit 0 ;;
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
case $ENGINE in
block) echo $$ >"$CALLS.pid"; exec sleep 60 ;;
late) sleep 1; echo $$ >"$CALLS.pid"; exec sleep 60 ;;
link) ln -s /etc/hostname "$st/link"; exit 0 ;;
fifo) mkfifo "$st/fifo"; exit 0 ;;
esac
[[ -z ${FEED_FAIL-} || $st != */"$FEED_FAIL" ]] || exit 1
case ${*: -1} in
evaluate) mkdir -p "$st/evaluate"; exit "${EVAL_RC-0}" ;;
feed)
	mkdir -p "$st/feed"; echo '{"results": []}' >"$st/feed/results.json"
	printf 'result\\tview\\trank\\tfileid\\tscore\\tkeeper\\n' >"$st/feed/photos.tsv" ;;
esac
exit 0
"""


def _executable(path, body):
    path.write_text(body)
    path.chmod(path.stat().st_mode | stat.S_IXUSR)


@pytest.fixture
def run(tmp_path):
    """Return a function that runs a copy of rueckschau-run.sh with stand-ins.

    The state holds a params.yaml, and the user list holds ``anna`` unless
    ``FEED_USERS`` says otherwise.
    """
    bin_dir, state = tmp_path / "bin", tmp_path / "state"
    bin_dir.mkdir()
    state.mkdir()
    (state / "params.yaml").write_text("years: [2024]\n")
    shutil.copy(REPO / "host" / "rueckschau-run.sh", bin_dir / "rueckschau-run.sh")
    log = tmp_path / "bridge.log"
    _executable(
        bin_dir / "rueckschau-bridge.sh",
        f'#!/bin/bash\necho "$*" >>{log}\n[[ $1 != feed ]] || exit "${{FEED_RC:-0}}"\n',
    )
    (bin_dir / "rueckschau-export.sql").write_text("SELECT 1;\n")
    _executable(bin_dir / "podman", PODMAN)
    calls_log = tmp_path / "podman.log"

    def _env(engine, export_rc=0, contract=CONTRACT, extra=None):
        return {**os.environ, "RUECKSCHAU_IMAGE": "img",
               "RUECKSCHAU_STATE": str(state), "RUECKSCHAU_DATA": str(tmp_path),
               "RUECKSCHAU_PODMAN": str(bin_dir / "podman"), "STATE": str(state),
               "ENGINE": engine, "EXPORT_RC": str(export_rc), "CONTRACT": contract,
               "CALLS": str(calls_log), "FEED_USERS": "anna\n",
               **(extra or {})}  # fmt: skip

    def _bridge_calls():
        return log.read_text().splitlines() if log.exists() else []

    def _run(engine="feed", export_rc=0, contract=CONTRACT, args=(), **extra):
        env = _env(engine, export_rc, contract, extra)
        proc = subprocess.run([str(bin_dir / "rueckschau-run.sh"), *args], env=env,
                              capture_output=True, text=True, check=False,
                              timeout=60)  # fmt: skip
        return proc, _bridge_calls(), state

    _run.bridge_calls = _bridge_calls
    _run.state = state
    _run.start = lambda engine: subprocess.Popen(
        [str(bin_dir / "rueckschau-run.sh")], env=_env(engine),
        stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)  # fmt: skip

    _run.podman_calls = lambda: (
        calls_log.read_text().splitlines() if calls_log.exists() else []
    )
    return _run


FAILED = ["status running", "status failed"]


@pytest.mark.parametrize(
    ("contract", "shown"),
    [("2", "2"), ("", "none"), ("fail", "none"), (f"{CONTRACT}abc", "none")],
)
def test_other_contract_stops_before_the_export(run, contract, shown):
    """An image with another contract, or none, stops the run before the export."""
    proc, calls, _ = run(contract=contract)
    assert proc.returncode == 2
    assert (
        f"the image has the engine contract {shown}; this script needs {CONTRACT}: "
        f"use an image with contract {CONTRACT}, or the rueckschau release that fits "
        "the image" in proc.stderr
    )
    assert not any(c.startswith("exec") for c in run.podman_calls())
    assert calls == FAILED


def test_contract_answer_is_cut_while_it_is_written(run):
    """An endless contract answer fills no disk: the script keeps 16 bytes."""
    proc, calls, state = run("contract-flood")
    assert proc.returncode == 2
    assert "the image has the engine contract none;" in proc.stderr
    assert (state / "contract.txt").stat().st_size == 16
    assert calls == FAILED


def test_contract_call_is_locked_down(run):
    """The contract call runs without network, rights, writable root and mounts."""
    proc, _, _ = run()
    assert proc.returncode == 0, proc.stderr
    (call,) = [c.split() for c in run.podman_calls() if c.endswith(" contract")]
    assert re.fullmatch(r"rueckschau-contract-\d+", call.pop(2))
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


def test_engine_calls_are_locked_down(run, tmp_path):
    """Each engine call runs without network, rights and writable root; index first."""
    proc, _, state = run()
    assert proc.returncode == 0, proc.stderr
    calls = _engine_calls(run)
    verbs = [args[args.index("img") + 1 :] for args in calls]
    assert [verb[0] for verb in verbs] == ["index", "feed"]
    for args, verb, home in zip(calls, verbs, ["union", "users/anna"], strict=True):
        assert re.fullmatch(rf"rueckschau-{verb[0]}-\d+", args.pop(2))
        assert args == [
            "run", "--name", "--rm", "--cgroups=split", "--network=none",
            "--cap-drop=all", "--security-opt=no-new-privileges", "--read-only",
            "--pids-limit=512", "--tmpfs", "/tmp:size=256m", "-e",
            "OMP_NUM_THREADS=3", "-e", "HOME=/tmp",
            "-e", "PHOTOSIEVE_INDEX_DIR=/index", "-v", f"{state}/index:/index:Z",
            "-v", f"{tmp_path}/appdata_abc123/preview:/previews:ro",
            "-v", f"{state}/{home}:/state:Z",
            "-v", f"{state}/{home}/export:/state/export:ro", "img", *verb,
        ]  # fmt: skip


def _signal_during_engine(run, engine="block", sig=signal.SIGTERM, marker="--tmpfs"):
    started = time.monotonic()
    proc = run.start(engine)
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
    assert run.bridge_calls() == FAILED


def test_term_before_the_container_exists_still_stops_it(run):
    """A failing stop is retried until the container exists; the run ends at once."""
    started = time.monotonic()
    proc = _signal_during_engine(run, "late")
    assert proc.returncode == 143
    assert time.monotonic() - started < 10
    assert len([c for c in run.podman_calls() if c.startswith("stop -t 30")]) > 1


def test_export_feeds_the_sql_next_to_the_script_read_only(run, tmp_path):
    """The export pipes rueckschau-export.sql into a read-only psql, no image."""
    proc, _, _ = run()
    assert proc.returncode == 0, proc.stderr
    (export,) = [c for c in run.podman_calls() if c.startswith("exec -i -u postgres")]
    assert "PGOPTIONS=-c default_transaction_read_only=on" in export
    assert (tmp_path / "podman.log.sql").read_text() == "SELECT 1;\n"


def test_missing_export_sql_stops_before_podman(run, tmp_path):
    """Without rueckschau-export.sql next to the script the run exits 2 at once."""
    (tmp_path / "bin" / "rueckschau-export.sql").unlink()
    proc, calls, _ = run()
    assert proc.returncode == 2
    assert "rueckschau-export.sql is missing" in proc.stderr
    assert run.podman_calls() == []
    assert calls == []


@pytest.mark.parametrize("args", [("2024",), ("feed",), ("",)])
def test_an_argument_stops_before_podman(run, args):
    """The run takes no argument: one exits 2 before any podman call."""
    proc, calls, _ = run(args=args)
    assert proc.returncode == 2
    assert "usage: rueckschau-run.sh" in proc.stderr
    assert run.podman_calls() == []
    assert calls == []


def test_held_lock_reports_nothing(run, tmp_path):
    """A second run while the lock is held stops before it reports a status."""
    fd = os.open(tmp_path / "state", os.O_RDONLY)
    try:
        fcntl.flock(fd, fcntl.LOCK_EX)
        proc, calls, _ = run()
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
    proc, _, _ = run()
    assert "symlink" in proc.stderr
    assert victim.read_text() == "keep"


@pytest.mark.parametrize(("engine", "name"), [("link", "link"), ("fifo", "fifo")])
def test_special_file_from_the_engine_fails_the_run(run, engine, name):
    """A symlink or FIFO from the engine stops the run before a script reads it."""
    proc, calls, state = run(engine)
    assert proc.returncode == 2
    assert f"special file is in the state: {state}/union/{name}" in proc.stderr
    assert calls == FAILED


def test_export_follows_no_planted_link(run, tmp_path):
    """A planted export link stops the run before the manifest is written."""
    victim = tmp_path / "victim"
    victim.mkdir()
    (tmp_path / "state" / "users" / "anna").mkdir(parents=True)
    (tmp_path / "state" / "users" / "anna" / "export").symlink_to(victim)
    proc, calls, _ = run()
    assert proc.returncode == 2
    assert "symlink" in proc.stderr
    assert list(victim.iterdir()) == []
    assert calls == FAILED


@pytest.mark.parametrize(
    ("state", "detail"), [("done", "2 users in 1 min"), ("failed", "")]
)
def test_status_verb_writes_the_status_file(tmp_path, state, detail):
    """The status verb replaces status-feed.json with state, time and detail."""
    _executable(tmp_path / "podman", PODMAN_BRIDGE)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), "status", state, detail]
    proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
    assert proc.returncode == 0, proc.stderr
    folder = tmp_path / "data" / "appdata_abc123" / "rueckschau"
    assert [p.name for p in folder.iterdir()] == ["status-feed.json"]
    status = json.loads((folder / "status-feed.json").read_text())
    assert sorted(status) == ["detail", "state", "time"]
    assert (status["state"], status["detail"]) == (state, detail)


@pytest.mark.parametrize(
    "args", [("ranked",), ("feed", "done"), ("done", 'a"b'), ("done", "a\nb")]
)
def test_status_verb_refuses_bad_values(tmp_path, args):
    """A state other than running, done or failed, or a bad detail, writes nothing."""
    _executable(tmp_path / "podman", PODMAN_BRIDGE)
    env = {**os.environ, "RUECKSCHAU_PODMAN": str(tmp_path / "podman"),
           "DATADIR": str(tmp_path / "data")}  # fmt: skip
    cmd = [str(REPO / "host" / "rueckschau-bridge.sh"), "status", *args]
    proc = subprocess.run(cmd, env=env, capture_output=True, text=True, check=False)
    assert proc.returncode == 2
    assert not (tmp_path / "data").exists()


PODMAN_BRIDGE = """#!/bin/bash
if [[ $6 == php ]]; then
	case $9 in datadirectory) echo "$DATADIR" ;; instanceid) echo abc123 ;; esac
	exit 0
fi
[[ -z ${FAIL_MV:-} || $8 != *"mv -f"* ]] || exit 1
shift 5
exec "$@"
"""


def _feed(run, users="anna\nbob\n", **extra):
    return run(FEED_USERS=users, **extra)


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
    assert calls == ["status running", *feed, "status done 2 users in 0 min"]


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
    assert calls[-1] == "status done 1 user in 0 min"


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
        "status running",
        "status done 0 users in 0 min, failed: anna",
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
    assert calls == ["status running", "status done 1 user in 0 min"]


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
    assert calls[-1] == "status done 2 users in 0 min, failed: bob"


def test_refused_feed_files_fail_the_user(run):
    """A user whose feed files the bridge refuses is named in the status."""
    proc, calls, _ = _feed(run, users="anna\nbob\n", FEED_RC="2")
    assert proc.returncode == 0, proc.stderr
    assert "the feed of anna failed" in proc.stderr
    assert calls[-1] == "status done 0 users in 0 min, failed: anna bob"


def test_failed_index_keeps_the_feeds(run):
    """A failed shared index is named in the status; each feed still runs."""
    proc, calls, _ = _feed(run, FEED_FAIL="union")
    assert proc.returncode == 0, proc.stderr
    assert "the index of the users failed" in proc.stderr
    verbs = [a[a.index("img") + 1] for a in _engine_calls(run)]
    assert verbs == ["index", "feed", "feed"]
    assert [c.split()[1] for c in calls if c.startswith("feed ")] == ["anna", "bob"]
    assert calls[-1] == "status done 2 users in 0 min, failed: index"


@pytest.mark.parametrize("uid", ["..", ".", "a b", "a/b", "-"])
def test_bad_user_id_is_skipped(run, uid):
    """A user id outside the rule gets no state directory and no engine call."""
    proc, calls, state = _feed(run, users=f"{uid}\nanna\n")
    assert proc.returncode == 0, proc.stderr
    if uid == "-":
        assert calls[-1] == "status done 2 users in 0 min"
        return
    assert calls[-1] == "status done 1 user in 0 min, failed: bad-id"
    assert sorted(p.name for p in (state / "users").iterdir()) == ["anna"]


def test_no_users_is_done(run):
    """Without users the feed run reports done with 0 users."""
    proc, calls, _ = _feed(run, users="")
    assert proc.returncode == 0, proc.stderr
    assert calls == ["status running", "status done 0 users in 0 min"]
    assert not _engine_calls(run)


def test_user_list_failure_fails_the_run(run):
    """When occ cannot list the users, the run fails."""
    proc, calls, _ = _feed(run, USERS_RC="1")
    assert proc.returncode == 2
    assert "cannot list the users of the feed" in proc.stderr
    assert calls == ["status running", "status failed"]


def test_feed_needs_params(run):
    """Without params.yaml in the state the feed run stops."""
    (run.state / "params.yaml").unlink()
    proc, _, state = run()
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
    assert calls[-1] == "status done 1 user in 0 min"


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
