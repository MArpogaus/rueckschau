"""The answers to the face tasks of Recognize. Needs the php command."""

from conftest import LIB, REPO, needs_php, php_call

pytestmark = needs_php
FILES = [
    REPO / "test" / "stubs.php",
    LIB / "TaskProcessing" / "Provider.php",
    LIB / "TaskProcessing" / "FaceProvider.php",
    LIB / "Service" / "Faces.php",
]
RUNNER = """
$users = new class implements OCP\\IUserManager {
    public function get(string $name): OCP\\IUser {
        return new class($name) implements OCP\\IUser {
            public function __construct(public string $name) {}
        };
    }
};
$tasks = new class($input['days']) implements OCP\\TaskProcessing\\IManager {
    public ?array $output = null;
    public function __construct(private int $days) {}
    public function getNextScheduledTasks(array $types, array $seen, int $most): array {
        $at = time() - $this->days * 86400 - 1;
        return $seen ? [] : [new OCP\\TaskProcessing\\Task(1, [7], $at)];
    }
    public function setTaskResult(int $id, ?string $error, array $result): void {
        $this->output = array_map(json_decode(...), $result['output']);
    }
};
$faces = new OCA\\Rueckschau\\Service\\Faces(
    $tasks,
    $users,
    new OCA\\Rueckschau\\Service\\Exchange($input['scores']),
    new OCA\\Rueckschau\\Service\\Photos(),
);
$count = $faces->answer(['ada', 'bob']);
echo json_encode([$count, $tasks->output]);
"""


def _answer(scores, days=0):
    """Return the counts and the output; ``scores`` has the faces of photo 7."""
    return php_call(RUNNER, {"scores": scores, "days": days}, *FILES)


def test_a_photo_that_two_users_can_open_has_its_faces_once():
    count, output = _answer({"ada": [0.9], "bob": [0.8]})
    assert count == {"answered": 1, "waiting": 0, "missing": 0}
    assert [face["score"] for face in output] == [0.9]


def test_a_photo_without_faces_gets_an_empty_answer():
    assert _answer({"ada": []}) == [{"answered": 1, "waiting": 0, "missing": 0}, [None]]


def test_a_task_waits_three_days_for_the_step_for_the_faces():
    assert _answer({}) == [{"answered": 0, "waiting": 1, "missing": 0}, None]
    assert _answer({}, days=3)[0] == {"answered": 1, "waiting": 0, "missing": 1}
