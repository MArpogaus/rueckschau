<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Command;

use OCA\Rueckschau\Service\ApplyService;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Albums extends Command {
	public function __construct(
		private ApplyService $service,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rueckschau:albums')
			->setDescription('Make the albums of the year and trip picks of a year (ids on stdin): the year and one per trip')
			->addArgument('user', InputArgument::REQUIRED, 'User id of the owner of the files')
			->addArgument('year', InputArgument::REQUIRED, 'Year, 4 digits');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$year = (string)$input->getArgument('year');
		if (!preg_match('/^[0-9]{4}$/D', $year)) {
			$output->writeln('<error>year must have 4 digits</error>');
			return 2;
		}
		try {
			$ids = Apply::ids((string)file_get_contents('php://stdin'), 2 * Apply::MAX_IDS);
			$done = $this->service->setAlbums((string)$input->getArgument('user'), $year, $ids);
		} catch (RuntimeException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 2;
		}
		$output->writeln("{$done['albums']} albums, {$done['added']} added, {$done['removed']} removed, {$done['skipped']} skipped");
		return 0;
	}
}
