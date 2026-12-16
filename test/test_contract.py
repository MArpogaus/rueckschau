"""The contract with the engine: manifest, variant names and feed files."""

import re
import subprocess

import pytest
from conftest import MANIFEST_COLUMNS, REPO

VARIANT = re.compile(r"[a-z0-9_-]+")


def test_export_sql_aliases_equal_the_manifest_column_list():
    """The top-level aliases of sql/export.sql are the manifest columns, in order."""
    sql = (REPO / "sql" / "export.sql").read_text()
    head = sql.split("\nFROM oc_memories m\n")[0].split("\nSELECT\n")[-1]
    aliases = re.findall(r"^\t(?!\t).*\bAS (\w+),?$", head, re.MULTILINE)
    assert tuple(aliases) == MANIFEST_COLUMNS


@pytest.mark.parametrize("script", ["rueckschau-bridge.sh", "rueckschau-run.sh"])
@pytest.mark.parametrize(
    "name", ["moment", "a-b_2", "A", "a.b", ".", "", "a/b", "a b", "a\n", "ä"]
)
def test_host_scripts_accept_the_engine_variant_names(script, name):
    """The pattern of each host script agrees with the engine ``[a-z0-9_-]+``."""
    text = (REPO / "host" / script).read_text()
    pattern = re.search(r"\[\[ \$variant =~ (\S+) \]\]", text)[1]
    in_script = subprocess.run(
        ["bash", "-c", "[[ $1 =~ $2 ]]", "_", name, pattern], check=False
    ).returncode == 0  # fmt: skip
    assert in_script == (VARIANT.fullmatch(name) is not None)


def test_run_script_needs_the_golden_contract():
    """The run script needs the contract of ``test/golden/contract.txt``."""
    golden = (REPO / "test" / "golden" / "contract.txt").read_text().strip()
    script = (REPO / "host" / "rueckschau-run.sh").read_text()
    assert re.findall(r"^contract=(\S+)$", script, re.MULTILINE) == [golden]


def _golden(name):
    return (REPO / "test" / "golden" / name).read_text().split()


def test_feed_columns_equal_the_golden_list():
    """The app and the bridge check the photos.tsv header of the engine."""
    golden = _golden("feed_columns.txt")
    php = (REPO / "app/rueckschau/lib/Service/FeedFiles.php").read_text()
    found = re.search(r"PHOTO_COLUMNS = \[(.*)\];", php)[1]
    assert re.findall(r"'(\w+)'", found) == golden
    bridge = (REPO / "host" / "rueckschau-bridge.sh").read_text()
    header = re.search(r"^feed_header=\$'(.*)'$", bridge, re.MULTILINE)[1]
    assert header.split(r"\t") == golden


def test_feed_page_reads_only_the_golden_result_keys():
    """Each key that the app reads from results.json is a key of the engine."""
    php = (REPO / "app/rueckschau/lib/Service/FeedFiles.php").read_text()
    body = php[php.index("function clean(") :]
    read = set(re.findall(r"\$result\['(\w+)'\]", body))
    read |= set(re.findall(r"\$text\('(\w+)'\)", body))
    assert {"id", "photos", "views", "place"} <= read
    assert read <= set(_golden("feed_keys.txt"))
