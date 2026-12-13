"""The contract with the engine: the golden manifest and the variant names."""

import re
import subprocess

import pytest
from conftest import MANIFEST_COLUMNS, REPO, manifest_problems

VARIANT = re.compile(r"[a-z0-9_-]+")


def test_golden_manifest_has_the_manifest_format():
    """Each row of test/golden/manifest.tsv passes the format check of test_host."""
    text = (REPO / "test" / "golden" / "manifest.tsv").read_text()
    assert text
    assert manifest_problems(text) == []


def test_bad_rows_are_found():
    """The check rejects a short row, a bad flag and a foreign preview."""
    good = (REPO / "test" / "golden" / "manifest.tsv").read_text().splitlines()[0]
    fields = good.split("\t")
    fields[9] = "x"
    assert manifest_problems("\t".join(fields)) == [f"row 1: bad favorite {'x'!r}"]
    assert manifest_problems("1\t2") == ["row 1: 2 fields"]
    fields = good.split("\t")
    fields[0] = "999"
    assert manifest_problems("\t".join(fields)) == [
        "row 1: preview does not match the fileid"
    ]


def test_repeated_fileid_is_found():
    """The check rejects a fileid that appears in two rows."""
    good = (REPO / "test" / "golden" / "manifest.tsv").read_text().splitlines()[0]
    fileid = good.split("\t")[0]
    assert manifest_problems(f"{good}\n{good}") == [f"row 2: repeated fileid {fileid}"]


def test_preview_digest_must_match_the_fileid():
    """The check rejects a preview path whose digest directories are foreign."""
    good = (REPO / "test" / "golden" / "manifest.tsv").read_text().splitlines()[0]
    fields = good.split("\t")
    fields[10] = ("0/" if fields[10][0] != "0" else "1/") + fields[10][2:]
    assert manifest_problems("\t".join(fields)) == [
        "row 1: preview does not match the fileid"
    ]


def test_empty_preview_is_valid():
    """A photo without a preview has an empty preview field and passes the check."""
    good = (REPO / "test" / "golden" / "manifest.tsv").read_text().splitlines()[0]
    fields = good.split("\t")
    fields[10] = ""
    assert manifest_problems("\t".join(fields)) == []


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
    bridge = (REPO / "host" / "photobook-bridge.sh").read_text()
    pattern = re.search(r"\[\[ \$variant =~ (\S+) \]\]", bridge)[1]
    in_bridge = subprocess.run(
        ["bash", "-c", "[[ $1 =~ $2 ]]", "_", name, pattern], check=False
    ).returncode == 0  # fmt: skip
    assert in_bridge == (VARIANT.fullmatch(name) is not None)
