<?php

declare(strict_types=1);

namespace Drupal\keyholder\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

/**
 * Warns when a members-only site still leaves something open.
 */
final class RequirementsHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    TranslationInterface $string_translation,
  ) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    if (!$this->configFactory->get('keyholder.settings')->get('members_only')) {
      return [];
    }
    $open = [];
    if ($this->configFactory->get('user.settings')->get('register') === 'visitors') {
      $open[] = $this->t('Anybody can create an account and then see everything.');
    }
    if ($this->entityTypeManager->hasDefinition('file')) {
      $public = $this->entityTypeManager->getStorage('file')->getQuery()
        ->accessCheck(FALSE)
        ->condition('uri', 'public://', 'STARTS_WITH')
        // Drupal's own icons, which show nothing of the site.
        ->condition('uri', 'public://media-icons/%', 'NOT LIKE')
        ->range(0, 1)
        ->execute();
      if ($public !== []) {
        $open[] = $this->t('Some files are public, so anybody with the address of one can open it. Add them again as private files.');
      }
    }
    return [
      'keyholder_members_only' => [
        'title' => $this->t('Members only'),
        'value' => $open === [] ? $this->t('Visitors see nothing until they sign in') : $this->t('Not everything is private'),
        'description' => $open === [] ? '' : ['#theme' => 'item_list', '#items' => $open],
        'severity' => $open === [] ? RequirementSeverity::OK : RequirementSeverity::Warning,
      ],
    ];
  }

}
