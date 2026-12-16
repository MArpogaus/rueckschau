[![](https://img.shields.io/github/actions/workflow/status/MArpogaus/rueckschau/test.yaml.svg?label=test&style=flat-square)](https://github.com/MArpogaus/rueckschau/actions/workflows/test.yaml) [![](https://img.shields.io/badge/pre--commit-enabled-brightgreen.svg?logo=pre-commit&style=flat-square)](https://github.com/MArpogaus/rueckschau/blob/main/.pre-commit-config.yaml)

# rueckschau

## About The Project

The Nextcloud side of photosieve. The engine
[photosieve](https://github.com/MArpogaus/photosieve) suggests photos
for albums of the year and of its trips. It also makes a feed of
results for each user. This repository connects it to a Nextcloud
server.

- `sql/export.sql` exports the photo manifest of one Nextcloud user in a
  read-only session. `sql/inventory.sql` counts photos, favorites and
  previews per year.
- `host/rueckschau-run.sh` exports the manifest and runs the engine image.
  `host/rueckschau-apply.sh` sets the restricted tag `rueckschau-<year>`
  and makes the Photos albums of the picks, with two `occ` calls. The
  album of the year holds the picks of the collection `year`. Each trip
  album holds the picks of that trip in the collection `trips`. Each run
  resets these albums, so copy the photos to keep into an album of your
  own. The app journals each change and touches no other tag or album.
  `host/rueckschau-bridge.sh` and the systemd units connect the app to
  the host.
- `app/rueckschau` is the Nextcloud app. It shows the last run, its trips
  and the backtest in the administration settings and requests a run.
  Its page for admins lists the photos of a year with slot and reason.
  A second page shows the strict copies of a year, one group at a time.
  It moves the checked photos to the trash of the user.
  The page "Rückschau" shows each user the feed of the nightly run: the
  results of the scopes of the user. The user saves a result as album,
  hides it, or acts on single photos. The personal settings hold the
  scopes of the user.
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
