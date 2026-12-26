<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Command;

use OCA\Rueckschau\Service\Exchange;
use OCP\IUserManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Export extends Command {
	private const NO_PHOTOS = 3;

	public function __construct(
		private Exchange $exchange,
		private IUserManager $users,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rueckschau:export')
			->setDescription('Write the photos of a user for photosieve')
			->addArgument('user', InputArgument::REQUIRED, 'User id')
			->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Most previews of new photos in one run', '3000');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$user = $this->users->get((string)$input->getArgument('user'));
		if ($user === null) {
			$output->writeln('<error>no such user</error>');
			return self::INVALID;
		}
		$count = $this->exchange->export($user, (int)$input->getOption('limit'));
		$output->writeln("{$count['photos']} photos, {$count['previews']} new previews, {$count['faces']} named faces");
		return $count['photos'] ? self::SUCCESS : self::NO_PHOTOS;
	}
}
