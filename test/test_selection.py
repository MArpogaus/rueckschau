"""The rules that choose the photos of a collection. Needs the php command."""

import pytest
from conftest import LIB, needs_php, php_call

pytestmark = needs_php
RULES = LIB / "Service" / "Selection.php"
RUNNER = """
use OCA\\Rueckschau\\Service\\Selection;
$photos = array_column($input['photos'], null, 'id');
$motifs = Selection::motifs($photos);
echo json_encode([
    'motifs' => (object)$motifs,
    'picks' => Selection::picks($motifs, $photos, $input['by'], $input['share']),
]);
"""
PHOTO = {
    "motif": 1,
    "duplicate": None,
    "scene": None,
    "day": "2026-05-01",
    "shot": 50.0,
    "quality": 50.0,
    "best": 50.0,
    "taste": None,
    "liked": False,
    "mine": False,
    "rejected": False,
}


def _select(rows, by="year", share=10):
    photos = [{**PHOTO, "id": i, **row} for i, row in enumerate(rows, 1)]
    call = {"photos": photos, "by": by, "share": share}
    return php_call(RUNNER, call, RULES)


def _motif(rows, **options):
    return _select(rows, **options)["motifs"]["1"]


def test_the_best_shot_of_a_scene_is_suggested():
    rows = [{"scene": 1, "shot": 60}, {"scene": 1, "shot": 80}]
    assert _motif(rows) == {"shots": [1, 2], "suggested": 2, "shown": [2]}


def test_a_favorite_beats_a_better_shot():
    rows = [{"scene": 1, "shot": 60, "liked": True}, {"scene": 1, "shot": 95}]
    assert _motif(rows)["suggested"] == 1


def test_scenes_compare_by_the_grade_for_any_two_photos():
    """The grade ``shot`` compares the shots of one scene only."""
    rows = [{"scene": 1, "shot": 90, "best": 40}, {"scene": 3, "shot": 60, "best": 70}]
    assert _motif(rows)["suggested"] == 2


@pytest.mark.parametrize(("shot", "suggested"), [(78, 2), (70, 1)])
def test_taste_decides_between_shots_that_are_about_as_good(shot, suggested):
    rows = [
        {"scene": 1, "shot": 80, "taste": 20},
        {"scene": 1, "shot": shot, "taste": 90},
    ]
    assert _motif(rows)["suggested"] == suggested


def test_near_shots_without_a_taste_compare_by_the_grade():
    rows = [{"scene": 1, "shot": 80}, {"scene": 1, "shot": 82}]
    assert _motif(rows)["suggested"] == 2


def test_the_next_best_shot_takes_the_place_of_a_rejected_one():
    rows = [{"scene": 1, "shot": 80, "rejected": True}, {"scene": 1, "shot": 60}]
    assert _motif(rows)["shown"] == [2]


def test_a_motif_with_only_rejected_shots_shows_nothing():
    found = _select([{"rejected": True}])
    assert found["motifs"]["1"]["shown"] == []
    assert found["picks"] == []


def test_several_picks_of_the_user_replace_the_suggestion():
    rows = [
        {"scene": 1, "shot": 90},
        {"scene": 1, "shot": 60, "mine": True},
        {"scene": 1, "shot": 50, "mine": True},
    ]
    assert _motif(rows) == {"shots": [1, 2, 3], "suggested": 1, "shown": [2, 3]}


def test_a_copy_wins_only_without_its_original():
    """The copy has fewer pixels, so its grades alone must not decide."""
    copy = {"scene": 1, "shot": 90, "duplicate": 1}
    assert _motif([{"scene": 1, "shot": 60}, copy])["suggested"] == 1
    assert _motif([{"scene": 1, "rejected": True}, copy])["suggested"] == 2


def test_photos_without_a_motif_stand_alone():
    found = _select([{"motif": None}, {"motif": None}])
    assert [m["shown"] for m in found["motifs"].values()] == [[1], [2]]


@pytest.mark.parametrize(
    ("motifs", "share", "count"),
    [(5, 10, 5), (50, 10, 10), (100, 25, 25), (900, 100, 500)],
)
def test_the_picks_are_a_share_with_a_minimum_and_a_maximum(motifs, share, count):
    rows = [{"motif": n} for n in range(1, motifs + 1)]
    assert len(_select(rows, share=share)["picks"]) == count


def test_a_pick_of_the_user_joins_beyond_the_share():
    rows = [{"motif": n, "best": 100 - n, "mine": n == 40} for n in range(1, 51)]
    assert _select(rows)["picks"] == [*range(1, 11), 40]


def test_a_favorite_comes_before_better_photos():
    rows = [{"motif": n, "best": 100 - n, "liked": n == 40} for n in range(1, 51)]
    assert _select(rows)["picks"][0] == 40


def test_a_trip_takes_each_day_before_a_second_photo_of_a_day():
    rows = [{"motif": n, "best": 100 - n} for n in range(1, 41)]
    rows += [{"motif": 41, "best": 1, "day": "2026-05-02"}]
    assert _select(rows, by="trip")["picks"][:2] == [1, 41]
    assert 41 not in _select(rows, by="year")["picks"]


def test_the_years_take_turns_for_people():
    rows = [{"motif": n, "best": 100 - n} for n in range(1, 41)]
    rows += [{"motif": n, "best": 1, "day": "2020-05-02"} for n in range(41, 61)]
    picks = _select(rows, by="people")["picks"]
    assert sum(motif > 40 for motif in picks) == 5


FLAWS = """
use OCA\\Rueckschau\\Service\\Selection;
echo json_encode([
    'flaws' => Selection::flaws($input['shot'], $input['best']),
    'better' => (object)Selection::better($input['photos']),
]);
"""


@pytest.mark.parametrize(
    ("shot", "flaws"),
    [
        ({"sharpness": 59, "exposure": 90, "eyes": 90}, ["blurry"]),
        ({"sharpness": 60, "exposure": 90, "eyes": 90}, []),
        ({"sharpness": 90, "exposure": 59, "eyes": 90}, ["light"]),
        ({"sharpness": 90, "exposure": 60, "eyes": 90}, []),
        ({"sharpness": 90, "exposure": 90, "eyes": 70}, ["eyes"]),
        ({"sharpness": 90, "exposure": 90, "eyes": 71}, []),
        ({"sharpness": None, "exposure": None, "eyes": None}, []),
    ],
)
def test_a_flaw_is_clear_next_to_the_best_shot(shot, flaws):
    best = {"sharpness": 90, "exposure": 90, "eyes": 90}
    call = {"shot": shot, "best": best, "photos": []}
    assert php_call(FLAWS, call, RULES)["flaws"] == flaws


@pytest.mark.parametrize(
    ("rejected", "better"),
    [([], {"2": 1, "3": 1}), ([1], {"1": 2, "3": 2}), ([1, 2, 3], {"2": 1, "3": 1})],
)
def test_a_rejected_shot_is_not_the_best_of_its_scene(rejected, better):
    photos = [
        {**PHOTO, "scene": 1, "shot": 90 - 10 * n, "rejected": n in rejected}
        for n in (1, 2, 3)
    ]
    call = {
        "shot": PHOTO | dict.fromkeys(("sharpness", "exposure", "eyes")),
        "photos": dict(zip((1, 2, 3), photos, strict=True)),
    }
    assert php_call(FLAWS, call | {"best": call["shot"]}, RULES)["better"] == better
