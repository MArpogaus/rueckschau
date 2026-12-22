# Contributing guidelines

## Set up

Install the development dependencies, then install the pre-commit hooks
for all three stages:

```
uv sync --extra develop
pre-commit install --install-hooks -t pre-commit -t commit-msg -t pre-push
```

Plain `pre-commit install` wires up only the `pre-commit` stage. The
commit message checks (`commitizen`, `commitizen-branch`) then stay off.

## Test

The tests are in `test/` and use [pytest](https://docs.pytest.org):

```
uv run --no-sync pytest
```

The host script tests use stand-ins for podman and the bridge.
`test/test_scopes.py` needs `php`; without it the test skips. The
tests of the app and of `export.sql` need a Nextcloud stack with the app
enabled. They run with `RUECKSCHAU_DEVSTACK=1` and `RUECKSCHAU_IMAGE`, the
engine image. The docstrings of `test/test_host.py` and
`test/test_app.py` list their variables; the app tests also need
`RUECKSCHAU_TEST_PASSWORD` of the admin. The host needs Python 3 with
pytest for them. CI runs
the tests on Python 3.12, 3.13 and 3.14 and runs `php -l` on the app.
`test/golden/columns.txt` is a copy of the engine's column list. Copy it
again when the engine changes the manifest columns.
`test/golden/photo_columns.txt` is a copy of `PHOTO_COLUMNS` in the engine's
`transparency.py`.
Copy it again when the engine changes them.
`test/golden/copies_columns.txt` is a copy of the header of the engine's
copies file. `test/golden/scopes.json` is a copy of the engine's
scope cases. `test/golden/feed_columns.txt` and
`test/golden/feed_keys.txt` are copies of the engine's feed columns and
result keys. Copy each again when the engine changes it. `test/golden/contract.txt` is a copy of the engine's
`test/golden/contract.txt`. The engine raises the contract when it changes
a target, the name of a file or the largest `size`. Copy it again and
change the run script to match. A new largest `size` also changes the
year cap of 500. The cap is in `max_ids` of the apply script, in
`MAX_IDS` and `ScopeRules::MAX_SIZE` of the app, in the design and in
the tests.

## Code conventions

Docstrings follow the numpy convention. The hooks in
`.pre-commit-config.yaml` guard the code. They check lint, format,
complexity and spelling. They check the shell scripts,
the workflows and the lock file. They refuse comments, prose that breaks Simplified Technical English
and agent attribution. The limits live in that file and in `pyproject.toml`.

```
pre-commit run --all-files
```

## Branches and commits

- Work happens on `dev`. `main` holds the root commit and the merge
  commits of releases.
- Commit messages follow
  [Conventional Commits](https://www.conventionalcommits.org/). Keep the
  subject under 68 characters and body lines under 80 characters.
- A release is `cz bump` on `dev` (annotated tag `v<version>`), then
  `git merge --no-ff dev` on `main`. Commitizen writes the changelog.
