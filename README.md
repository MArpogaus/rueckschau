[![](https://img.shields.io/github/actions/workflow/status/MArpogaus/rueckschau/test.yaml.svg?label=test&style=flat-square)](https://github.com/MArpogaus/rueckschau/actions/workflows/test.yaml) [![](https://img.shields.io/badge/pre--commit-enabled-brightgreen.svg?logo=pre-commit&style=flat-square)](https://github.com/MArpogaus/rueckschau/blob/main/.pre-commit-config.yaml)

# rueckschau

## About The Project

Rückschau is a Nextcloud app. It sorts the photos of each user into years,
trips, places and people, and shows the best ones without repeats. The user
compares the shots of a motif, chooses other picks and saves them as an
album. The page "Clean up" finds duplicates and flawed shots and moves them
to the trash.

Each night, the engine [photosieve](https://github.com/MArpogaus/photosieve)
grades new photos on the server itself. No photo leaves the server.

- `app/rueckschau` is the app.
- `host` holds the nightly script, its systemd units and the configuration
  of the engine.
- [docs/design.md](docs/design.md) explains how the parts work together.

## Getting Started

### Installation

The install steps for the app, the script and the units are in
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
