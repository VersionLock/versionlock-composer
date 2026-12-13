<?php

declare(strict_types=1);

namespace VersionLock\Composer;

use Composer\IO\IOInterface;

/**
 * Sends the project's lockfiles and reports what VersionLock found.
 */
final class Reporter {

  /**
   * Seconds between two reads of a snapshot's state.
   */
  public int $pollEvery = 2;

  /**
   * @param \Composer\IO\IOInterface $io
   *   Where to report.
   * @param string $root
   *   The project's folder, where composer.json is.
   * @param \VersionLock\Composer\Settings $settings
   *   What to send, where.
   * @param string $version
   *   The plugin's version.
   * @param \VersionLock\Composer\Client|null $client
   *   The API client; NULL makes one from the settings.
   * @param \Closure|null $clock
   *   Returns the time; tests replace it.
   */
  public function __construct(
    private readonly IOInterface $io,
    private readonly string $root,
    private readonly Settings $settings,
    private readonly string $version,
    private ?Client $client = NULL,
    private ?\Closure $clock = NULL,
  ) {}

  /**
   * After composer install or update: sends when a token is set, never
   * fails the install, and stays quiet without a token.
   */
  public function afterInstall(): void {
    if (!$this->settings->enabled) {
      $this->io->writeError('VersionLock: switched off; nothing sent.', TRUE, IOInterface::VERBOSE);
      return;
    }
    if ($this->settings->token === NULL) {
      $this->io->writeError('VersionLock: VERSIONLOCK_TOKEN is not set; nothing sent.', TRUE, IOInterface::VERBOSE);
      return;
    }
    $this->send($this->settings->wait, 1, FALSE);
  }

  /**
   * Sends the snapshot.
   *
   * @param int $wait
   *   Seconds to wait for the result; 0 does not wait.
   * @param int $attempts
   *   How often to try when the API says to retry later.
   * @param bool $strict
   *   TRUE reports problems as errors (a command), FALSE as warnings (an
   *   install, which they must not fail).
   *
   * @return bool
   *   Whether the snapshot was sent and, if waited for, processed.
   */
  public function send(int $wait, int $attempts, bool $strict): bool {
    $problem = $this->settings->problem();
    if ($problem !== NULL) {
      return $this->fail('not sent: ' . $problem, $strict);
    }
    $body = $this->body($strict);
    if ($body === NULL) {
      return FALSE;
    }
    $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $response = $this->client()->push($json, $attempts);
    if (!$response->ok()) {
      return $this->fail('not sent: ' . $response->error(), $strict);
    }
    $id = (string) $response->body['snapshot_id'];
    $this->io->writeError(sprintf('<info>VersionLock:</info> sent %s, scope %s: snapshot %s.', implode(', ', array_column($body['files'], 'path')), $this->settings->scope, $id));
    if ($wait <= 0) {
      return TRUE;
    }
    return $this->await($id, $wait, $strict);
  }

  /**
   * The snapshot body, or NULL when there is nothing to send.
   *
   * @return array<string, mixed>|null
   */
  public function body(bool $strict): ?array {
    $files = [];
    foreach ($this->settings->files as $path) {
      $path = ltrim(str_replace('\\', '/', $path), '/');
      if ($path === '' || in_array('..', explode('/', $path), TRUE)) {
        $this->fail(sprintf('%s is not a path inside the project; skipped', $path), $strict);
        continue;
      }
      $full = $this->root . '/' . $path;
      if (!is_file($full) || !is_readable($full)) {
        $this->fail(sprintf('%s is missing; skipped', $path), $strict);
        continue;
      }
      if (filesize($full) > 32 * 1024 * 1024) {
        $this->fail(sprintf('%s is over 32 MiB; skipped', $path), $strict);
        continue;
      }
      $files[$path] = (string) file_get_contents($full);
    }
    if ($files === []) {
      $this->fail('not sent: no lockfile to send', $strict);
      return NULL;
    }
    $now = $this->clock !== NULL ? ($this->clock)() : time();
    return Payload::build($files, $this->settings->scope, $this->version, $this->settings->php ? PHP_VERSION : NULL, $now);
  }

  /**
   * Waits for a snapshot to be processed and reports the result.
   */
  private function await(string $id, int $wait, bool $strict): bool {
    $deadline = time() + $wait;
    do {
      sleep($this->pollEvery);
      $response = $this->client()->status($id, 2);
      $status = $response->body['status'] ?? NULL;
      if ($status === 'done' && is_array($response->body['result'] ?? NULL)) {
        $this->result($response->body['result']);
        return TRUE;
      }
      if ($status === 'failed') {
        $failure = $response->body['failure'] ?? [];
        return $this->fail('the snapshot failed: ' . ($failure['code'] ?? '?') . ': ' . ($failure['message'] ?? ''), $strict);
      }
      if (!$response->ok() && !$response->retryable()) {
        return $this->fail('no result: ' . $response->error(), $strict);
      }
    } while (time() + $this->pollEvery <= $deadline);
    $this->io->writeError(sprintf('VersionLock: no result within %d s; the site\'s page in VersionLock will show it.', $wait));
    return TRUE;
  }

  /**
   * Prints a result (snapshot-api.md §4).
   *
   * @param array<string, mixed> $result
   */
  private function result(array $result): void {
    $f = $result['findings'] ?? [];
    $this->io->writeError(sprintf(
      '<info>VersionLock:</info> %d packages; open findings: %d critical, %d high, %d medium, %d low, %d unknown.',
      $result['package_count'] ?? 0, $f['critical'] ?? 0, $f['high'] ?? 0, $f['medium'] ?? 0, $f['low'] ?? 0, $f['unknown'] ?? 0,
    ));
    foreach (array_slice($result['top'] ?? [], 0, 10) as $finding) {
      $fixed = $finding['fixed_in'] ?? [];
      $this->io->writeError(sprintf(
        '  %-8s %s  %s %s, %s  %s',
        $finding['severity'] ?? '',
        $finding['advisory_id'] ?? '',
        $finding['name'] ?? '',
        implode(', ', $finding['versions'] ?? []),
        $fixed === [] ? 'no fix yet' : 'fixed in ' . implode(', ', $fixed),
        $finding['summary'] ?? '',
      ));
    }
    foreach ($result['unparsed'] ?? [] as $unparsed) {
      $this->io->writeError(sprintf('  %s: not parsed (%s)', $unparsed['path'] ?? '', $unparsed['reason'] ?? ''));
    }
  }

  private function fail(string $message, bool $strict): bool {
    $this->io->writeError(sprintf($strict ? '<error>VersionLock: %s</error>' : '<warning>VersionLock: %s</warning>', $message));
    return FALSE;
  }

  private function client(): Client {
    return $this->client ??= new Client(
      $this->settings->url,
      (string) $this->settings->token,
      sprintf('%s/%s PHP/%s', Payload::COLLECTOR, $this->version, PHP_VERSION),
    );
  }

}
