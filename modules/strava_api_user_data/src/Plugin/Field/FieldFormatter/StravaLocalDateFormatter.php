<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data\Plugin\Field\FieldFormatter;

use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Formats the activity's local start time using a Drupal date format.
 *
 * Strava's start_date_local is the wall-clock time where the activity took
 * place, but is sent with a misleading "Z" suffix. It is displayed as-is, with
 * no timezone shift, so a 7:30 am run always reads 7:30 am.
 */
#[FieldFormatter(
  id: 'strava_local_date',
  label: new TranslatableMarkup('Strava local date/time'),
  field_types: ['string'],
)]
class StravaLocalDateFormatter extends FormatterBase implements ContainerFactoryPluginInterface {

  public function __construct(
    string $plugin_id,
    mixed $plugin_definition,
    FieldDefinitionInterface $field_definition,
    array $settings,
    string $label,
    string $view_mode,
    array $third_party_settings,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $label, $view_mode, $third_party_settings);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['label'],
      $configuration['view_mode'],
      $configuration['third_party_settings'],
      $container->get('date.formatter'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings(): array {
    return [
      'date_format' => 'medium',
      'custom_date_format' => '',
    ] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getTargetEntityTypeId() === 'strava_activity'
      && $field_definition->getName() === 'start_date_local';
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form = parent::settingsForm($form, $form_state);

    $options = [];
    foreach ($this->entityTypeManager->getStorage('date_format')->loadMultiple() as $id => $format) {
      $options[$id] = $format->label() . ' (' . $this->dateFormatter->format(1767225600, $id, '', 'UTC') . ')';
    }
    $options['custom'] = $this->t('Custom');

    $form['date_format'] = [
      '#type' => 'select',
      '#title' => $this->t('Date format'),
      '#options' => $options,
      '#default_value' => $this->getSetting('date_format'),
    ];
    $form['custom_date_format'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Custom date format'),
      '#description' => $this->t('Only used when the date format above is "Custom". A <a href="https://www.php.net/manual/datetime.format.php#refsect1-datetime.format-parameters" target="_blank">PHP date format</a>, e.g. "l, F j, Y \a\t g:i a".'),
      '#default_value' => $this->getSetting('custom_date_format'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary(): array {
    $format = $this->getSetting('date_format');
    if ($format === 'custom') {
      return [$this->t('Custom format: @format', ['@format' => $this->getSetting('custom_date_format')])];
    }
    return [$this->t('Date format: @format', ['@format' => $format])];
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $type = $this->getSetting('date_format');
    $custom = $type === 'custom' ? (string) $this->getSetting('custom_date_format') : '';

    $elements = [];
    foreach ($items as $delta => $item) {
      $timestamp = $item->value ? strtotime((string) $item->value) : FALSE;
      if ($timestamp === FALSE) {
        continue;
      }
      // The stored string is already local wall-clock time, so format it as
      // UTC to show it unchanged.
      $elements[$delta] = [
        '#markup' => $this->dateFormatter->format($timestamp, $type, $custom, 'UTC', $langcode),
        '#cache' => ['contexts' => ['languages:language_interface']],
      ];
    }
    return $elements;
  }

}
