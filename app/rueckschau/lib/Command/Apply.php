<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Command;

use OCA\Rueckschau\Service\ApplyService;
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
		$raw = (string)file_get_contents('php://stdin');
		if ($raw === '') {
			$output->writeln('<error>no file ids on stdin</error>');
			return 2;
		}
		$lines = explode("\n", preg_replace('/\n\z/', '', $raw));
		if (count($lines) > self::MAX_IDS) {
			$output->writeln('<error>more than ' . self::MAX_IDS . ' file ids</error>');
			return 2;
		}
		foreach ($lines as $line) {
			if (!preg_match('/^[0-9]+$/D', $line)) {
				$output->writeln('<error>each line must be a file id (digits only)</error>');
				return 2;
			}
		}
		$done = $this->service->setTag((string)$input->getArgument('user'), $tag, array_map('intval', $lines));
		$output->writeln("{$done['added']} added, {$done['removed']} removed, {$done['notChanged']} not changed");
		return 0;
	}
}
