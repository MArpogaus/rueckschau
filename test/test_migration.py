"""The one-time move of the faces: each reason gives the right group."""

import base64
import json
import struct
import subprocess
import sys

import pytest
from conftest import REPO

OLD = """id\tfile_id\tx\ty\twidth\theight\tcluster_id\tthreshold
10\t1\t0.1\t0.1\t0.2\t0.2\t5\t0
11\t1\t0.6\t0.1\t0.2\t0.2\t6\t0
12\t2\t0.1\t0.1\t0.2\t0.2\t-1\t0.4
13\t3\t0.1\t0.1\t0.2\t0.2\t5\t0
"""
GROUPS = "id\ttitle\n5\tAnn\n6\tBob\n7\t\n"
HEAD = "id\tx\ty\twidth\theight\tyaw\tperson\tsource\tvote\tsure\tvector"
VECTOR = base64.b64encode(struct.pack("<512f", 0.5, *[0] * 511)).decode()


@pytest.fixture
def move(tmp_path):
    """Return a function that moves new faces and gives rows, doubts and counts."""

    def run(*faces):
        files = {"old": OLD, "groups": GROUPS, "new": "\n".join([HEAD, *faces]) + "\n"}
        for name, text in files.items():
            (tmp_path / name).write_text(text)
        paths = [tmp_path / name for name in ("old", "groups", "new", "out", "doubts")]
        script = REPO / "migration" / "faces.py"
        done = subprocess.run(
            [sys.executable, script, *paths], capture_output=True, text=True, check=True
        )
        rows = [line.split("\t") for line in paths[3].read_text().splitlines()]
        return rows, paths[4].read_text(), done.stdout

    return run


@pytest.mark.parametrize(
    ("face", "group", "old", "reason"),
    [
        ("1\t0.1\t0.1\t0.2\t0.2\t0\tAnn\tknown\tAnn\t0.9", "5", "10", "place"),
        ("4\t0.1\t0.1\t0.2\t0.2\t0\tBob\talike\tBob\t0.9", "6", "", "alike"),
        ("2\t0.1\t0.1\t0.2\t0.2\t0\tAnn\talike\tAnn\t0.9", "", "12", "removed"),
        ("4\t0.1\t0.1\t0.2\t0.2\t0\t\t\t\t", "", "", "open"),
    ],
)
def test_a_face_gets_the_group_of_its_reason(move, face, group, old, reason):
    rows, doubts, _ = move(f"{face}\t{VECTOR}")
    assert [rows[0][at] for at in (5, 6, 7)] == [group, old, reason]
    assert json.loads(rows[0][9])[:2] == [0.5, 0.0]
    assert doubts == ""


def test_a_face_keeps_its_person_against_the_vote(move):
    rows, doubts, _ = move(f"1\t0.1\t0.1\t0.2\t0.2\t0\tAnn\tknown\tBob\t0.8\t{VECTOR}")
    assert rows[0][5] == "5"
    assert doubts == "1\tAnn\tBob\t0.80\n"


@pytest.mark.parametrize("face", ["0.02\t0.2\t0", "0.2\t0.2\t70", "0.2\t0.2\t"])
def test_a_small_or_turned_new_face_stays_out(move, face):
    assert move(f"4\t0.1\t0.1\t{face}\t\t\t\t\t{VECTOR}")[0] == []


def test_the_counts_name_what_is_lost(move):
    _, _, text = move(f"1\t0.1\t0.1\t0.2\t0.2\t0\tAnn\tknown\tAnn\t0.9\t{VECTOR}")
    assert "old faces: 4, with a name: 3" in text
    assert "lost with a name: 2" in text
