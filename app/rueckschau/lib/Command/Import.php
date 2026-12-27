<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Command;

use OCA\Rueckschau\Service\Exchange;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Import extends Command {
	public function __construct(
		private Exchange $exchange,
		private IUserManager $users,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rueckschau:import')
			->setDescription('Read the grades of a user from photosieve')
			->addArgument('user', InputArgument::REQUIRED, 'User id');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$user = $this->users->get((string)$input->getArgument('user'));
		if ($user === null) {
			$output->writeln('<error>no such user</error>');
			return self::INVALID;
		}
		$output->writeln($this->exchange->import($user) . ' photos');
		return self::SUCCESS;
	}
}
