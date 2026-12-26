<?php

declare(strict_types=1);

namespace OCA\Rueckschau\Command;

use OCA\Rueckschau\Service\Faces as FaceService;
use OCA\Rueckschau\Service\FeedSettings;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class Faces extends Command {
	public function __construct(
		private FaceService $faces,
		private FeedSettings $settings,
	) {
		parent::__construct();
	}

	protected function configure(): void {
		$this->setName('rueckschau:faces')
			->setDescription('Give the faces of the photos to the waiting tasks of Recognize');
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$count = $this->faces->answer($this->settings->users());
		$output->writeln("{$count['answered']} tasks answered, {$count['missing']} photos without a result, {$count['waiting']} tasks wait");
		return self::SUCCESS;
	}
}
