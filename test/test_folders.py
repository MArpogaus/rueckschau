"""The protected folders: how a stored value reads and which paths it covers.

Runs the class with stand-ins for the Nextcloud types. Needs php.
"""

import json

import pytest
from conftest import LIB, needs_php, php_call

pytestmark = needs_php
FILE = LIB / "Service" / "Folders.php"
RUNNER = """
eval('namespace OCP { interface IAppConfig {
    function getValueString(string $app, string $key, string $default = ""): string;
    function setValueString(string $app, string $key, string $value): bool;
} interface IUserManager {} interface IDBConnection {} }
namespace OCP\\\\Config { interface IUserConfig {} }
namespace OCP\\\\Files { interface IRootFolder {} }');
use OCA\\Rueckschau\\Service\\Folders;
use OCP\\Config\\IUserConfig;
use OCP\\IAppConfig;
use OCP\\IDBConnection;
use OCP\\IUserManager;
use OCP\\Files\\IRootFolder;
$config = new class($input['stored']) implements IAppConfig {
    public function __construct(public string $value) {}
    public function getValueString(string $a, string $k, string $d = ''): string {
        return $this->value;
    }
    public function setValueString(string $a, string $k, string $v): bool {
        $this->value = $v;
        return true;
    }
};
$folders = new Folders(
    $config, new class implements IUserConfig {}, new class implements IDBConnection {},
    new class implements IUserManager {}, new class implements IRootFolder {}
);
if ($input['lines'] !== null) {
    $folders->set($input['lines']);
}
$all = $folders->all();
echo json_encode([
    'stored' => $config->value,
    'all' => $all,
    'inside' => Folders::inside(array_filter($input['paths']), $all),
    'covers' => array_map(static fn ($p) => Folders::covers($p, $all), $input['paths']),
]);
"""
DECOMPOSED = "/zz/pru\u0308f/"


def _run(stored="[]", lines=None, paths=()):
    payload = {"stored": stored, "lines": lines, "paths": list(paths)}
    return php_call(RUNNER, payload, FILE)


@pytest.mark.parametrize(
    ("lines", "want"),
    [
        (DECOMPOSED + "\n", ["/zz/prüf"]),
        ("/", ["/"]),
        ("/a/../b", ["/"]),
        ("/a\r\n\n  \n/b/\n", ["/a", "/b"]),
    ],
    ids=["umlaut", "all", "dots", "blank-lines"],
)
def test_the_admin_form_is_stored_and_read_back_clean(lines, want):
    """The form value keeps its lines; the read gives clean prefixes."""
    assert _run(lines=lines)["all"] == want


@pytest.mark.parametrize(
    ("stored", "want"),
    [
        ("[]", []),
        (json.dumps([" ZZ//pru\u0308f/"]), ["/ZZ/prüf"]),
        (json.dumps([["/a"]]), ["/"]),
        ("/a", ["/"]),
        ("", ["/"]),
        ("null", ["/"]),
    ],
    ids=["empty", "occ", "occ-list", "occ-text", "occ-blank", "occ-null"],
)
def test_a_value_that_is_no_list_of_plain_paths_protects_all(stored, want):
    """A stored value that does not read as a list of paths protects the root."""
    assert _run(stored=stored)["all"] == want


def test_the_form_keeps_one_line_per_folder():
    """The stored text is a JSON list of the non-blank lines."""
    stored = _run(lines="/a\n\n/b c\n")["stored"]
    assert json.loads(stored) == ["/a", "/b c"]


@pytest.mark.parametrize(
    ("folder", "path", "covered"),
    [
        ("/zz", "/zz/a.jpg", True),
        ("/ZZ", "/zz/a.jpg", True),
        ("/zz", "/zzz/a.jpg", False),
        ("/zz/prüf", "/zz/PRÜF/a.jpg", True),
        ("/", "/any/a.jpg", True),
        ("/zz", None, True),
        ("/zz/b", "/zz/a.jpg", False),
    ],
)
def test_a_path_is_covered_by_a_folder_prefix_without_case(folder, path, covered):
    """A prefix covers whole names only, with any case; an unknown path stays."""
    assert _run(stored=json.dumps([folder]), paths=[path])["covers"] == [covered]


def test_files_are_inside_by_the_path_of_their_folder():
    """A file is inside when its folder is a chosen one or below it."""
    found = _run(stored='["/zz"]', paths=["/zz", "/ZZ/a", "/zzz", "/"])["inside"]
    assert found == ["/zz", "/ZZ/a"]


def test_no_folder_covers_nothing_but_an_unknown_path():
    """Without folders only a path that cannot be told is kept."""
    assert _run(paths=["/a.jpg", None])["covers"] == [False, True]
