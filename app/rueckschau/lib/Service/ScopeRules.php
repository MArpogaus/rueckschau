<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Service;

class ScopeRules {
	public const FIELDS = ['name', 'by', 'min_photos', 'size', 'spread'];
	public const BYS = ['year', 'trip', 'month', 'place'];
	public const SPREADS = ['top', 'days'];
	public const KEYS = ['scopes', 'book_years', 'assisted_years'];
	public const MAX_SCOPES = 50;
	public const MAX_NAME = 32;
	public const MAX_SIZE = 500;
	public const MAX_YEARS = 100;
	public const DEFAULT = [
		['name' => 'year', 'by' => 'year', 'min_photos' => 1, 'size' => 200, 'spread' => 'top'],
		['name' => 'trips', 'by' => 'trip', 'min_photos' => 20, 'size' => 40, 'spread' => 'days'],
		['name' => 'months', 'by' => 'month', 'min_photos' => 100, 'size' => 20, 'spread' => 'days'],
		['name' => 'places', 'by' => 'place', 'min_photos' => 50, 'size' => 20, 'spread' => 'top'],
	];

	/**
	 * Check the content of a scopes file with the rules of the engine.
	 *
	 * @return array<string, string> the errors by place: a key, or scopes.<row>
	 */
	public static function check(mixed $content): array {
		if (!is_array($content) || ($content !== [] && array_is_list($content))) {
			return ['file' => 'the scopes file must be a mapping'];
		}
		$other = array_diff(array_map('strval', array_keys($content)), self::KEYS);
		if ($other !== []) {
			return ['file' => 'unknown key ' . reset($other)];
		}
		$errors = [];
		if (array_key_exists('scopes', $content)) {
			$errors += self::scopes($content['scopes']);
		}
		foreach (['book_years', 'assisted_years'] as $key) {
			if (array_key_exists($key, $content) && !self::years($content[$key])) {
				$errors[$key] = 'a list of at most ' . self::MAX_YEARS . ' unique years of 4 digits';
			}
		}
		return $errors;
	}

	/**
	 * Build the scopes file from the fields of the settings form. A row with
	 * an empty name is left out. A number field keeps its text when it is
	 * not a number, so that the check names it.
	 *
	 * @param array<string, mixed> $form name, by, min_photos, size and spread as lists, book_years and assisted_years as text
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
				$scope[$field] = in_array($field, ['min_photos', 'size'], true) && preg_match('/^[0-9]{1,9}$/D', $value) ? (int)$value : $value;
			}
			$scopes[] = $scope;
		}
		$content = ['scopes' => $scopes];
		foreach (['book_years', 'assisted_years'] as $key) {
			$text = trim(is_string($form[$key] ?? null) ? $form[$key] : '');
			if ($text !== '') {
				$years = preg_split('/[\s,]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
				$content[$key] = array_map(static fn (string $y): int|string => preg_match('/^[0-9]{4}$/D', $y) ? (int)$y : $y, $years);
			}
		}
		return $content;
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
			!in_array($scope['by'], self::BYS, true) => 'the grouping must be year, trip, month or place',
			!is_int($scope['min_photos']) || $scope['min_photos'] < 1 => 'the minimum of photos must be 1 or more',
			!is_int($scope['size']) || $scope['size'] < 1 || $scope['size'] > self::MAX_SIZE => 'the size must be in 1..' . self::MAX_SIZE,
			!in_array($scope['spread'], self::SPREADS, true) => 'the spread must be top or days',
			default => null,
		};
	}

	private static function years(mixed $years): bool {
		if (!is_array($years) || !array_is_list($years) || count($years) > self::MAX_YEARS) {
			return false;
		}
		foreach ($years as $year) {
			if (!is_int($year) || $year < 1000 || $year > 9999) {
				return false;
			}
		}
		return count(array_unique($years)) === count($years);
	}
}
