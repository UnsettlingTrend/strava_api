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
 * Formats a Strava length stored in meters (distance, elevation) in a chosen unit.
 */
#[FieldFormatter(
  id: 'strava_distance',
  label: new TranslatableMarkup('Strava distance (unit conversion)'),
  field_types: ['float'],
)]
class StravaDistanceFormatter extends FormatterBase {

  /**
   * Fields on strava_activity that hold meters.
   */
  private const FIELDS = ['distance', 'total_elevation_gain', 'elev_high', 'elev_low'];

  /**
   * Unit => [meters per unit, suffix, label].
   */
  private const UNITS = [
    'miles' => [1609.344, 'mi', 'Miles'],
    'kilometers' => [1000.0, 'km', 'Kilometers'],
    'feet' => [0.3048, 'ft', 'Feet'],
    'meters' => [1.0, 'm', 'Meters'],
  ];

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings(): array {
    return [
      'unit' => 'miles',
      'decimals' => 2,
      'show_suffix' => TRUE,
    ] + parent::defaultSettings();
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
    $form['unit'] = [
      '#type' => 'select',
      '#title' => $this->t('Unit'),
      '#options' => array_map(fn(array $u) => $this->t($u[2]), self::UNITS),
      '#default_value' => $this->getSetting('unit'),
      '#description' => $this->t('Strava stores values in meters.'),
    ];
    $form['decimals'] = [
      '#type' => 'number',
      '#title' => $this->t('Decimal places'),
      '#min' => 0,
      '#max' => 6,
      '#default_value' => $this->getSetting('decimals'),
    ];
    $form['show_suffix'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show unit abbreviation (e.g. "mi")'),
      '#default_value' => $this->getSetting('show_suffix'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary(): array {
    $unit = self::UNITS[$this->getSetting('unit')] ?? self::UNITS['miles'];
    return [
      $this->t('Unit: @unit, @decimals decimal place(s)', [
        '@unit' => $this->t($unit[2]),
        '@decimals' => (int) $this->getSetting('decimals'),
      ]),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    [$divisor, $suffix] = self::UNITS[$this->getSetting('unit')] ?? self::UNITS['miles'];
    $decimals = (int) $this->getSetting('decimals');

    $elements = [];
    foreach ($items as $delta => $item) {
      if ($item->value === NULL || $item->value === '') {
        continue;
      }
      $text = number_format((float) $item->value / $divisor, $decimals);
      $elements[$delta] = ['#markup' => $this->getSetting('show_suffix') ? $text . ' ' . $suffix : $text];
    }
    return $elements;
  }

}
