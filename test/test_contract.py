"""The contract with the engine: the manifest columns and the variant names."""

import re
import subprocess

import pytest
from conftest import MANIFEST_COLUMNS, REPO

VARIANT = re.compile(r"[a-z0-9_-]+")


def test_export_sql_aliases_equal_the_manifest_column_list():
    """The top-level aliases of sql/export.sql are the manifest columns, in order."""
    sql = (REPO / "sql" / "export.sql").read_text()
    head = sql.split("\nFROM oc_memories m\n")[0]
    aliases = re.findall(r"^\t(?!\t).*\bAS (\w+),?$", head, re.MULTILINE)
    assert tuple(aliases) == MANIFEST_COLUMNS


@pytest.mark.parametrize(
    "name", ["moment", "a-b_2", "A", "a.b", ".", "", "a/b", "a b", "a\n", "ä"]
)
def test_bridge_accepts_the_engine_variant_names(name):
    """The bridge pattern agrees with the engine pattern ``[a-z0-9_-]+``."""
    bridge = (REPO / "host" / "rueckschau-bridge.sh").read_text()
    pattern = re.search(r"\[\[ \$variant =~ (\S+) \]\]", bridge)[1]
    in_bridge = subprocess.run(
        ["bash", "-c", "[[ $1 =~ $2 ]]", "_", name, pattern], check=False
    ).returncode == 0  # fmt: skip
    assert in_bridge == (VARIANT.fullmatch(name) is not None)


def test_run_script_needs_the_golden_contract():
    """The run script needs the contract of ``test/golden/contract.txt``."""
    golden = (REPO / "test" / "golden" / "contract.txt").read_text().strip()
    script = (REPO / "host" / "rueckschau-run.sh").read_text()
    assert re.findall(r"^contract=(\S+)$", script, re.MULTILINE) == [golden]
