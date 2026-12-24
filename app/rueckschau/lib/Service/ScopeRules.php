<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

class ScopeRules {
	public const FIELDS = ['name', 'by', 'min_photos', 'share'];
	public const BYS = ['year', 'trip', 'place'];
	public const MAX_SCOPES = 50;
	public const MAX_NAME = 32;
	public const DEFAULT = [
		['name' => 'year', 'by' => 'year', 'min_photos' => 1, 'share' => 10],
		['name' => 'trips', 'by' => 'trip', 'min_photos' => 20, 'share' => 25],
		['name' => 'places', 'by' => 'place', 'min_photos' => 20, 'share' => 25],
	];

	/**
	 * Check the content of a scopes file with the rules of the engine.
	 *
	 * @return array<string, string> the errors by place: a key, or scopes.<row>
	 */
	public static function check(mixed $content): array {
		if ($content === []) {
			return [];
		}
		if (!is_array($content) || array_keys($content) !== ['scopes']) {
			return ['file' => 'the scopes file must hold only the key scopes'];
		}
		return self::scopes($content['scopes']);
	}

	/**
	 * Build the scopes file from the fields of the settings form. A row with
	 * an empty name is left out. A number field keeps its text when it is
	 * not a number, so that the check names it.
	 *
	 * @param array<string, mixed> $form name, by, min_photos and share as lists
	 * @return array<string, mixed>
	 */
	public static function fromForm(array $form): array {
		$column = static fn (string $key): array => is_array($form[$key] ?? null) ? array_values($form[$key]) : [];
		$columns = array_combine(self::FIELDS, array_map($column, self::FIELDS));
		$scopes = [];
		foreach ($columns['name'] as $row => $name) {
			$name = trim(is_string($name) ? $name : '');
			if ($name === '') {
				continue;
			}
			$scope = ['name' => $name];
			foreach (array_slice(self::FIELDS, 1) as $field) {
				$value = $columns[$field][$row] ?? '';
				$value = trim(is_string($value) ? $value : '');
				$scope[$field] = in_array($field, ['min_photos', 'share'], true) && preg_match('/^[0-9]{1,9}$/D', $value) ? (int)$value : $value;
			}
			$scopes[] = $scope;
		}
		return ['scopes' => $scopes];
	}

	/**
	 * @return array<string, string>
	 */
	private static function scopes(mixed $scopes): array {
		if (!is_array($scopes) || !array_is_list($scopes) || count($scopes) < 1 || count($scopes) > self::MAX_SCOPES) {
			return ['scopes' => 'a list of 1 to ' . self::MAX_SCOPES . ' scopes'];
		}
		$errors = [];
		$names = [];
		foreach ($scopes as $row => $scope) {
			$error = self::scope($scope);
			if ($error === null && in_array($scope['name'], $names, true)) {
				$error = 'two scopes have the name ' . $scope['name'];
			}
			if ($error !== null) {
				$errors["scopes.$row"] = $error;
			}
			$names[] = is_array($scope) ? ($scope['name'] ?? null) : null;
		}
		return $errors;
	}

	private static function scope(mixed $scope): ?string {
		if (!is_array($scope)) {
			return 'a scope needs the keys ' . implode(', ', self::FIELDS);
		}
		$keys = array_map('strval', array_keys($scope));
		sort($keys);
		$want = self::FIELDS;
		sort($want);
		return match (true) {
			$keys !== $want => 'a scope needs exactly the keys ' . implode(', ', self::FIELDS),
			!is_string($scope['name']) || !preg_match('/^[a-z0-9_-]+$/D', $scope['name']) => 'the name takes only a-z, 0-9, _ and -',
			strlen($scope['name']) > self::MAX_NAME => 'the name has at most ' . self::MAX_NAME . ' characters',
			!in_array($scope['by'], self::BYS, true) => 'the grouping must be year, trip or place',
			!is_int($scope['min_photos']) || $scope['min_photos'] < 1 => 'the minimum of photos must be 1 or more',
			!is_int($scope['share']) || $scope['share'] < 1 || $scope['share'] > 100 => 'the share must be in 1..100',
			default => null,
		};
	}
}
