<?php

declare(strict_types=1);

namespace Drupal\keyholder_facebook\Hook;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\keyholder_facebook\LinkFirstAuthenticator;
use Drupal\social_auth\User\UserManager;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Links Facebook on sign-in, and offers it on the login page.
 */
final class FacebookHooks {

  use StringTranslationTrait;

  /**
   * How long somebody has to log in and link, in seconds.
   */
  private const int TIME_TO_LINK = 3600;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly MessengerInterface $messenger,
    private readonly RequestStack $requestStack,
    private readonly TimeInterface $time,
    #[Autowire(service: 'social_auth.user_manager')]
    private readonly UserManager $userManager,
  ) {}

  /**
   * Implements hook_user_login().
   *
   * Only the account with the same email address is linked.
   */
  #[Hook('user_login')]
  public function login(UserInterface $account): void {
    $request = $this->requestStack->getCurrentRequest();
    $pending = $request?->hasSession() ? $request->getSession()->remove(LinkFirstAuthenticator::PENDING) : NULL;
    if ($pending === NULL || (int) $pending['account'] !== (int) $account->id() || $pending['time'] < $this->time->getRequestTime() - self::TIME_TO_LINK) {
      return;
    }
    $this->userManager->setPluginId($pending['plugin']);
    if ($this->userManager->getDrupalUserId($pending['person']) === FALSE && $this->userManager->addUserRecord((int) $account->id(), $pending['person'], $pending['token'], $pending['data'])) {
      $this->messenger->addStatus($this->t('Facebook is linked to your account.'));
    }
  }

  /**
   * Implements hook_form_FORM_ID_alter() for the login form.
   */
  #[Hook('form_user_login_form_alter')]
  public function loginForm(array &$form): void {
    $settings = $this->configFactory->get('social_auth_facebook.settings');
    $form['keyholder_facebook'] = [
      '#type' => 'link',
      '#title' => $this->t('Continue with Facebook'),
      '#url' => Url::fromRoute('social_auth.network.redirect', ['network' => 'facebook'], [
        'query' => array_filter(['destination' => $this->requestStack->getCurrentRequest()?->query->get('destination')]),
      ]),
      // An access result keeps its cache tag when the link is hidden.
      '#access' => AccessResult::allowedIf($settings->get('client_id') && $settings->get('client_secret') && $settings->get('graph_version'))
        ->addCacheableDependency($settings),
      '#prefix' => '<p>',
      '#suffix' => '</p>',
      '#cache' => ['contexts' => ['url.query_args:destination']],
      '#weight' => 110,
    ];
  }

}
