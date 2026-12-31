<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Fixtures;

use Drupal\Core\Lock\NullLockBackend;

/**
 * Remembers which locks are held, and can refuse the first tries.
 */
final class RecordingLock extends NullLockBackend {

  /**
   * How many tries to refuse, as if somebody else was first.
   */
  public int $refuse = 0;

  /**
   * The names of the locks held now.
   *
   * @var string[]
   */
  private array $held = [];

  /**
   * {@inheritdoc}
   */
  public function acquire($name, $timeout = 30.0): bool {
    if ($this->refuse > 0) {
      $this->refuse--;
      return FALSE;
    }
    $this->held = array_unique([...$this->held, $name]);
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function release($name): void {
    $this->held = array_diff($this->held, [$name]);
  }

  /**
   * The names of the locks held now.
   *
   * @return string[]
   *   The names.
   */
  public function held(): array {
    return array_values($this->held);
  }

}
