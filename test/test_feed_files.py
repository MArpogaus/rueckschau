"""The reader of photos.tsv in one pass, against files on disk. Needs php."""

import pytest
from conftest import LIB, REPO, needs_php, php_call

pytestmark = needs_php
FILES = [LIB / "Service" / "Bridge.php", LIB / "Service" / "FeedFiles.php"]
COLUMNS = (REPO / "test" / "golden" / "feed_columns.txt").read_text().split()
RUNNER = """
use OCA\\Rueckschau\\Service\\Bridge;
use OCA\\Rueckschau\\Service\\FeedFiles;
$bridge = new class($input['dir']) extends Bridge {
    public function __construct(private string $base) {}
    public function dir(): string { return $this->base; }
};
echo json_encode((new FeedFiles($bridge))->rows(
    $input['user'], $input['ids'], $input['views'] ?? FeedFiles::VIEWS
));
"""
TAKEN = "2020-05-01 10:00:0{}"


def _row(result, view, rank, fileid, keeper="0", taken=None, etags=("", "")):
    taken = taken or TAKEN.format(rank)
    cells = [result, view, rank, fileid, keeper, *etags, taken]
    return dict(zip(COLUMNS, map(str, cells), strict=True))


def _rows(tmp_path, rows, ids, header=None, **extra):
    folder = tmp_path / "users" / "ada"
    folder.mkdir(parents=True)
    lines = ["\t".join(header or COLUMNS)] + ["\t".join(r.values()) for r in rows]
    (folder / "photos.tsv").write_text("\n".join(lines) + "\n")
    payload = {"dir": str(tmp_path), "user": "ada", "ids": ids} | extra
    return php_call(RUNNER, payload, *FILES)


def test_rows_come_by_result_view_and_file_id_in_rank_order(tmp_path):
    """One pass gives each view by rank, with the keeper and both etags."""
    rows = [
        _row("year:1", "best", 2, 103),
        _row("year:1", "best", 0, 101),
        _row("year:1", "best", 1, 102),
        _row("year:1", "delete", 0, 104, "101", etags=("e4", "e1")),
        _row("year:2", "picks", 0, 105),
    ]
    found = _rows(
        tmp_path,
        rows,
        ["year:1", "year:2", "year:3"],
        views=["picks", "best", "delete"],
    )
    assert list(found["year:1"]["best"]) == ["101", "102", "103"]
    assert found["year:1"]["best"]["101"]["taken"] == TAKEN.format(0)
    assert found["year:1"]["delete"] == {
        "104": {
            "taken": TAKEN.format(0),
            "keeper": 101,
            "etag": "e4",
            "keeper_etag": "e1",
        }
    }
    assert list(found["year:2"]["picks"]) == ["105"]
    assert found["year:3"] == {"picks": [], "best": [], "delete": []}


def test_a_bad_row_drops_out(tmp_path):
    """A row with a bad rank, keeper or time, or an unknown view, is skipped."""
    rows = [
        _row("year:1", "best", 0, 101),
        _row("year:1", "best", 1, 102, keeper="x"),
        _row("year:1", "best", 2, 103, taken="1 May 2020"),
        _row("year:1", "best", "-1", 104),
        _row("year:1", "other", 4, 105),
    ]
    found = _rows(tmp_path, rows, ["year:1"])
    assert list(found["year:1"]["best"]) == ["101"]
    assert found["year:1"]["picks"] == []


def test_a_wrong_header_gives_no_rows(tmp_path):
    """The file of another contract is not read."""
    found = _rows(tmp_path, [_row("year:1", "best", 0, 101)], ["year:1"], COLUMNS[::-1])
    assert found == {"year:1": {"picks": [], "best": []}}


def test_only_the_asked_views_are_read(tmp_path):
    """The feed page asks for the view best only."""
    rows = [_row("year:1", "best", 0, 101), _row("year:1", "picks", 0, 102)]
    found = _rows(tmp_path, rows, ["year:1"], views=["best"])
    assert found == {"year:1": {"best": found["year:1"]["best"]}}
    assert list(found["year:1"]["best"]) == ["101"]


@pytest.mark.parametrize("user", ["..", "a/b", ""])
def test_a_user_name_with_a_path_reads_nothing(tmp_path, user):
    """The folder of a user comes from a checked name only."""
    (tmp_path / "photos.tsv").write_text("\t".join(COLUMNS) + "\n")
    payload = {"dir": str(tmp_path), "user": user, "ids": ["year:1"]}
    found = php_call(RUNNER, payload, *FILES)
    assert found == {"year:1": {"picks": [], "best": []}}
