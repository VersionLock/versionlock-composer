<?php

declare(strict_types=1);

namespace VersionLock\Composer;

/**
 * Where and what to send: the environment first, then composer.json's
 * extra.versionlock.
 *
 * The token is read only from VERSIONLOCK_TOKEN, never from composer.json,
 * which is committed. Without it nothing is sent: a developer's own
 * composer install stays quiet.
 */
final class Settings {

  public const DEFAULT_URL = 'https://versionlock.com/api/v1';

  /**
   * @param string|null $token
   *   The site's token, or NULL when none is set.
   * @param string $url
   *   The API address.
   * @param string $scope
   *   "deployed" or "repository".
   * @param list<string> $files
   *   Lockfiles to send, relative to the project.
   * @param bool $php
   *   Whether to report the PHP version Composer runs on.
   * @param int $wait
   *   Seconds to wait for the result after an install; 0 does not wait.
   * @param bool $enabled
   *   FALSE when switched off in composer.json or VERSIONLOCK_DISABLE.
   */
  public function __construct(
    public readonly ?string $token,
    public readonly string $url,
    public readonly string $scope,
    public readonly array $files,
    public readonly bool $php,
    public readonly int $wait,
    public readonly bool $enabled,
  ) {}

  /**
   * Reads the settings.
   *
   * @param array<string, mixed> $extra
   *   The root package's extra.
   * @param callable(string): (string|false) $env
   *   Reads the environment, as getenv() does.
   */
  public static function read(array $extra, callable $env): self {
    $own = is_array($extra['versionlock'] ?? NULL) ? $extra['versionlock'] : [];
    $get = static fn(string $name): ?string => is_string($v = $env($name)) && trim($v) !== '' ? trim($v) : NULL;

    $files = ['composer.lock'];
    if (isset($own['files']) && is_array($own['files'])) {
      $files = array_values(array_filter($own['files'], 'is_string'));
    }
    $disabled = in_array(strtolower((string) $get('VERSIONLOCK_DISABLE')), ['1', 'true', 'yes'], TRUE);
    return new self(
      token: $get('VERSIONLOCK_TOKEN'),
      url: rtrim($get('VERSIONLOCK_URL') ?? (is_string($own['url'] ?? NULL) ? $own['url'] : self::DEFAULT_URL), '/'),
      scope: $get('VERSIONLOCK_SCOPE') ?? (is_string($own['scope'] ?? NULL) ? $own['scope'] : 'deployed'),
      files: $files,
      php: ($own['php'] ?? TRUE) !== FALSE,
      wait: max(0, (int) ($own['wait'] ?? 0)),
      enabled: !$disabled && ($own['enabled'] ?? TRUE) !== FALSE,
    );
  }

  /**
   * What is wrong with the settings, or NULL when they can be used.
   */
  public function problem(): ?string {
    if ($this->token === NULL) {
      return 'VERSIONLOCK_TOKEN is not set';
    }
    if (!preg_match('/^vls_[A-Za-z0-9_-]{43}$/', $this->token)) {
      return 'VERSIONLOCK_TOKEN is not a site token: one starts with vls_ and has 47 characters';
    }
    if (!in_array($this->scope, ['deployed', 'repository'], TRUE)) {
      return sprintf('the scope is deployed or repository, not "%s"', $this->scope);
    }
    $parts = parse_url($this->url);
    $host = is_array($parts) ? ($parts['host'] ?? '') : '';
    $local = in_array($host, ['localhost', '127.0.0.1', '[::1]'], TRUE);
    if ($host === '' || !(($parts['scheme'] ?? '') === 'https' || (($parts['scheme'] ?? '') === 'http' && $local))) {
      return sprintf('the API address must use https: %s', $this->url);
    }
    if (isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
      return 'the API address must not carry credentials, a query or a fragment';
    }
    if ($this->files === []) {
      return 'extra.versionlock.files names no file';
    }
    return NULL;
  }

}
