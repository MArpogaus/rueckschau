"""rueckschau-run.sh with a stand-in for podman that writes down its calls."""

import re
import subprocess

import pytest
from conftest import REPO

SCRIPT = REPO / "host" / "rueckschau-run.sh"
PODMAN = """#!/bin/bash
echo "$*" >>"$CALLS"
case "$*" in
*config:system:get*) echo abc123 ;;
*rueckschau:export*" -- empty") exit 3 ;;
*rueckschau:users*) printf '%s' "$USERS" ;;
unshare*)
	shift
	"$@"
	exit
	;;
esac
[[ -z $FAIL || "$*" != *$FAIL* ]]
"""


@pytest.fixture
def run(tmp_path):
    """Run the script and return its exit code, its calls and its errors."""
    podman, engine, calls = tmp_path / "podman", tmp_path / "engine", tmp_path / "calls"
    podman.write_text(PODMAN)
    podman.chmod(0o755)
    engine.mkdir()
    (engine / "config.yaml").touch()

    def _run(users="ada\nbob\n", fail="", **extra):
        env = {
            "PATH": "/usr/bin:/bin",
            "HOME": str(tmp_path),
            "RUECKSCHAU_IMAGE": "image",
            "RUECKSCHAU_PODMAN": str(podman),
            "RUECKSCHAU_ENGINE": str(engine),
            "CALLS": str(calls),
            "USERS": users,
            "FAIL": fail,
        }
        calls.unlink(missing_ok=True)
        done = subprocess.run(
            [str(SCRIPT)], env=env | extra, capture_output=True, text=True, check=False
        )
        lines = calls.read_text().splitlines() if calls.exists() else []
        return done.returncode, lines, done.stderr

    _run.engine, _run.home = engine, tmp_path
    return _run


def _steps(calls, user):
    """Return the step names of one user, in order."""
    steps = []
    for call in calls:
        if f"/rueckschau/{user}:/work" in call:
            steps.append(call.split(" image ")[1].split()[0])
        elif "occ rueckschau:" in call and call.endswith(f" -- {user}"):
            steps.append(call.split("rueckschau:")[1].split()[0])
    return steps


def test_each_user_goes_through_all_steps(run):
    code, calls, _ = run()
    assert code == 0
    steps = ["export", "extract", "fit", "rate", "import", "people"]
    assert _steps(calls, "ada") == _steps(calls, "bob") == steps
    assert calls[-1].endswith("occ rueckschau:faces")


def test_a_user_without_photos_is_no_error(run):
    code, calls, _ = run(users="empty\nbob\n")
    assert code == 0
    assert _steps(calls, "empty") == ["export"]
    assert _steps(calls, "bob")[-1] == "people"


def test_the_engine_has_no_network_and_sees_one_user(run):
    engine = [call for call in run()[1] if call.startswith("run ")]
    assert len(engine) == 8
    for call in engine:
        for option in (
            "--network=none",
            "--cap-drop=all",
            "--read-only",
            "--user=33:33",
            "--security-opt=no-new-privileges",
        ):
            assert option in call.split()
        folders = re.findall(r"/rueckschau/(\w+)(\S*):/work(\S*)", call)
        assert len({user for user, _, _ in folders}) == 1
        inputs = {"/previews:ro", "/photos.tsv:ro", "/named.tsv:ro"}
        assert {name for _, _, name in folders} == {""} | inputs


def test_a_taste_that_wins_goes_into_the_grades(run):
    work = run.home / "data/data/appdata_abc123/rueckschau/ada"
    work.mkdir(parents=True)
    (work / "taste.json").touch()
    rates = [call for call in run()[1] if " rate " in call]
    assert ["--taste" in call for call in rates] == [True, False]


@pytest.mark.parametrize("step", ["export", "extract", "fit", "rate"])
def test_a_failed_step_keeps_the_old_grades_and_the_other_users(run, step):
    code, calls, errors = run(fail=f"{step} ")
    assert code == 1
    assert "import" not in _steps(calls, "ada")
    assert _steps(calls, "bob")[0] == "export"
    assert "ada" in errors
    assert calls[-1].endswith("occ rueckschau:faces")


def test_the_grades_do_not_wait_for_the_faces(run):
    code, calls, _ = run(fail="people ")
    assert code == 1
    assert "import" in _steps(calls, "ada")


@pytest.mark.parametrize("user", ["../ada", "a b", "..", "a;b"])
def test_a_user_id_that_is_no_folder_name_is_skipped(run, user):
    code, calls, _ = run(users=f"{user}\nbob\n")
    assert code == 1
    assert not any(user in call for call in calls)
    assert _steps(calls, "bob")


def test_no_users_is_fine(run):
    assert run(users="")[0] == 0


def test_a_second_run_stops(run):
    held = ["flock", str(run.engine), "sleep", "20"]
    with subprocess.Popen(held) as other:
        free = ["flock", "-n", str(run.engine), "true"]
        while subprocess.run(free, check=False).returncode == 0:
            pass
        code, calls, errors = run()
        other.kill()
    assert (code, calls) == (2, [])
    assert "another run" in errors


def test_a_missing_config_stops(run):
    (run.engine / "config.yaml").unlink()
    code, calls, _ = run()
    assert (code, calls) == (2, [])
