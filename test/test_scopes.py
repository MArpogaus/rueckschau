"""The scope rules of the app against the cases that the engine shares.

test/golden/scopes.json is a copy of the same file of photosieve. Both
repositories check each case: a case marked ok passes, each other case
fails. Needs the php command; skips without it.
"""

import json
import shutil
import subprocess

import pytest
from conftest import REPO

pytestmark = pytest.mark.skipif(shutil.which("php") is None, reason="needs php")
RULES = REPO / "app" / "rueckschau" / "lib" / "Service" / "ScopeRules.php"
GOLDEN = json.loads((REPO / "test" / "golden" / "scopes.json").read_text())
RUNNER = """<?php
require $argv[1];
use OCA\\Rueckschau\\Service\\ScopeRules;
$input = json_decode(stream_get_contents(STDIN), true);
echo json_encode(match ($input['call']) {
    'check' => array_map(static fn ($c) => ScopeRules::check($c), $input['args']),
    'form' => array_map(static fn ($f) => ScopeRules::fromForm($f), $input['args']),
    'default' => ScopeRules::DEFAULT,
});
"""


@pytest.fixture(scope="module")
def runner(tmp_path_factory):
    path = tmp_path_factory.mktemp("php") / "runner.php"
    path.write_text(RUNNER)
    return path


def _call(runner, call, args=None):
    done = subprocess.run(
        ["php", str(runner), str(RULES)],
        input=json.dumps({"call": call, "args": args}),
        capture_output=True,
        text=True,
        check=True,
    )
    return json.loads(done.stdout)


def test_each_case_agrees_with_the_engine(runner):
    """The app accepts the cases marked ok and names an error for each other case."""
    found = _call(runner, "check", [case["content"] for case in GOLDEN])
    for case, errors in zip(GOLDEN, found, strict=True):
        assert (errors == []) is case["ok"], (case["case"], errors)


def test_the_default_is_the_template_of_the_engine(runner):
    """A new user starts with the template scopes of the engine."""
    assert _call(runner, "default") == GOLDEN[0]["content"]["scopes"]


def _form(rows, **extra):
    fields = ("name", "by", "min_photos", "share")
    return {f: [str(row[i]) for row in rows] for i, f in enumerate(fields)} | extra


def test_form_rows_become_scopes(runner):
    """Rows with a name become scopes; numbers become numbers; other fields go."""
    form = _form(
        [("trips", "trip", " 20 ", "40"), ("", "year", "", "")],
        other="1",
    )
    [content] = _call(runner, "form", [form])
    trips = {"name": "trips", "by": "trip", "min_photos": 20, "share": 40}
    assert content == {"scopes": [trips], "people": []}
    assert _call(runner, "check", [content]) == [[]]


def test_ticked_people_become_groups(runner):
    """The ticked names of a new group are one group; a second equal group goes."""
    rows = [("p", "people", 1, 10)]
    ada, both = ["Ada"], ["Ada", "Bo, B"]
    ticked = [json.dumps(ada), json.dumps(both)]
    for new, want in (
        ([], [ada, both]),
        (["Cy"], [ada, both, ["Cy"]]),
        (["Bo, B", "Ada"], [ada, both]),
    ):
        [content] = _call(runner, "form", [_form(rows, people=ticked, group=new)])
        assert content["people"] == want
        assert _call(runner, "check", [content]) == [[]]
    [content] = _call(runner, "form", [_form(rows, people=["Ada"])])
    assert "people" in _call(runner, "check", [content])[0]


@pytest.mark.parametrize(
    ("rows", "where"),
    [
        ([("Trips", "trip", 20, 40)], "scopes.0"),
        ([("a", "trip", 20, 40), ("a", "year", 1, 9)], "scopes.1"),
        ([("a", "trip", "2e1", 40)], "scopes.0"),
        ([("", "trip", 20, 40)], "scopes"),
        ([("a" * 33, "trip", 20, 40)], "scopes.0"),
        ([("a", "trip", 0, 40)], "scopes.0"),
    ],
)
def test_bad_form_names_the_entry(runner, rows, where):
    """The check names the row or the key of the first error."""
    [content] = _call(runner, "form", [_form(rows)])
    [errors] = _call(runner, "check", [content])
    assert where in errors, errors


def test_the_form_accepts_a_long_name_and_a_large_minimum(runner):
    """A name of 32 characters and any minimum of 1 or more pass the check."""
    [content] = _call(runner, "form", [_form([("a" * 32, "trip", 1000000, 40)])])
    assert _call(runner, "check", [content]) == [[]]
