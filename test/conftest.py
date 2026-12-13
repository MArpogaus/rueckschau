"""Shared fixtures: one synthetic library per test worker, the stack's app status."""

import os
import subprocess
from pathlib import Path

import numpy as np
import pytest
import yaml

from photobook import data, features, metrics, motives, run, simulations
from photobook.trips import TripRule, detect, events

REPO = Path(__file__).resolve().parents[1]
SEED = 0


def www(script: str, *args: str, stdin: str = "") -> subprocess.CompletedProcess:
    """Run a shell script as www-data in the Nextcloud container of the stack."""
    podman = os.environ.get("PHOTOBOOK_PODMAN", "podman")
    app = os.environ.get("PHOTOBOOK_APP_CONTAINER", "nextcloud-app")
    cmd = [podman, "exec", "-i", "-u", "www-data", app, "sh", "-c", script, "sh", *args]
    return subprocess.run(cmd, input=stdin, capture_output=True, text=True, check=False)


@pytest.fixture(scope="module")
def bridge_dir():
    """Yield the app's bridge directory on the stack; restore its status file after."""
    occ = "php /var/www/html/occ config:system:get"
    found = www(f'echo "$({occ} datadirectory)/appdata_$({occ} instanceid)/photobook"')
    assert found.returncode == 0, found.stderr
    path = found.stdout.strip()
    saved = www('cat "$1/status.json"', path)
    yield path
    if saved.returncode == 0:
        www('cat >"$1/status.json"', path, stdin=saved.stdout)
    else:
        www('rm -f "$1/status.json"', path)


def variant(name: str) -> dict:
    """Load ``params/<name>.yaml`` of the repository."""
    return yaml.safe_load((REPO / "params" / f"{name}.yaml").read_text())


@pytest.fixture(scope="session")
def library(tmp_path_factory) -> tuple[Path, dict]:
    """Synthetic library ``warm_taste`` with seed 0 and its truth."""
    path = tmp_path_factory.mktemp("library")
    truth = simulations.warm_taste(path, seed=SEED)
    return path, truth


def merging_motive() -> dict:
    """Variant motive with tau fixed at 0.95, so the events change the motives."""
    config = variant("motive")
    config["motives"] = {"max_fav_share": 1.0, "grid": {"tau": [0.95]}}
    return config


def true_inputs(years: dict, year: int, books: list[int], config: dict) -> dict:
    """Ranker, scores and labels of one year; the ``zero`` labels hold one event."""
    ranker, moment, score = metrics.blind_rank(years, year, books, config)
    target = years[year]
    event = events(target.meta, detect(target.meta, TripRule.from_config(config)))
    zero = np.zeros_like(event)
    tau = ranker.tau

    def group(label):
        if tau is None:
            return moment
        return motives.motives(target.fileid, target.emb, label, tau)

    return {
        "ranker": ranker, "target": target, "moment": moment, "score": score,
        "event": event, "group": group(event),
        "zero": zero, "zero_group": group(zero),
    }  # fmt: skip


def _build_state(lib: Path, truth: dict, root: Path) -> Path:
    manifest = data.read_manifest(lib / "manifest.tsv")
    embedder = features.ThumbEmbedder()
    feats = {"previews": lib / "previews", "model_sha256": "", "features_version": 1}
    for year in truth["years"]:
        data.split_year(manifest, year, root / "split")
        keep = data.year_rows(manifest, year)[run.KEYS]
        run.embed_year(year, root, feats, lambda: embedder, keep)
        run.quality_year(year, root, feats, keep)
    return root


@pytest.fixture(scope="session")
def state(library, tmp_path_factory) -> Path:
    """Pipeline state with split, quality and thumb embeddings of all years."""
    lib, truth = library
    return _build_state(lib, truth, tmp_path_factory.mktemp("state"))


@pytest.fixture(scope="session")
def trip_library(tmp_path_factory) -> tuple[Path, dict]:
    """Synthetic library with 3 planted trips per year and its truth."""
    path = tmp_path_factory.mktemp("trip_library")
    return path, simulations.warm_taste(path, seed=SEED, trips_per_year=3)


@pytest.fixture(scope="session")
def trip_years(trip_library, tmp_path_factory) -> dict[int, data.YearData]:
    """All years of the library with trips, loaded."""
    lib, truth = trip_library
    root = _build_state(lib, truth, tmp_path_factory.mktemp("trip_state"))
    return {y: data.load_year(root, y) for y in truth["years"]}


@pytest.fixture(scope="session")
def years(state, library) -> dict[int, data.YearData]:
    """All synthetic years, loaded."""
    return {y: data.load_year(state, y) for y in library[1]["years"]}
