<?php

declare(strict_types=1);

namespace VersionLock\Composer;

use Composer\CaBundle\CaBundle;

/**
 * A client of the snapshot API (snapshot-api.md §3, §4).
 *
 * It speaks HTTP through PHP's streams, so it needs no extension Composer
 * does not already need. It never follows a redirect: one would carry the
 * token elsewhere, or turn the POST into a GET.
 */
final class Client {

  /**
   * Sends a request: (method, url, headers, body) to
   * [status, headers, body]; status 0 and the error as body on failure.
   *
   * @var callable(string, string, list<string>, ?string): array{0: int, 1: list<string>, 2: string}
   */
  private $transport;

  /**
   * Waits a number of seconds.
   *
   * @var callable(int): void
   */
  private $sleep;

  public function __construct(
    private readonly string $base,
    private readonly string $token,
    private readonly string $userAgent,
    ?callable $transport = NULL,
    ?callable $sleep = NULL,
  ) {
    $this->transport = $transport ?? self::streams(...);
    $this->sleep = $sleep ?? static function (int $seconds): void {
      sleep($seconds);
    };
  }

  /**
   * POSTs a snapshot body, gzipped when zlib is there.
   *
   * @param string $json
   *   The body.
   * @param int $attempts
   *   How often to try when the answer says to retry later.
   */
  public function push(string $json, int $attempts = 1): Response {
    $headers = ['Content-Type: application/json'];
    if (function_exists('gzencode') && ($gz = gzencode($json, 6)) !== FALSE) {
      $json = $gz;
      $headers[] = 'Content-Encoding: gzip';
    }
    $response = $this->request('POST', '/snapshots', $headers, $json, $attempts);
    if ($response->ok() && !preg_match('/^[0-9a-f-]{36}$/i', (string) ($response->body['snapshot_id'] ?? ''))) {
      return Response::failed(202, 'the answer has no usable snapshot_id');
    }
    return $response;
  }

  /**
   * Reads a snapshot's state.
   */
  public function status(string $id, int $attempts = 1): Response {
    if (!preg_match('/^[0-9a-f-]{36}$/i', $id)) {
      return Response::failed(0, 'not a snapshot id');
    }
    return $this->request('GET', '/snapshots/' . $id, [], NULL, $attempts);
  }

  /**
   * Sends a request, retrying a network error, 429 or 5xx (§1.2).
   *
   * @param list<string> $headers
   */
  private function request(string $method, string $path, array $headers, ?string $body, int $attempts): Response {
    $headers = array_merge([
      'Authorization: Bearer ' . $this->token,
      'Accept: application/json',
      'User-Agent: ' . $this->userAgent,
      'Connection: close',
    ], $headers);
    $response = NULL;
    for ($i = 0; $i < max(1, $attempts); $i++) {
      if ($response !== NULL) {
        ($this->sleep)(min(30, $response->retryAfter ?? 2 ** $i));
      }
      [$status, $responseHeaders, $responseBody] = ($this->transport)($method, $this->base . $path, $headers, $body);
      $response = Response::from($status, $responseHeaders, str_replace($this->token, 'vls_…', $responseBody));
      if (!$response->retryable()) {
        break;
      }
    }
    return $response;
  }

  /**
   * The transport: PHP's http stream wrapper.
   *
   * @param list<string> $headers
   *
   * @return array{0: int, 1: list<string>, 2: string}
   */
  public static function streams(string $method, string $url, array $headers, ?string $body): array {
    $http = [
      'method' => $method,
      'header' => implode("\r\n", $headers),
      'ignore_errors' => TRUE,
      'follow_location' => 0,
      'timeout' => 30,
      'protocol_version' => 1.1,
    ];
    if ($body !== NULL) {
      $http['content'] = $body;
    }
    $ssl = ['verify_peer' => TRUE, 'verify_peer_name' => TRUE];
    // Composer's own lookup: SSL_CERT_FILE, SSL_CERT_DIR, then the system's.
    if (class_exists(CaBundle::class)) {
      $ca = CaBundle::getSystemCaRootBundlePath();
      $ssl[is_dir($ca) ? 'capath' : 'cafile'] = $ca;
    }
    $context = stream_context_create(['http' => $http, 'ssl' => $ssl]);
    $error = NULL;
    set_error_handler(static function (int $level, string $message) use (&$error): bool {
      $error = $message;
      return TRUE;
    });
    try {
      $stream = fopen($url, 'rb', FALSE, $context);
      if ($stream === FALSE) {
        return [0, [], (string) preg_replace('/^fopen\([^)]*\): /', '', $error ?? 'no answer')];
      }
      $result = stream_get_contents($stream);
      // The headers, on every PHP version (8.5 deprecates
      // $http_response_header).
      $meta = stream_get_meta_data($stream);
      fclose($stream);
    }
    finally {
      restore_error_handler();
    }
    $responseHeaders = array_values(array_filter((array) ($meta['wrapper_data'] ?? []), 'is_string'));
    if ($result === FALSE || $responseHeaders === []) {
      return [0, [], $error ?? 'no answer'];
    }
    // With redirects off, the first status line is the answer's.
    preg_match('#^HTTP/\S+\s+(\d{3})#', $responseHeaders[0], $m);
    return [(int) ($m[1] ?? 0), array_values($responseHeaders), $result];
  }

}
