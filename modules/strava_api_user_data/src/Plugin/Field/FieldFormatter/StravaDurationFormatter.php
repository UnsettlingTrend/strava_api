<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Formats a Strava duration stored in seconds as hours:minutes:seconds.
 */
#[FieldFormatter(
  id: 'strava_duration',
  label: new TranslatableMarkup('Strava duration (h:mm:ss)'),
  field_types: ['integer'],
)]
class StravaDurationFormatter extends FormatterBase {

  /**
   * Fields on strava_activity that hold seconds.
   */
  private const FIELDS = ['moving_time', 'elapsed_time'];

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings(): array {
    return ['format' => 'hms'] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getTargetEntityTypeId() === 'strava_activity'
      && in_array($field_definition->getName(), self::FIELDS, TRUE);
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form = parent::settingsForm($form, $form_state);
    $form['format'] = [
      '#type' => 'select',
      '#title' => $this->t('Format'),
      '#options' => [
        'hms' => $this->t('Hours:minutes:seconds (1:05:09)'),
        'hm' => $this->t('Hours:minutes (1:05)'),
      ],
      '#default_value' => $this->getSetting('format'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary(): array {
    return [
      $this->getSetting('format') === 'hm'
        ? $this->t('Format: hours:minutes')
        : $this->t('Format: hours:minutes:seconds'),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = [];
    foreach ($items as $delta => $item) {
      if ($item->value === NULL || $item->value === '') {
        continue;
      }
      $seconds = max(0, (int) $item->value);
      $hours = intdiv($seconds, 3600);
      $minutes = intdiv($seconds % 3600, 60);
      $elements[$delta] = ['#markup' => $this->getSetting('format') === 'hm'
        ? sprintf('%d:%02d', $hours, $minutes)
        : sprintf('%d:%02d:%02d', $hours, $minutes, $seconds % 60),
      ];
    }
    return $elements;
  }

}
