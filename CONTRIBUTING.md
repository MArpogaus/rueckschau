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

The tests of the PHP rules need `php`; without it they skip.
`test/test_personal_js.py` also needs Playwright and a Chromium. Its
docstring says how to set them. `test/test_app.py` needs a Nextcloud stack
with the app enabled; its docstring lists the variables. CI runs neither of
these two files, so run both before a release. CI runs all other tests on
Python 3.12, 3.13 and 3.14. The hook `php-lint` runs `php -l` on the app, so
`php` must be on the path when you commit.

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
- The notes of a release name the digest of the engine image that it works
  with.
- A release is `cz bump` on `dev` (annotated tag `v<version>`), then
  `git merge --no-ff dev` on `main`. Commitizen writes the changelog.
