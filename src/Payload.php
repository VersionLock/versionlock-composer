<?php

declare(strict_types=1);

namespace VersionLock\Composer;

/**
 * Builds a snapshot body (snapshot-api.md §3.2, contract 1).
 *
 * Plain PHP with no Composer classes, so VersionLock's own tests can check
 * the body against its validator.
 */
final class Payload {

  public const CONTRACT = 1;

  public const COLLECTOR = 'versionlock-composer';

  /**
   * Frameworks a lockfile names, in the order they are looked for, with
   * their endoflife.date product: a Drupal site also has Symfony packages.
   */
  private const PLATFORMS = [
    'drupal/core' => 'drupal',
    'laravel/framework' => 'laravel',
    'symfony/framework-bundle' => 'symfony',
  ];

  /**
   * The snapshot.
   *
   * @param array<string, string> $files
   *   File contents by path, relative to the project, with "/".
   * @param string $scope
   *   "deployed" or "repository".
   * @param string $version
   *   The plugin's version.
   * @param string|null $php
   *   The PHP version to report, or NULL for none.
   * @param int $now
   *   The time it was read.
   *
   * @return array<string, mixed>
   */
  public static function build(array $files, string $scope, string $version, ?string $php, int $now): array {
    $runtime = [];
    if ($php !== NULL && preg_match('/^\d+\.\d+(\.\d+)?/', $php, $m)) {
      $runtime[] = ['product' => 'php', 'version' => $m[0]];
    }
    $body = [
      'contract' => self::CONTRACT,
      'scope' => $scope,
      'collected_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
      'collector' => ['name' => self::COLLECTOR, 'version' => self::version($version)],
      'files' => [],
      'packages' => [],
      'runtime' => $runtime,
      'platform' => NULL,
    ];
    foreach ($files as $path => $content) {
      $body['files'][] = ['path' => $path, 'content' => $content];
    }
    if (isset($files['composer.lock'])) {
      $body['platform'] = self::platform($files['composer.lock']);
    }
    return $body;
  }

  /**
   * The framework a composer.lock is built on, as {product, version}.
   *
   * @return array{product: string, version: string}|null
   */
  public static function platform(string $lock): ?array {
    $data = json_decode($lock, TRUE);
    if (!is_array($data)) {
      return NULL;
    }
    $versions = [];
    foreach ($data['packages'] ?? [] as $package) {
      if (is_array($package) && is_string($package['name'] ?? NULL) && is_string($package['version'] ?? NULL)) {
        $versions[strtolower($package['name'])] = ltrim($package['version'], 'v');
      }
    }
    foreach (self::PLATFORMS as $name => $product) {
      if (isset($versions[$name]) && preg_match('/^\d+\.\d+(\.\d+)?$/', $versions[$name])) {
        return ['product' => $product, 'version' => $versions[$name]];
      }
    }
    return NULL;
  }

  /**
   * A collector version the API accepts: 1 to 32 characters.
   */
  private static function version(string $version): string {
    $version = trim($version);
    return $version === '' ? 'dev' : substr($version, 0, 32);
  }

}
