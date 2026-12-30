<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\keyholder\Rules\Violation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the message of a broken rule.
 */
#[CoversClass(Violation::class)]
#[Group('keyholder')]
final class ViolationTest extends UnitTestCase {

  /**
   * The message is filled in from the parameters, which can be numbers.
   */
  public function testText(): void {
    $violation = new Violation('too_many_people', 'It sleeps @max, not @people.', ['@max' => 6, '@people' => 8]);
    $this->assertSame('It sleeps 6, not 8.', $violation->text());
    $this->assertSame('Closed.', (new Violation('closed', 'Closed.'))->text());
  }

}
