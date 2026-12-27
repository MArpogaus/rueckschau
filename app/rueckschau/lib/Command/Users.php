<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Command;

use OCA\Rueckschau\Service\UserSettings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Users extends Command {
	public function __construct(
		private UserSettings $settings,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rueckschau:users')
			->setDescription('List the enabled users who turned Rückschau on, one per line');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		foreach ($this->settings->users() as $uid) {
			$output->writeln($uid, OutputInterface::OUTPUT_RAW);
		}
		return 0;
	}
}
