[![](https://img.shields.io/github/actions/workflow/status/MArpogaus/rueckschau/test.yaml.svg?label=test&style=flat-square)](https://github.com/MArpogaus/rueckschau/actions/workflows/test.yaml) [![](https://img.shields.io/badge/pre--commit-enabled-brightgreen.svg?logo=pre-commit&style=flat-square)](https://github.com/MArpogaus/rueckschau/blob/main/.pre-commit-config.yaml)

# rueckschau

## About The Project

The Nextcloud side of photosieve. The engine
[photosieve](https://github.com/MArpogaus/photosieve) makes a feed of
results for each user. A result holds the best photos of a year, a trip,
a place or some people. The whole library has its best photos and the
weak shots of each scene. This repository connects the engine to a
Nextcloud server.

- `sql/export.sql` exports the photo manifest of one Nextcloud user in a
  read-only session.
- `host/rueckschau-run.sh` runs each night. It exports the manifest of
  each user with the feed on and runs the engine image.
  `host/rueckschau-bridge.sh` copies the status and the feed files into
  the app data. The systemd units start the run and connect it to the
  host.
- `app/rueckschau` is the Nextcloud app. The page "Rückschau" shows each
  user the feed of the nightly run: the results of the scopes of the
  user. The user saves a result as album, hides it, or acts on single
  photos. The page "Clean up" moves weak shots to the trash. The personal settings hold the scopes of the user. The
  administration settings show the state of the last run and hold the
  protected folders.
- `test/golden/columns.txt` lists the manifest columns, a copy of the
  engine's file. The export must keep them. `test/golden/contract.txt`
  holds the number of the engine contract that the run script needs.
  `test/golden/scopes.json`, `feed_columns.txt` and `feed_keys.txt`
  are copies of the feed files of the engine.

## Getting Started

### Installation

The install steps for the app, the scripts and the units are in
[docs/install.md](docs/install.md). The development setup is in
[CONTRIBUTING.md](CONTRIBUTING.md).

## Contributing

Commit messages follow Conventional Commits; see
[CONTRIBUTING.md](CONTRIBUTING.md).

## Use of LLM Coding Tools

This project was developed with the help of LLM coding assistants. The authors reviewed and take responsibility for all content.

## License

Distributed under the [MIT License](LICENSE).

## Contact

[Marcel Arpogaus](https://github.com/MArpogaus)
