<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests booking through JSON:API, and how it says no.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class JsonApiErrorTest extends KeyholderKernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['basic_auth'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // JSON:API reads whether it takes changes once per request.
    $this->container = $this->container->get('kernel')->rebuildContainer();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Asks for the court over HTTP.
   *
   * @return array{0: int, 1: array<string, mixed>}
   *   The status and the document.
   */
  private function ask(string $start, string $end, UserInterface $as): array {
    $as->setPassword('quillbrook')->save();
    $document = [
      'data' => [
        'type' => 'node--keyholder_booking',
        'attributes' => ['keyholder_start' => $start, 'keyholder_end' => $end, 'keyholder_people' => 2],
        'relationships' => [
          'keyholder_things' => ['data' => [['type' => 'node--keyholder_thing', 'id' => $this->court->uuid()]]],
        ],
      ],
    ];
    $request = Request::create('/jsonapi/node/keyholder_booking', 'POST', [], [], [], [
      'PHP_AUTH_USER' => $as->getAccountName(),
      'PHP_AUTH_PW' => 'quillbrook',
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ], (string) json_encode($document));
    $response = $this->container->get('http_kernel')->handle($request);
    return [$response->getStatusCode(), (array) json_decode((string) $response->getContent(), TRUE)];
  }

  /**
   * A refusal names each broken rule and its limits.
   */
  public function testCodesAndLimits(): void {
    [$status] = $this->ask('2027-02-10T10:00', '2027-02-10T11:00', $this->member);
    $this->assertSame(201, $status);

    [$status, $document] = $this->ask('2027-02-10T10:00', '2027-02-10T13:00', $this->other);
    $this->assertSame(422, $status);
    $this->assertSame(['too_long', 'taken'], array_column($document['errors'], 'code'));
    $this->assertSame(2, $document['errors'][0]['meta']['max']);
    $this->assertSame('hour', $document['errors'][0]['meta']['unit']);
    $this->assertSame('2027-02-10T10:00', $document['errors'][1]['meta']['start']);
    $this->assertStringNotContainsString('imogen', (string) json_encode($document));
  }

  /**
   * A refusal for a member's limit says what it is and what they have used.
   */
  public function testLimit(): void {
    $this->court->set('keyholder_quota_max', 1)->set('keyholder_quota_unit', 'bookings')->set('keyholder_quota_period', 'week')->save();
    [$status] = $this->ask('2027-02-10T10:00', '2027-02-10T11:00', $this->member);
    $this->assertSame(201, $status);

    [$status, $document] = $this->ask('2027-02-11T10:00', '2027-02-11T11:00', $this->member);
    $this->assertSame(422, $status);
    $this->assertSame(['quota'], array_column($document['errors'], 'code'));
    $expected = ['max' => 1, 'units' => 'bookings', 'unit' => 'booking', 'period' => 'week', 'used' => 1];
    $this->assertEquals($expected, $document['errors'][0]['meta']);

    [$status] = $this->ask('2027-02-11T10:00', '2027-02-11T11:00', $this->other);
    $this->assertSame(201, $status);
  }

}
