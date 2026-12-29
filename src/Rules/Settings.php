<?php

declare(strict_types=1);

namespace Drupal\keyholder\Rules;

/**
 * The club-wide choices that have more than one sensible answer.
 *
 * Each one is a setting so it can change without touching the rules.
 */
final readonly class Settings {

  /**
   * Accepting a request declines the waiting requests it clashes with. */
  public const string ON_ACCEPT_DECLINE_CLASHES = 'decline_clashes';

  /**
   * Accepting a request leaves clashing requests to fail when accepted. */
  public const string ON_ACCEPT_LEAVE = 'leave';

  /**
   * Creates the settings.
   *
   * @param bool $waitingHoldsDates
   *   Whether a waiting request stops others from asking for the same time.
   * @param string $onAccept
   *   One of the ON_ACCEPT_* constants.
   * @param bool $closureReasonPublic
   *   Whether members see why a thing is closed, or only approvers.
   * @param array $defaults
   *   Rule values used where neither a thing nor its parent sets one.
   */
  public function __construct(
    public bool $waitingHoldsDates = FALSE,
    public string $onAccept = self::ON_ACCEPT_DECLINE_CLASHES,
    public bool $closureReasonPublic = TRUE,
    public array $defaults = [
      'unit' => 'night',
      'sleeps' => 1,
      'minLength' => 1,
      'maxLength' => 14,
      'ahead' => 'P12M',
      'leadDays' => 0,
      'openHours' => NULL,
      'startTime' => '14:00',
      'endTime' => '10:00',
      'needsApproval' => TRUE,
      'allowSelfApproval' => FALSE,
    ],
  ) {}

}
