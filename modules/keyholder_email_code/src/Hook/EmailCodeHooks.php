<?php

declare(strict_types=1);

namespace Drupal\keyholder_email_code\Hook;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Writes the sign-in mails, and links to the form from the login page.
 */
final class EmailCodeHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly RequestStack $requestStack,
  ) {}

  /**
   * Implements hook_mail().
   */
  #[Hook('mail')]
  public function mail(string $key, array &$message, array $params): void {
    $options = ['langcode' => $message['langcode']];
    $site = ['@site' => $this->configFactory->get('system.site')->get('name')];
    if ($key === 'code') {
      $minutes = intdiv((int) $this->configFactory->get('magic_code.settings')->get('code_ttl'), 60);
      $message['subject'] = PlainTextOutput::renderFromHtml($this->t('Your code for @site', $site, $options));
      $message['body'][] = $this->t('Your code to sign in to @site is:', $site, $options);
      $message['body'][] = $params['code'];
      $message['body'][] = $this->t('It works once, in the next @minutes minutes. Never give it to anybody, whoever asks.', ['@minutes' => $minutes], $options);
    }
    else {
      $message['subject'] = PlainTextOutput::renderFromHtml($this->t('Sign in to @site with your password', $site, $options));
      $message['body'][] = $this->t('Your account can change important things on @site, so it needs a password to sign in.', $site, $options);
    }
    $message['body'][] = $this->t('If you did not ask for this, you can ignore it.', [], $options);
  }

  /**
   * Implements hook_form_FORM_ID_alter() for the login form.
   */
  #[Hook('form_user_login_form_alter')]
  public function loginForm(array &$form): void {
    $destination = $this->requestStack->getCurrentRequest()?->query->get('destination');
    $form['keyholder_email_code'] = [
      '#type' => 'link',
      '#title' => $this->t('Email me a code instead'),
      '#url' => Url::fromRoute('keyholder_email_code.form', [], ['query' => array_filter(['destination' => $destination])]),
      '#cache' => ['contexts' => ['url.query_args:destination']],
      '#weight' => 100,
    ];
  }

}
