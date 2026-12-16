<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Command;

use OCA\Rueckschau\Service\FeedSettings;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class User extends Command {
	public function __construct(
		private FeedSettings $settings,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rueckschau:user')
			->setDescription('Print the scopes file of a user as JSON')
			->addArgument('user', InputArgument::REQUIRED, 'User id');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		try {
			$file = $this->settings->file((string)$input->getArgument('user'));
		} catch (RuntimeException $e) {
			$output->writeln('<error>' . $e->getMessage() . '</error>');
			return 2;
		}
		$output->writeln(json_encode((object)$file, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), OutputInterface::OUTPUT_RAW);
		return 0;
	}
}
