<?php

declare(strict_types=1);

namespace VersionLock\Composer;

use Composer\Plugin\Capability\CommandProvider;

/**
 * The plugin's Composer commands.
 */
final class Commands implements CommandProvider {

  public function getCommands(): array {
    return [new PushCommand()];
  }

}
