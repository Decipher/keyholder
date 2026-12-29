<?php

declare(strict_types=1);

namespace Drupal\Tests\keyholder\Kernel;

use Drupal\consumers\Entity\Consumer;
use Drupal\consumers\Negotiator;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\keyholder_email_code\CodeSignIn;
use Drupal\KernelTests\KernelTestBase;
use Drupal\magic_code\Entity\MagicCodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests who gets a sign-in code, and when one works.
 */
#[Group('keyholder')]
#[RunTestsInSeparateProcesses]
final class EmailCodeTest extends KernelTestBase {

  use AssertMailTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'consumers',
    'verification',
    'magic_code',
    'keyholder_email_code',
  ];

  /**
   * A member.
   */
  private UserInterface $member;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('magic_code');
    $this->installConfig(['system', 'user', 'magic_code']);
    $this->config('system.site')->set('name', 'Tom & Co')->set('mail', 'site@example.com')->save();
    // Magic Code only needs its id. The recipe test uses a real one.
    $negotiator = $this->createStub(Negotiator::class);
    $negotiator->method('negotiateFromRequest')->willReturn(Consumer::create(['id' => 1, 'client_id' => 'default']));
    $this->container->set('consumer.negotiator', $negotiator);
    // The first account can do everything.
    $this->createUser([], 'root');
    $this->member = $this->createUser([], 'wren');
  }

  /**
   * A member gets a code that works once, however they type it.
   */
  public function testCode(): void {
    $code = $this->askFor((string) $this->member->getEmail());
    $this->assertMatchesRegularExpression('/^[A-Z1-9]{3}-[A-Z1-9]{3}$/', $code);
    $this->assertMail('subject', 'Your code for Tom & Co');
    $this->assertMailString('body', 'in the next 30 minutes', 1);

    $typed = ' ' . strtolower(str_replace('-', '', $code));
    $this->assertSame($this->member->id(), $this->signIn()->check((string) $this->member->getEmail(), $typed)?->id());
    $this->assertNull($this->signIn()->check((string) $this->member->getEmail(), $code));
  }

  /**
   * A code is for one member, and stops working after a while.
   */
  public function testWrongCode(): void {
    $other = $this->createUser([], 'finch');
    $code = $this->askFor((string) $this->member->getEmail());
    $this->assertNull($this->signIn()->check((string) $other->getEmail(), $code));
    $this->assertNull($this->signIn()->check('nobody@example.com', $code));
    $this->assertNull($this->signIn()->check('', $code));

    $storage = $this->container->get('entity_type.manager')->getStorage('magic_code');
    foreach ($storage->loadMultiple() as $entity) {
      $this->assertInstanceOf(MagicCodeInterface::class, $entity);
      $entity->set('expire', $this->container->get('datetime.time')->getRequestTime() - 1)->save();
    }
    $this->assertNull($this->signIn()->check((string) $this->member->getEmail(), $code));
  }

  /**
   * After five wrong codes, even the right one is refused.
   */
  public function testTooManyTries(): void {
    $code = $this->askFor((string) $this->member->getEmail());
    for ($i = 0; $i < 5; $i++) {
      $this->assertNull($this->signIn()->check((string) $this->member->getEmail(), 'AAA-AAA'));
    }
    $this->assertNull($this->signIn()->check((string) $this->member->getEmail(), $code));
  }

  /**
   * Guesses at addresses count towards the limit for the visitor.
   */
  public function testGuessingAddresses(): void {
    $code = $this->askFor((string) $this->member->getEmail());
    $this->config('magic_code.settings')->set('flood_verification.ip_limit', 3)->save();
    for ($i = 0; $i < 3; $i++) {
      $this->assertNull($this->signIn()->check("guess$i@example.com", 'AAA-AAA'));
    }
    $this->assertNull($this->signIn()->check((string) $this->member->getEmail(), $code));
  }

  /**
   * Asking counts the same, whether or not the address has an account.
   */
  public function testAskingTooOften(): void {
    $this->config('magic_code.settings')->set('flood_creation.ip_limit', 3)->save();
    $admin = $this->createUser(['administer users'], 'heron');
    foreach (['nobody@example.com', $this->member->getEmail(), $admin->getEmail()] as $mail) {
      $this->askFor((string) $mail);
    }
    $this->assertCount(2, $this->getMails());
    $this->assertFalse($this->signIn()->send('nobody@example.com'));
    $this->assertFalse($this->signIn()->send((string) $this->member->getEmail()));
  }

  /**
   * One mailbox cannot be filled with mails.
   */
  public function testMailLimit(): void {
    $this->config('magic_code.settings')->set('flood_creation.user_limit', 2)->save();
    $admin = $this->createUser(['administer users'], 'heron');
    foreach ([$this->member, $admin] as $account) {
      $this->container->get('state')->set('system.test_mail_collector', []);
      for ($i = 0; $i < 3; $i++) {
        $this->askFor((string) $account->getEmail());
      }
      $this->assertCount(2, $this->getMails());
    }
  }

  /**
   * A blocked member gets no mail, and their code stops working.
   */
  public function testBlockedMember(): void {
    $code = $this->askFor((string) $this->member->getEmail());
    $this->member->block()->save();
    $this->assertNull($this->signIn()->check((string) $this->member->getEmail(), $code));
    $this->askFor((string) $this->member->getEmail());
    $this->assertCount(1, $this->getMails());
  }

  /**
   * An account with special permissions keeps its password.
   */
  public function testAdministrator(): void {
    $admin = $this->createUser(['administer users'], 'heron');
    $this->askFor((string) $admin->getEmail());
    $this->assertMail('subject', 'Sign in to Tom & Co with your password');
    $code = (string) $this->container->get('magic_code.manager')->createNew('login', $admin)->label();
    $this->assertNull($this->signIn()->check((string) $admin->getEmail(), $code));

    // What every member can do is not special.
    Role::load(RoleInterface::AUTHENTICATED_ID)?->grantPermission('administer users')->save();
    $this->assertFalse($this->signIn()->needsPassword($this->member));
    $this->assertFalse($this->signIn()->needsPassword($admin));
  }

  /**
   * Asks for a code, and gives back the second line of the last mail.
   */
  private function askFor(string $mail): string {
    $this->assertTrue($this->signIn()->send($mail));
    $this->signIn()->destruct();
    $mails = $this->getMails();
    $last = end($mails);
    return $last === FALSE ? '' : trim(explode("\n\n", $last['body'])[1] ?? '');
  }

  /**
   * The service under test.
   */
  private function signIn(): CodeSignIn {
    return $this->container->get(CodeSignIn::class);
  }

}
