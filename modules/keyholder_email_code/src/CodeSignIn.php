<?php

declare(strict_types=1);

namespace Drupal\keyholder_email_code;

use Drupal\Component\Utility\DeprecationHelper;
use Drupal\Core\DestructableInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\magic_code\Flood\MagicCodeFloodControlInterface;
use Drupal\magic_code\Flood\MagicCodeFloodOperation;
use Drupal\magic_code\MagicCodeManagerInterface;
use Drupal\magic_code\MagicCodeResult;
use Drupal\user\LoginFinalizer;
use Drupal\user\PermissionHandlerInterface;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;

/**
 * Sends sign-in codes and checks them.
 *
 * Nothing here says whether an email address has an account. The mail is sent
 * after the response, so the time a request takes does not say it either.
 */
final class CodeSignIn implements DestructableInterface {

  /**
   * The addresses to send a mail to.
   *
   * @var array<string, string>
   */
  private array $queue = [];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly MagicCodeManagerInterface $codes,
    private readonly MagicCodeFloodControlInterface $flood,
    private readonly MailManagerInterface $mailManager,
    private readonly PermissionHandlerInterface $permissions,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    // Drupal 11.4 does not have it.
    private readonly ?LoginFinalizer $finalizer = NULL,
  ) {}

  /**
   * Asks for a code.
   *
   * @return bool
   *   FALSE when this visitor asked too often, for any address.
   */
  public function send(string $mail): bool {
    if (!$this->flood->isIpAllowed(MagicCodeFloodOperation::Creation)) {
      return FALSE;
    }
    $this->queue[$mail] = $mail;
    return TRUE;
  }

  /**
   * Sends the mails once the response has gone.
   */
  public function destruct(): void {
    $queue = $this->queue;
    $this->queue = [];
    foreach ($queue as $mail) {
      try {
        $this->mail($mail);
      }
      catch (\Throwable $e) {
        $this->loggerFactory->get('keyholder_email_code')->warning('Could not send a sign-in mail: @message', ['@message' => $e->getMessage()]);
      }
    }
  }

  /**
   * Checks a code, which then stops working.
   *
   * @return \Drupal\user\UserInterface|null
   *   The account to sign in, or NULL when the code is no good.
   */
  public function check(string $mail, string $code): ?UserInterface {
    $account = $this->account($mail);
    if (!$account instanceof UserInterface || $this->needsPassword($account)) {
      $this->flood->registerIp(MagicCodeFloodOperation::Verification);
      return NULL;
    }
    // People leave out the dash, or type small letters.
    $code = implode('-', str_split((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($code)), 3));
    $result = $this->codes->verify($code, 'login', MagicCodeManagerInterface::VERIFY_MODE_LOGIN, $account);
    return $result === MagicCodeResult::Success ? $account : NULL;
  }

  /**
   * Starts a session for an account whose code was right.
   */
  public function logIn(UserInterface $account): void {
    DeprecationHelper::backwardsCompatibleCall(
      \Drupal::VERSION,
      '11.5.0',
      fn () => $this->finalizer?->finalizeLogin($account),
      fn () => user_login_finalize($account),
    );
  }

  /**
   * Whether an account can do things that need more care than any member's.
   *
   * Anybody who can read a mailbox can use its codes, so these accounts keep
   * their password.
   */
  public function needsPassword(UserInterface $account): bool {
    $member = $this->entityTypeManager->getStorage('user_role')->load(RoleInterface::AUTHENTICATED_ID);
    foreach ($this->permissions->getPermissions() as $name => $permission) {
      if (!empty($permission['restrict access']) && $account->hasPermission($name) && !$member?->hasPermission($name)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Sends one mail, if the address has an account.
   */
  private function mail(string $mail): void {
    $account = $this->account($mail);
    if (!$account instanceof UserInterface) {
      $this->flood->registerIp(MagicCodeFloodOperation::Creation);
      return;
    }
    if ($this->needsPassword($account)) {
      $allowed = $this->flood->isUserAllowed(MagicCodeFloodOperation::Creation, $account->id());
      $this->flood->registerIp(MagicCodeFloodOperation::Creation);
      if (!$allowed) {
        return;
      }
      $this->flood->registerUser(MagicCodeFloodOperation::Creation, $account->id());
      $template = 'password';
      $params = [];
    }
    else {
      $template = 'code';
      $params = ['code' => $this->codes->createNew('login', $account)->label()];
    }
    $this->mailManager->mail('keyholder_email_code', $template, (string) $account->getEmail(), $account->getPreferredLangcode(), $params);
  }

  /**
   * The active account with an email address.
   */
  private function account(string $mail): ?UserInterface {
    if ($mail === '') {
      return NULL;
    }
    $accounts = $this->entityTypeManager->getStorage('user')->loadByProperties(['mail' => $mail, 'status' => 1]);
    $account = reset($accounts);
    return $account instanceof UserInterface ? $account : NULL;
  }

}
