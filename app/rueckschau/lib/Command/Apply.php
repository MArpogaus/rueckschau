<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Command;

use OCA\Rueckschau\Service\ApplyService;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Apply extends Command {
	public const TAG = '/^rueckschau-[0-9]{4}$/D';
	public const MAX_IDS = 500;

	public function __construct(
		private ApplyService $service,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rueckschau:apply')
			->setDescription('Make the tag rueckschau-<year> hold the file ids from stdin')
			->addArgument('user', InputArgument::REQUIRED, 'User id of the owner of the files')
			->addArgument('tag', InputArgument::REQUIRED, 'Tag name, rueckschau-<year>');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$tag = (string)$input->getArgument('tag');
		if (!preg_match(self::TAG, $tag)) {
			$output->writeln('<error>tag must match rueckschau-<year></error>');
			return 2;
		}
		try {
			$ids = self::ids((string)file_get_contents('php://stdin'));
		} catch (RuntimeException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 2;
		}
		$done = $this->service->setTag((string)$input->getArgument('user'), $tag, $ids);
		$output->writeln("{$done['added']} added, {$done['removed']} removed, {$done['notChanged']} not changed");
		return 0;
	}

	/**
	 * @return int[] the file ids of stdin: digits only, one per line, 1 to MAX_IDS
	 */
	public static function ids(string $raw): array {
		if ($raw === '') {
			throw new RuntimeException('no file ids on stdin');
		}
		$lines = explode("\n", preg_replace('/\n\z/', '', $raw));
		if (count($lines) > self::MAX_IDS) {
			throw new RuntimeException('more than ' . self::MAX_IDS . ' file ids');
		}
		foreach ($lines as $line) {
			if (!preg_match('/^[0-9]+$/D', $line)) {
				throw new RuntimeException('each line must be a file id (digits only)');
			}
		}
		return array_map('intval', $lines);
	}
}
