<?php

declare(strict_types=1);

namespace VersionLock\Composer;

use Composer\Command\BaseCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * composer versionlock: sends the lockfiles now and prints the result.
 */
final class PushCommand extends BaseCommand {

  protected function configure(): void {
    $this
      ->setName('versionlock')
      ->setDescription('Sends composer.lock to VersionLock and prints what it found')
      ->addOption('wait', NULL, InputOption::VALUE_REQUIRED, 'Seconds to wait for the result; 0 sends and stops', '60')
      ->addOption('dry-run', NULL, InputOption::VALUE_NONE, 'Print the snapshot and send nothing')
      ->setHelp(<<<'HELP'
Sends the project's lockfiles to VersionLock as a snapshot of one site,
waits for the result and prints it. The site's token is read from
VERSIONLOCK_TOKEN. Settings are in composer.json, under extra.versionlock.
HELP);
  }

  protected function execute(InputInterface $input, OutputInterface $output): int {
    $composer = method_exists($this, 'requireComposer') ? $this->requireComposer() : $this->getComposer();
    $reporter = Plugin::reporter($composer, $this->getIO());
    if ($input->getOption('dry-run')) {
      $body = $reporter->body(TRUE);
      if ($body === NULL) {
        return 1;
      }
      $output->writeln(json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
      return 0;
    }
    return $reporter->send(max(0, (int) $input->getOption('wait')), 3, TRUE) ? 0 : 1;
  }

}
