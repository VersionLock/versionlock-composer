<?php

declare(strict_types=1);

namespace VersionLock\Composer;

use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\Factory;
use Composer\InstalledVersions;
use Composer\IO\IOInterface;
use Composer\Plugin\Capability\CommandProvider;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginInterface;
use Composer\Script\ScriptEvents;

/**
 * Reports the project's composer.lock to VersionLock after composer install
 * and update, when VERSIONLOCK_TOKEN is set.
 */
final class Plugin implements PluginInterface, EventSubscriberInterface, Capable {

  private Composer $composer;

  private IOInterface $io;

  public function activate(Composer $composer, IOInterface $io): void {
    $this->composer = $composer;
    $this->io = $io;
  }

  public function deactivate(Composer $composer, IOInterface $io): void {}

  public function uninstall(Composer $composer, IOInterface $io): void {}

  public static function getSubscribedEvents(): array {
    return [
      ScriptEvents::POST_INSTALL_CMD => 'afterInstall',
      ScriptEvents::POST_UPDATE_CMD => 'afterInstall',
    ];
  }

  public function getCapabilities(): array {
    return [CommandProvider::class => Commands::class];
  }

  /**
   * Sends the lockfile. Nothing here may fail the install.
   */
  public function afterInstall(): void {
    try {
      self::reporter($this->composer, $this->io)->afterInstall();
    }
    catch (\Throwable $e) {
      $this->io->writeError('<warning>VersionLock: not sent: ' . $e->getMessage() . '</warning>');
    }
  }

  /**
   * A reporter for the root project.
   */
  public static function reporter(Composer $composer, IOInterface $io): Reporter {
    $file = Factory::getComposerFile();
    $root = dirname((string) (realpath($file) ?: $file));
    $settings = Settings::read($composer->getPackage()->getExtra(), static fn(string $name): string|false => getenv($name));
    return new Reporter($io, $root, $settings, self::version());
  }

  /**
   * The plugin's own version, as the project installed it.
   */
  public static function version(): string {
    try {
      return (string) InstalledVersions::getPrettyVersion('versionlock/composer-plugin');
    }
    catch (\Throwable) {
      return 'dev';
    }
  }

}
