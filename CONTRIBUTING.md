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
`test/test_scopes.py`, `test/test_feed_files.py` and `test/test_folders.py`
need `php`; without it they skip. `test/test_personal_js.py` and
`test/test_library_js.py` also need Playwright and a Chromium; the
docstring of the first one says how to set them. The
tests of the app and of `export.sql` need a Nextcloud stack with the app
enabled. They run with `RUECKSCHAU_DEVSTACK=1` and `RUECKSCHAU_IMAGE`, the
engine image. The docstrings of `test/test_host.py` and
`test/test_app.py` list their variables; the app tests also need
`RUECKSCHAU_TEST_PASSWORD` of the admin. The host needs Python 3 with
pytest for them. CI runs
the tests on Python 3.12, 3.13 and 3.14. The hook `php-lint` runs `php -l`
on the app, so `php` must be on the path when you commit.
The files in `test/golden/` are copies of the same files of the engine,
except `ENGINE`. `ENGINE` holds the engine tag that the copies match. The
job `golden` in `.github/workflows/test.yaml` compares each copy with
the file at that tag. When the engine changes a file, copy it again, set
the new tag in `ENGINE` and change the run script to match.

## Code conventions

Docstrings follow the numpy convention. The hooks in
`.pre-commit-config.yaml` guard the code. They check lint, format,
complexity and spelling. They check the shell scripts,
the workflows and the lock file. They refuse comments in Python and in
the config files, prose that breaks Simplified Technical English and
agent attribution. The limits live in that file and in `pyproject.toml`.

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
