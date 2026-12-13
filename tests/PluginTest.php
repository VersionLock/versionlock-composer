<?php

declare(strict_types=1);

namespace VersionLock\Composer\Tests;

use Composer\IO\BufferIO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\OutputInterface;
use VersionLock\Composer\Client;
use VersionLock\Composer\Payload;
use VersionLock\Composer\Reporter;
use VersionLock\Composer\Response;
use VersionLock\Composer\Settings;

final class PluginTest extends TestCase {

  private const TOKEN = 'vls_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

  private const ID = '5b0f8d3e-6a7c-4c1e-9f2a-0d4b8e7c6a51';

  private const LOCK = '{"packages": [
    {"name": "symfony/http-kernel", "version": "v7.3.1"},
    {"name": "drupal/core", "version": "11.2.5"},
    {"name": "drupal/webform", "version": "6.2.9"}
  ], "packages-dev": []}';

  private string $root;

  /**
   * Requests the fake transport received.
   *
   * @var list<array{method: string, url: string, headers: list<string>, body: ?string}>
   */
  private array $requests = [];

  /**
   * Answers the fake transport gives, in order.
   *
   * @var list<array{0: int, 1: list<string>, 2: string}>
   */
  private array $answers = [];

  protected function setUp(): void {
    $this->root = sys_get_temp_dir() . '/versionlock-composer-' . bin2hex(random_bytes(4));
    mkdir($this->root);
    file_put_contents($this->root . '/composer.lock', self::LOCK);
  }

  protected function tearDown(): void {
    array_map('unlink', glob($this->root . '/*') ?: []);
    rmdir($this->root);
  }

  private function transport(): \Closure {
    return function (string $method, string $url, array $headers, ?string $body): array {
      $this->requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
      return array_shift($this->answers) ?? [500, [], '{}'];
    };
  }

  private function client(array &$slept = []): Client {
    return new Client('https://versionlock.example/api/v1', self::TOKEN, 'test', $this->transport(), function (int $s) use (&$slept): void {
      $slept[] = $s;
    });
  }

  private static function env(array $values): \Closure {
    return static fn(string $name): string|false => $values[$name] ?? FALSE;
  }

  private function reporter(BufferIO $io, array $env, array $extra = []): Reporter {
    $reporter = new Reporter($io, $this->root, Settings::read($extra, self::env($env)), '1.0.0', $this->client(), static fn(): int => 1_765_447_200);
    $reporter->pollEvery = 0;
    return $reporter;
  }

  public function testThePayloadIsTheContractsShape(): void {
    $body = Payload::build(['composer.lock' => self::LOCK], 'deployed', '1.0.0', '8.3.14-1ubuntu1', 1_765_447_200);
    $this->assertSame(['contract', 'scope', 'collected_at', 'collector', 'files', 'packages', 'runtime', 'platform'], array_keys($body));
    $this->assertSame(1, $body['contract']);
    $this->assertSame('2025-12-11T10:00:00Z', $body['collected_at']);
    $this->assertSame(['name' => 'versionlock-composer', 'version' => '1.0.0'], $body['collector']);
    $this->assertSame([['path' => 'composer.lock', 'content' => self::LOCK]], $body['files']);
    $this->assertSame([['product' => 'php', 'version' => '8.3.14']], $body['runtime']);
    $this->assertSame(['product' => 'drupal', 'version' => '11.2.5'], $body['platform'], 'Drupal before the Symfony it is built on.');

    $this->assertSame(['product' => 'laravel', 'version' => '12.4.0'], Payload::platform('{"packages": [{"name": "laravel/framework", "version": "v12.4.0"}]}'));
    $this->assertNull(Payload::platform('{"packages": [{"name": "drupal/core", "version": "dev-main"}]}'));
    $this->assertNull(Payload::platform('not json'));
    $this->assertSame([], Payload::build(['composer.lock' => '{}'], 'deployed', '', NULL, 0)['runtime']);
    $this->assertSame('dev', Payload::build(['composer.lock' => '{}'], 'deployed', ' ', NULL, 0)['collector']['version']);
  }

  public function testSettingsComeFromTheEnvironmentThenComposerJson(): void {
    $extra = ['versionlock' => ['url' => 'https://eu.versionlock.example/api/v1/', 'scope' => 'repository', 'files' => ['composer.lock', 'web/themes/custom/site/package-lock.json'], 'php' => FALSE, 'wait' => 30, 'token' => 'ignored']];
    $s = Settings::read($extra, self::env([]));
    $this->assertNull($s->token, 'The token is never read from composer.json.');
    $this->assertSame('https://eu.versionlock.example/api/v1', $s->url);
    $this->assertSame('repository', $s->scope);
    $this->assertSame(['composer.lock', 'web/themes/custom/site/package-lock.json'], $s->files);
    $this->assertFalse($s->php);
    $this->assertSame(30, $s->wait);
    $this->assertSame('VERSIONLOCK_TOKEN is not set', $s->problem());

    $s = Settings::read($extra, self::env(['VERSIONLOCK_TOKEN' => self::TOKEN, 'VERSIONLOCK_URL' => 'https://versionlock.com/api/v1', 'VERSIONLOCK_SCOPE' => 'deployed']));
    $this->assertSame(['https://versionlock.com/api/v1', 'deployed'], [$s->url, $s->scope]);
    $this->assertNull($s->problem());

    $this->assertFalse(Settings::read([], self::env(['VERSIONLOCK_DISABLE' => '1']))->enabled);
    $this->assertFalse(Settings::read(['versionlock' => ['enabled' => FALSE]], self::env([]))->enabled);
    $this->assertSame(['composer.lock'], Settings::read([], self::env([]))->files);

    $cases = [
      [['VERSIONLOCK_TOKEN' => 'secret'], 'not a site token'],
      [['VERSIONLOCK_TOKEN' => self::TOKEN, 'VERSIONLOCK_SCOPE' => 'staging'], 'deployed or repository'],
      [['VERSIONLOCK_TOKEN' => self::TOKEN, 'VERSIONLOCK_URL' => 'http://versionlock.example/api/v1'], 'must use https'],
      [['VERSIONLOCK_TOKEN' => self::TOKEN, 'VERSIONLOCK_URL' => 'https://u:p@versionlock.example/api/v1'], 'credentials'],
    ];
    foreach ($cases as [$env, $problem]) {
      $this->assertStringContainsString($problem, (string) Settings::read([], self::env($env))->problem());
    }
    $this->assertNull(Settings::read([], self::env(['VERSIONLOCK_TOKEN' => self::TOKEN, 'VERSIONLOCK_URL' => 'http://localhost:8080/api/v1']))->problem());
  }

  public function testThePushIsGzippedJsonWithTheToken(): void {
    $this->answers[] = [202, ['HTTP/1.1 202 Accepted'], '{"contract":1,"snapshot_id":"' . self::ID . '","status":"queued"}'];
    $response = $this->client()->push('{"contract":1}');
    $this->assertTrue($response->ok());
    [$request] = $this->requests;
    $this->assertSame(['POST', 'https://versionlock.example/api/v1/snapshots'], [$request['method'], $request['url']]);
    $this->assertContains('Authorization: Bearer ' . self::TOKEN, $request['headers']);
    $this->assertContains('Content-Encoding: gzip', $request['headers']);
    $this->assertSame('{"contract":1}', gzdecode((string) $request['body']));
  }

  public function testRetryableAnswersAreRetriedAndOthersAreNot(): void {
    $this->answers = [
      [429, ['HTTP/1.1 429 Too Many Requests', 'Retry-After: 7'], '{"error":{"code":"rate_limited","message":"slow down"}}'],
      [503, ['HTTP/1.1 503 Service Unavailable'], ''],
      [202, ['HTTP/1.1 202 Accepted'], '{"contract":1,"snapshot_id":"' . self::ID . '","status":"queued"}'],
      [422, ['HTTP/1.1 422'], '{"error":{"code":"invalid_field","message":"scope must be deployed or repository","field":"scope"}}'],
    ];
    $slept = [];
    $client = $this->client($slept);
    $this->assertTrue($client->push('{}', 3)->ok());
    $this->assertSame([7, 4], $slept, "Retry-After, then 4 s for the third attempt.");
    $refused = $client->push('{}', 3);
    $this->assertSame(['invalid_field', 'scope must be deployed or repository (scope)', 4], [$refused->code, $refused->message, count($this->requests)]);
    $this->assertFalse($refused->retryable());
  }

  public function testAnswersTheClientDoesNotTrust(): void {
    $redirect = Response::from(301, ['HTTP/1.1 301', 'Location: https://elsewhere.example/'], '');
    $this->assertStringContainsString('redirects to https://elsewhere.example/', $redirect->error());
    $this->assertSame('unsupported_contract', Response::from(200, [], '{"contract":2}')->code);
    $this->assertStringContainsString('not JSON', (string) Response::from(200, [], '<html>')->message);
    $this->assertTrue(Response::from(0, [], 'connection refused')->retryable());
    $this->assertFalse($this->client()->status('../../admin')->ok());
  }

  public function testWithoutATokenAnInstallStaysQuiet(): void {
    $io = new BufferIO();
    $this->reporter($io, [])->afterInstall();
    $this->assertSame([], $this->requests);
    $this->assertSame('', $io->getOutput());

    $io = new BufferIO('', OutputInterface::VERBOSITY_VERBOSE);
    $this->reporter($io, [])->afterInstall();
    $this->assertStringContainsString('VERSIONLOCK_TOKEN is not set', $io->getOutput());
  }

  public function testAnInstallSendsAndWaitsWhenAsked(): void {
    $this->answers = [
      [202, ['HTTP/1.1 202'], '{"contract":1,"snapshot_id":"' . self::ID . '","status":"queued"}'],
      [200, ['HTTP/1.1 200'], '{"contract":1,"snapshot_id":"' . self::ID . '","status":"processing","result":null,"failure":null}'],
      [200, ['HTTP/1.1 200'], (string) json_encode(['contract' => 1, 'snapshot_id' => self::ID, 'status' => 'done', 'failure' => NULL, 'result' => [
        'package_count' => 3,
        'findings' => ['critical' => 0, 'high' => 1, 'medium' => 0, 'low' => 0, 'unknown' => 0],
        'top' => [['advisory_id' => 'DRUPAL-CONTRIB-2026-012', 'severity' => 'high', 'summary' => 'Webform - Access bypass', 'name' => 'drupal/webform', 'versions' => ['6.2.9'], 'fixed_in' => ['6.2.10']]],
        'unparsed' => [],
      ]])],
    ];
    $io = new BufferIO();
    $this->reporter($io, ['VERSIONLOCK_TOKEN' => self::TOKEN], ['versionlock' => ['wait' => 30]])->afterInstall();
    $out = $io->getOutput();
    $this->assertStringContainsString('sent composer.lock, scope deployed: snapshot ' . self::ID, $out);
    $this->assertStringContainsString('3 packages; open findings: 0 critical, 1 high', $out);
    $this->assertStringContainsString('DRUPAL-CONTRIB-2026-012  drupal/webform 6.2.9, fixed in 6.2.10', $out);
    $this->assertCount(3, $this->requests);
    $this->assertSame('https://versionlock.example/api/v1/snapshots/' . self::ID, $this->requests[2]['url']);

    $body = json_decode((string) gzdecode((string) $this->requests[0]['body']), TRUE);
    $this->assertSame('versionlock-composer', $body['collector']['name']);
    $this->assertSame(self::LOCK, $body['files'][0]['content']);
  }

  public function testAFailureNeverStopsTheInstall(): void {
    $this->answers = [[0, [], 'php_network_getaddresses: getaddrinfo failed']];
    $io = new BufferIO();
    $this->reporter($io, ['VERSIONLOCK_TOKEN' => self::TOKEN])->afterInstall();
    $this->assertStringContainsString('not sent: network error: php_network_getaddresses', $io->getOutput());
    $this->assertCount(1, $this->requests, 'An install tries once: it must not hang.');

    $io = new BufferIO();
    $this->reporter($io, ['VERSIONLOCK_TOKEN' => self::TOKEN], ['versionlock' => ['files' => ['missing.lock', '../outside.lock']]])->afterInstall();
    $this->assertStringContainsString('missing.lock is missing', $io->getOutput());
    $this->assertStringContainsString('not a path inside the project', $io->getOutput());
    $this->assertStringContainsString('no lockfile to send', $io->getOutput());
    $this->assertCount(1, $this->requests);
  }

  public function testTheTokenNeverShowsInAnError(): void {
    $this->answers = [[400, ['HTTP/1.1 400'], '{"error":{"code":"malformed_json","message":"saw ' . self::TOKEN . '"}}']];
    $this->assertStringNotContainsString(self::TOKEN, $this->client()->push('{}')->error());
  }

}
