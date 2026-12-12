"""Shared fixtures: one synthetic library per test worker, the stack's app status."""

import os
import subprocess
from pathlib import Path

import numpy as np
import pytest
import yaml

from photobook import data, features, simulations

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


@pytest.fixture(scope="session")
def state(library, tmp_path_factory) -> Path:
    """Pipeline state with split, quality and thumb embeddings of all years."""
    lib, truth = library
    root = tmp_path_factory.mktemp("state")
    manifest = data.read_manifest(lib / "manifest.tsv")
    embedder = features.ThumbEmbedder()
    for sub in ("quality", "embed"):
        (root / sub).mkdir()
    for year in truth["years"]:
        data.split_year(manifest, year, root / "split")
        files = data.read_list(root / "split" / f"{year}.list.tsv")
        table = features.quality_table(files, lib / "previews")
        table.to_feather(root / "quality" / f"{year}.feather")
        fileid, emb = features.embed_table(files, lib / "previews", embedder)
        np.savez(root / "embed" / f"{year}.npz", fileid=fileid, emb=emb)
    return root


@pytest.fixture(scope="session")
def years(state, library) -> dict[int, data.YearData]:
    """All synthetic years, loaded."""
    return {y: data.load_year(state, y) for y in library[1]["years"]}
