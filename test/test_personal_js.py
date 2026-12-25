"""The settings form in a browser: the template and personal.js, no Nextcloud.

Needs php, the python package playwright and a Chromium. Set
RUECKSCHAU_BROWSER to the path of a Chromium that playwright does not manage.
"""

import json
import os
import urllib.parse

import pytest
from conftest import REPO, needs_php, php_call

sync_api = pytest.importorskip("playwright.sync_api")
pytestmark = needs_php
APP = REPO / "app" / "rueckschau"
RENDER = """
function style($app, $name) {}
function script($app, $name) {}
function p($text) { echo htmlspecialchars((string) $text, ENT_QUOTES); }
$_ = $input['vars'];
ob_start();
include $input['file'];
echo json_encode(ob_get_clean());
"""
DEFAULT_ROWS = [
    {"name": "year", "by": "year", "min_photos": "1", "share": "10"},
    {"name": "trips", "by": "trip", "min_photos": "20", "share": "25"},
    {"name": "places", "by": "place", "min_photos": "20", "share": "25"},
    {"name": "people", "by": "people", "min_photos": "20", "share": "10"},
]
ADA = {"names": "Ada", "value": '["Ada"]', "on": False, "photos": 3}
VARS = {
    "people": [ADA],
    "groups": [],
    "on": True,
    "rows": DEFAULT_ROWS,
    "bys": ["year", "trip", "place", "people"],
    "max_name": 32,
    "action": "/apps/rueckschau/settings",
    "feed": "/feed",
    "requesttoken": "token-123",
}
BAD = {"errors": {"scopes.1": "two scopes have the name trips"}}


@pytest.fixture(scope="module")
def document():
    payload = {"vars": VARS, "file": str(APP / "templates" / "personal.php")}
    form = php_call(RENDER, payload)
    script = (APP / "js" / "personal.js").read_text()
    return f"<!doctype html><body>{form}<script>{script}</script></body>"


@pytest.fixture
def page(document):
    path = os.environ.get("RUECKSCHAU_BROWSER") or None
    with sync_api.sync_playwright() as pw:
        browser = pw.chromium.launch(executable_path=path)
        page = browser.new_page()
        page.posts = []
        page.answer = (200, {"errors": []})

        def route(handler):
            request = handler.request
            if request.method == "GET":
                handler.fulfill(body=document, content_type="text/html")
                return
            body = urllib.parse.parse_qs(request.post_data, keep_blank_values=True)
            page.posts.append(body)
            status, body = page.answer
            handler.fulfill(status=status, body=json.dumps(body))

        page.route("http://nc.test/**", route)
        page.goto("http://nc.test/settings")
        yield page
        browser.close()


def _names(page):
    return page.eval_on_selector_all("[name='name[]']", "n => n.map(i => i.value)")


def test_a_failed_save_keeps_the_rows_and_marks_the_entry(page):
    """The entered rows stay, the error stands beside its row and is announced."""
    page.fill("fieldset:nth-of-type(1) [name='name[]']", "")
    page.fill("fieldset:nth-of-type(3) [name='name[]']", "trips")
    page.answer = (422, BAD)
    page.click("button[type=submit]")
    page.wait_for_selector("[data-failed] p")
    assert _names(page) == ["", "trips", "trips", "people"]
    assert (
        page.text_content("[data-failed]")
        == "Nothing is saved. Fix the marked entries."
    )
    assert page.get_attribute("[data-failed]", "role") == "alert"
    assert (
        page.text_content("fieldset:nth-of-type(3) .error") == BAD["errors"]["scopes.1"]
    )
    assert page.locator(".error").count() == 2
    assert page.locator("button[type=submit]").is_enabled()
    [post] = page.posts
    assert post["requesttoken"] == ["token-123"]
    assert post["name[]"] == ["", "trips", "trips", "people"]


def test_the_next_save_clears_the_old_marks_and_says_saved(page):
    """A good save removes the marks; the status region says what happened."""
    page.fill("fieldset:nth-of-type(3) [name='name[]']", "trips")
    page.answer = (422, BAD)
    page.click("button[type=submit]")
    page.wait_for_selector("fieldset .error")
    page.fill("fieldset:nth-of-type(3) [name='name[]']", "places")
    page.answer = (200, {"errors": []})
    page.click("button[type=submit]")
    page.wait_for_selector("[data-saved] p")
    assert page.locator(".error").count() == 0
    assert page.text_content("[data-saved]") == (
        "Saved. The next night uses these settings."
    )
    assert page.get_attribute("[data-saved]", "role") == "status"


def test_a_page_that_does_not_answer_gets_a_message_and_keeps_the_rows(page):
    """A reply that is no JSON shows the same alert place and loses nothing."""
    page.fill("fieldset:nth-of-type(2) [name='name[]']", "mine")
    page.answer = (500, "<html>")
    page.click("button[type=submit]")
    page.wait_for_selector("[data-failed] p")
    assert page.text_content("[data-failed]") == (
        "Nextcloud did not answer. Try to save again."
    )
    assert _names(page) == ["year", "mine", "places", "people"]


def test_a_new_group_shows_after_the_page_loads_again(page):
    """The saved groups come from the server, so the page reloads and says saved."""
    page.click("summary:has-text('New group')")
    page.check("[name='group[]']")
    page.click("button[type=submit]")
    page.wait_for_selector("[data-saved] p")
    assert page.text_content("[data-saved]").startswith("Saved.")
    assert page.locator("[name='group[]']:checked").count() == 0
    assert len(page.posts) == 1
