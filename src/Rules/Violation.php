<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * One rule a request breaks, with what the frontend needs to explain it.
 *
 * The code is stable for the frontend to match on. The message is plain
 * English with @placeholders, in the form Drupal's t() takes.
 */
final readonly class Violation {

  public function __construct(
    public string $code,
    public string $message,
    public array $params = [],
  ) {}

  /**
   * The message with its placeholders filled in.
   */
  public function text(): string {
    return strtr($this->message, array_map(strval(...), $this->params));
  }

}
