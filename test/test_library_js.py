"""The page Clean up in a browser: the template and library.js, no Nextcloud.

Needs the same tools as test_personal_js.py.
"""

import json
import os

import pytest
from conftest import REPO, needs_php, php_call
from test_personal_js import RENDER

sync_api = pytest.importorskip("playwright.sync_api")
pytestmark = needs_php
APP = REPO / "app" / "rueckschau"


def _photo(fileid, **more):
    return {"fileid": fileid, "thumb": "", "open": "/f", "file": None} | more


def _scene(keeper, shots, locked=()):
    return {
        "day": f"day {keeper}",
        "keeper": _photo(keeper),
        "going": len(shots),
        "shots": [_photo(i, taken="t", why=None) for i in shots]
        + [_photo(i, taken="t", why="favorite") for i in locked],
    }


VARS = {
    "summary": "",
    "time": 77,
    "scenes": [_scene(10, [11, 12, 13], [14]), _scene(20, [21, 22])],
    "first": True,
    "more": "/cleanup?after=x",
    "reasons": {"favorite": "favorite"},
    "folders": [],
    "narrow": "/folders",
    "action": "/cleanup",
    "undo": "/cleanup/undo",
    "start": "/",
    "back": "/",
    "trash": "/",
}


@pytest.fixture(scope="module")
def document():
    payload = {"vars": VARS, "file": str(APP / "templates" / "cleanup.php")}
    page = php_call(RENDER, payload)
    script = (APP / "js" / "library.js").read_text()
    return (
        "<!doctype html><body><script>window.OC = {requestToken: 'token-123'}</script>"
        f"{page}<script>{script}</script></body>"
    )


@pytest.fixture
def page(document):
    path = os.environ.get("RUECKSCHAU_BROWSER") or None
    with sync_api.sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=path)
        page = browser.new_page()
        page.posts = []
        page.answers = []

        def route(handler):
            request = handler.request
            if request.method == "GET":
                handler.fulfill(body=document, content_type="text/html")
                return
            assert request.headers["requesttoken"] == "token-123"
            page.posts.append(
                (request.url.removeprefix("http://nc.test"), request.post_data_json)
            )
            status, body = page.answers.pop(0)
            handler.fulfill(status=status, body=json.dumps(body))

        page.route("http://nc.test/**", route)
        page.goto("http://nc.test/cleanup")
        yield page
        browser.close()


def _done(trashed, kept):
    return 200, {"text": "Done.", "trashed": trashed, "kept": kept, "deleted": 0}


def test_a_click_sends_only_the_shots_of_its_scene(page):
    """Checked boxes of other scenes and locked shots stay out of the post."""
    page.answers = [_done([11, 13], [10, 12]), _done([], [20, 21, 22])]
    first = page.locator(".scene").nth(0)
    first.locator("[value='12']").uncheck()
    assert first.locator("[data-trash]").text_content() == "Trash 2 weak shots"
    first.locator("[data-trash]").click()
    assert page.evaluate("document.activeElement.textContent") == "day 20"
    page.locator("[data-keeper='20'] [value=keep]").click()
    focus = "document.activeElement.textContent"
    assert page.evaluate(focus) == "Show the next scenes"
    page.wait_for_function("document.querySelectorAll('.notice > button').length === 2")
    assert page.posts == [
        ("/cleanup", {"time": 77, "keeper": 10, "trash": [11, 13], "keep": [12]}),
        ("/cleanup", {"time": 77, "keeper": 20, "trash": [], "keep": [21, 22]}),
    ]


def test_undo_sends_what_the_click_did_and_shows_the_scene_again(page):
    """The undo names the moved files and the new records of the answer."""
    page.answers = [_done([11], [10]), (200, {"text": "Undone.", "lost": 0})]
    page.locator("[data-keeper='10'] [data-trash]").click()
    page.locator(".notice > button").click()
    page.wait_for_selector("[data-keeper='10']")
    assert page.posts[1] == ("/cleanup/undo", {"trashed": [11], "kept": [10]})
    assert page.locator(".notice > button").count() == 0
    assert page.text_content("[data-said]") == "Undone."


@pytest.mark.parametrize("answer", [(500, {}), (200, {"error": "Reload the page."})])
def test_an_error_leaves_the_scene_in_place(page, answer):
    """The error stands before the scene, and the scene can be clicked again."""
    page.answers = [answer]
    page.locator("[data-keeper='10'] [data-trash]").click()
    page.wait_for_selector(".notice.error:not([hidden])")
    assert page.locator(".scene").count() == 2
    assert page.locator("[data-keeper='10']").evaluate("n => n.inert") is False


def test_a_scene_without_a_checked_shot_offers_only_keep(page):
    """Without a checked shot there is nothing to move to the trash."""
    scene = page.locator("[data-keeper='20']")
    for box in scene.locator("input").all():
        box.uncheck()
    assert scene.locator("[data-trash]").is_hidden()


def test_enter_on_a_checkbox_moves_nothing(page):
    """A browser submits a form on Enter in a checkbox; the page stops that."""
    page.locator("[value='11']").press("Enter")
    page.locator("[value='11']").press("Space")
    assert page.locator("[value='11']").is_checked() is False
    assert page.posts == []


def test_a_wrong_folder_shows_its_error(page):
    """The form of the folders stays open and names the wrong line."""
    page.answers = [(200, {"error": "No such folder: /x"})]
    page.locator(".narrow summary").click()
    page.fill("#rueckschau-folders", "/x")
    page.locator(".narrow [type=submit]").click()
    page.wait_for_selector(".narrow [role=alert]:not([hidden])")
    assert page.text_content(".narrow [role=alert]") == "No such folder: /x"
    assert page.posts == [("/folders", {"folders": "/x"})]


def test_the_folder_picker_adds_a_line(page):
    """A picked folder joins the lines of the text."""
    page.evaluate(
        "window.OC.dialogs = {filepicker: (title, done) => done('/Photos/2019')}"
    )
    page.locator(".narrow summary").click()
    page.fill("#rueckschau-folders", "/a\n")
    page.click("[data-browse]")
    assert page.input_value("#rueckschau-folders") == "/a\n/Photos/2019"


def test_a_failed_undo_can_be_tried_again(page):
    """The button stays after an error, and the files stay named."""
    page.answers = [_done([11], [10]), (500, {}), (200, {"text": "Undone.", "lost": 0})]
    page.locator("[data-keeper='10'] [data-trash]").click()
    page.locator(".notice > button").click()
    page.wait_for_selector(".notice > button:not([disabled])")
    page.locator(".notice > button").click()
    page.wait_for_selector("[data-keeper='10']")
    assert page.posts[1] == page.posts[2]
