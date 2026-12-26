<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Controller;

use OCA\Rueckschau\Service\Refusal;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * What the controllers of the pages share.
 */
abstract class Api extends Controller {
	private const MAX = 10000;

	public function __construct(
		string $appName,
		IRequest $request,
		private IUserSession $session,
	) {
		parent::__construct($appName, $request);
	}

	/**
	 * The result of the work. A refusal has the status 200, because a proxy can
	 * replace the content of an error status and block the user after some.
	 *
	 * @param \Closure(): array $work
	 */
	protected function answer(\Closure $work): JSONResponse {
		try {
			return new JSONResponse($work());
		} catch (Refusal $e) {
			return new JSONResponse(['error' => ucfirst(Refusal::WHY[$e->why]) . '.']);
		}
	}

	/**
	 * @return list<int> the numbers of a request, each one once
	 */
	protected static function whole(array $values): array {
		return array_slice(array_values(array_unique(array_map('intval', array_filter($values, 'is_scalar')))), 0, self::MAX);
	}

	protected function userId(): string {
		return $this->session->getUser()->getUID();
	}
}
