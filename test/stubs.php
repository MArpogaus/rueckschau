<?php

namespace OCP {
	interface IUser {
	}
	interface IUserManager {
	}
}

namespace OCP\TaskProcessing {
	interface IManager {
	}
	interface IProvider {
	}
	class Task {
		public function __construct(private int $id, private array $files, private int $at) {
		}
		public function getId(): int {
			return $this->id;
		}
		public function getInput(): array {
			return ['input' => $this->files];
		}
		public function getScheduledAt(): int {
			return $this->at;
		}
	}
}

namespace OCA\Rueckschau\Service {
	class Photos {
		public function versions(string $user): array {
			return [7 => 'new'];
		}
	}
	class Exchange {
		public function __construct(private array $scores) {
		}
		public function hasFaces(object $user): bool {
			return isset($this->scores[$user->name]);
		}
		public function faces(object $user): iterable {
			foreach ($this->scores[$user->name] ?? [] as $score) {
				yield 7 => ['x' => 0, 'y' => 0, 'width' => 0.2, 'height' => 0.2, 'yaw' => 0, 'score' => $score, 'vector' => base64_encode(pack('g*', 0.5))];
			}
		}
	}
}
