"""How the photos of a user become collections. Needs the php command."""

import hashlib
import json

from conftest import LIB, needs_php, php_call

pytestmark = needs_php
RULES = [LIB / "Service" / name for name in ("Selection.php", "Grouping.php")]
RUNNER = """
use OCA\\Rueckschau\\Service\\Grouping;
$photos = array_column($input['photos'], null, 'id');
$found = Grouping::split($photos, $input['scope'], $input['groups'], $input['people']);
echo json_encode((object)$found);
"""
PHOTO = {
    "taken": "2026-05-01 12:00:00",
    "motif": None,
    "place": None,
    "place_name": None,
    "country": None,
    "trip": None,
    "duplicate": None,
}


def _split(rows, by, least=1, groups=(), people=None):
    photos = []
    for i, row in enumerate(rows, 1):
        photo = {**PHOTO, "id": i, **row}
        photos.append({"day": photo["taken"] and photo["taken"][:10], **photo})
    scope = {"name": f"{by}s", "by": by, "min_photos": least, "share": 10}
    call = {"photos": photos, "scope": scope, "groups": groups, "people": people or {}}
    return php_call(RUNNER, call, *RULES)


def _trip(*countries, place=None):
    return [
        {"trip": "2026-05-01", "country": c, "place": place or n, "place_name": f"T{n}"}
        for n, c in enumerate(countries, 1)
    ]


HOME = {"country": "Home", "place": 99, "place_name": "Hometown"}


def _digest(text):
    return hashlib.sha256(text.encode()).hexdigest()[:12]


def test_a_year_needs_the_minimum_of_photos():
    rows = [{}, {}, {"taken": "2025-01-01 10:00:00"}]
    found = _split(rows, "year", least=2)
    assert list(found) == ["years:2026"]
    assert found["years:2026"]["title"] == "Year 2026"
    assert found["years:2026"]["sure"] == [1, 2]


def test_a_trip_has_its_countries_in_the_order_of_the_visit():
    found = _split([*_trip("B", "A", "B", "A", "C"), HOME], "trip")
    assert found["trips:2026-05-01"]["title"] == "B, A, C"


def test_a_country_with_few_photos_and_an_everyday_country_stay_out():
    rows = _trip("A", "A", "A", "A", "A", "Home", "Home", "C")
    assert _split([*rows, HOME], "trip")["trips:2026-05-01"]["title"] == "A"


def test_a_trip_to_one_place_has_the_name_of_the_town():
    rows = _trip("A", "A", "A", place=7)
    assert _split(rows, "trip")["trips:2026-05-01"]["title"] == "T1"


def test_a_trip_in_an_everyday_country_has_the_name_of_the_town():
    rows = _trip("Home", "Home", "Home")
    assert _split([*rows, HOME], "trip")["trips:2026-05-01"]["title"] == "T1"


def test_a_place_holds_the_photos_outside_of_trips():
    found = _split([HOME, HOME, *_trip("Home", place=99)], "place")
    assert list(found) == [f"places:2026-{_digest('Hometown')}"]
    [place] = found.values()
    assert (place["title"], place["sure"]) == ("Hometown 2026", [1, 2])


def test_the_key_of_a_group_does_not_depend_on_the_order():
    """The key stays the one of the engine, so saved albums keep their link."""
    people = {"Zoe": [1, 2], "Änne": [2, 3]}
    found = _split([{}, {}, {}], "people", groups=[["Zoe", "Änne"]], people=people)
    assert list(found) == [f"peoples:{_digest(json.dumps(sorted(['Zoe', 'Änne'])))}"]
    [group] = found.values()
    assert (group["title"], group["sure"]) == ("Zoe, Änne", [2])


def test_an_undated_photo_is_uncertain():
    """It comes by the day in its file name, or by a photo of its motif."""
    rows = [
        {"motif": 5},
        {"taken": None, "day": "2026-07-01"},
        {"taken": None, "day": None, "motif": 5},
        {"taken": None, "day": None, "motif": 6},
        {"taken": None, "day": None, "motif": 5, "duplicate": 1},
    ]
    [year] = _split(rows, "year").values()
    assert (year["sure"], sorted(year["uncertain"])) == ([1], [2, 3])
