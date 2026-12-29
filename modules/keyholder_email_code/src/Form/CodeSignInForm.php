<?php

declare(strict_types=1);

namespace Drupal\keyholder_email_code\Form;

use Drupal\user\UserInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\keyholder_email_code\CodeSignIn;

/**
 * Asks for an email address, then for the code sent to it.
 */
final class CodeSignInForm extends FormBase {

  use AutowireTrait;

  /**
   * Drupal keeps the form between its steps, so this cannot be private.
   */
  public function __construct(protected CodeSignIn $signIn) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'keyholder_email_code_sign_in';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $mail = $form_state->get('mail');
    if ($mail === NULL) {
      $form['mail'] = [
        '#type' => 'email',
        '#title' => $this->t('Email address'),
        '#required' => TRUE,
        '#attributes' => ['autocomplete' => 'email'],
      ];
    }
    else {
      $form['sent'] = [
        '#type' => 'item',
        '#markup' => $this->t('If %mail belongs to a member, a code is on its way. It can take a few minutes.', ['%mail' => $mail]),
      ];
      $form['code'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Code'),
        '#required' => TRUE,
        '#size' => 12,
        '#maxlength' => 12,
        '#attributes' => ['autocomplete' => 'one-time-code', 'autocapitalize' => 'characters', 'spellcheck' => 'false'],
      ];
    }
    $form['actions'] = [
      '#type' => 'actions',
      'submit' => [
        '#type' => 'submit',
        '#value' => $mail === NULL ? $this->t('Email me a code') : $this->t('Log in'),
        '#button_type' => 'primary',
      ],
    ];
    if ($mail !== NULL) {
      $form['actions']['again'] = [
        '#type' => 'submit',
        '#value' => $this->t('Start again'),
        '#limit_validation_errors' => [],
        '#submit' => ['::startAgain'],
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getErrors() !== []) {
      return;
    }
    $mail = $form_state->get('mail');
    if ($mail === NULL) {
      if (!$this->signIn->send($form_state->getValue('mail'))) {
        $form_state->setErrorByName('mail', $this->t('Too many codes were asked for. Try again later.'));
      }
      return;
    }
    if ($form_state->getTriggeringElement()['#parents'] === ['again']) {
      return;
    }
    $account = $this->signIn->check($mail, $form_state->getValue('code'));
    if (!$account instanceof UserInterface) {
      $form_state->setErrorByName('code', $this->t('That code did not work. It may be old or already used, or there were too many tries. Start again to get a new one.'));
      return;
    }
    $form_state->set('account', $account);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->get('mail') === NULL) {
      $form_state->set('mail', $form_state->getValue('mail'))->setRebuild();
      return;
    }
    $account = $form_state->get('account');
    $form_state->setRedirect('entity.user.canonical', ['user' => $account->id()]);
    $this->signIn->logIn($account);
  }

  /**
   * Goes back to the first step.
   */
  public function startAgain(array &$form, FormStateInterface $form_state): void {
    $form_state->set('mail', NULL)->setRebuild();
  }

}
