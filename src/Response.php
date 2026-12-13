<?php

declare(strict_types=1);

namespace VersionLock\Composer;

/**
 * An answer of the snapshot API.
 */
final class Response {

  /**
   * @param int $status
   *   The HTTP status, 0 for a network failure.
   * @param array<string, mixed>|null $body
   *   A 2xx answer's body.
   * @param string|null $code
   *   The error code (snapshot-api.md §1.2), when not 2xx.
   * @param string|null $message
   *   What went wrong, when not 2xx.
   * @param int|null $retryAfter
   *   Seconds, from Retry-After.
   */
  public function __construct(
    public readonly int $status,
    public readonly ?array $body,
    public readonly ?string $code = NULL,
    public readonly ?string $message = NULL,
    public readonly ?int $retryAfter = NULL,
  ) {}

  /**
   * An answer that failed before or without the API.
   */
  public static function failed(int $status, string $message): self {
    return new self($status, NULL, NULL, $message);
  }

  /**
   * Reads an answer.
   *
   * @param list<string> $headers
   */
  public static function from(int $status, array $headers, string $body): self {
    if ($status === 0) {
      return self::failed(0, $body);
    }
    $retryAfter = NULL;
    foreach ($headers as $header) {
      if (preg_match('/^Retry-After:\s*(\d+)\s*$/i', $header, $m)) {
        $retryAfter = (int) $m[1];
      }
    }
    if ($status >= 300 && $status < 400) {
      $location = '';
      foreach ($headers as $header) {
        if (preg_match('/^Location:\s*(\S+)/i', $header, $m)) {
          $location = $m[1];
        }
      }
      return self::failed($status, 'the API address redirects to ' . $location . '; use that address');
    }
    $data = json_decode($body, TRUE);
    if ($status >= 200 && $status < 300) {
      if (!is_array($data)) {
        return self::failed($status, 'the answer is not JSON; is the API address right?');
      }
      if (($data['contract'] ?? NULL) !== Payload::CONTRACT) {
        return new self($status, NULL, 'unsupported_contract', sprintf('the API speaks contract %s; update versionlock/composer-plugin', json_encode($data['contract'] ?? NULL)));
      }
      return new self($status, $data);
    }
    $error = is_array($data) && is_array($data['error'] ?? NULL) ? $data['error'] : [];
    $message = is_string($error['message'] ?? NULL) ? $error['message'] : 'HTTP ' . $status;
    if (is_string($error['field'] ?? NULL)) {
      $message .= ' (' . $error['field'] . ')';
    }
    return new self($status, NULL, is_string($error['code'] ?? NULL) ? $error['code'] : NULL, $message, $retryAfter);
  }

  /**
   * Whether the request succeeded.
   */
  public function ok(): bool {
    return $this->body !== NULL;
  }

  /**
   * Whether the same request may succeed later: a network failure, 429 or
   * 5xx. Every other 4xx is final.
   */
  public function retryable(): bool {
    return !$this->ok() && ($this->status === 0 || $this->status === 429 || $this->status >= 500);
  }

  /**
   * The error for people.
   */
  public function error(): string {
    $what = $this->status === 0 ? 'network error' : 'HTTP ' . $this->status;
    if ($this->code !== NULL) {
      $what .= ' ' . $this->code;
    }
    return $what . ': ' . ($this->message ?? '');
  }

}
