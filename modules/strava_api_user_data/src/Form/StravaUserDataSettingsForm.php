<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data\Form;

use Drupal\Component\Render\FormattableMarkup;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Render\Markup;
use Drupal\Core\Url;
use Drupal\ut_calendar\CalendarPalette;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\State\StateInterface;
use Drupal\strava_api_user_data\StravaActivityImporter;
use Drupal\strava_api_user_data\StravaActivitySync;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Settings for the background Strava activity sync.
 */
class StravaUserDataSettingsForm extends ConfigFormBase {

  /**
   * The ID of this module's calendar source (UT Calendar).
   */
  protected const CALENDAR_KIND = 'strava_activity';

  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    private readonly StravaActivitySync $sync,
    private readonly StateInterface $state,
    private readonly DateFormatterInterface $dateFormatter,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('strava_api_user_data.sync'),
      $container->get('state'),
      $container->get('date.formatter'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'strava_api_user_data_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['strava_api_user_data.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $intervals = [
      900 => $this->t('15 minutes'),
      1800 => $this->t('30 minutes'),
      3600 => $this->t('Hourly'),
      21600 => $this->t('Every 6 hours'),
      86400 => $this->t('Daily'),
    ];
    $refresh = [
      0 => $this->t('Never'),
      86400 => $this->t('Daily'),
      604800 => $this->t('Weekly'),
      2592000 => $this->t('Monthly'),
    ];

    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Import new activities in the background'),
      '#description' => $this->t('Runs on cron. Needs the activity:read_all Strava scope; see "drush strava:auth-url".'),
      '#default_value' => $this->sync->setting('enabled'),
    ];
    $form['sync_interval'] = [
      '#type' => 'select',
      '#title' => $this->t('Check for new activities'),
      '#options' => $intervals,
      '#default_value' => $this->sync->setting('sync_interval'),
      '#description' => $this->t('At most this often. It can only run as often as your cron does.'),
    ];
    $form['full_refresh_interval'] = [
      '#type' => 'select',
      '#title' => $this->t('Refresh every stored activity'),
      '#options' => $refresh,
      '#default_value' => $this->sync->setting('full_refresh_interval'),
      '#description' => $this->t('Re-reads the whole history to catch edits made on Strava to older activities (renames, corrected distances). Uses one API request per 200 activities.'),
    ];

    $last = (int) $this->state->get(StravaActivitySync::LAST_SYNC_STATE, 0);
    $last_full = (int) $this->state->get(StravaActivityImporter::LAST_FULL_STATE, 0);
    $form['status'] = [
      '#type' => 'details',
      '#title' => $this->t('Status'),
      '#open' => TRUE,
      'list' => [
        '#theme' => 'item_list',
        '#items' => [
          $this->t('Last sync queued: @time', ['@time' => $last ? $this->dateFormatter->format($last, 'short') : $this->t('never')]),
          $this->t('Last full pass completed: @time', ['@time' => $last_full ? $this->dateFormatter->format($last_full, 'short') : $this->t('never')]),
          $this->t('Pages waiting in the queue: @count', ['@count' => $this->sync->pending()]),
        ],
      ],
    ];

    $this->buildCalendarSection($form);

    return parent::buildForm($form, $form_state);
  }

  /**
   * The colour and shape of activities on the calendar (UT Calendar).
   *
   * Set here, and kept where the calendar reads them (ut_calendar.settings:
   * kinds.strava_activity); the calendar's own settings page links here.
   */
  protected function buildCalendarSection(array &$form): void {
    if (!\Drupal::hasService('ut_calendar.palette')) {
      return;
    }
    /** @var \Drupal\ut_calendar\CalendarPalette $palette */
    $palette = \Drupal::service('ut_calendar.palette');
    $definition = \Drupal::service('plugin.manager.ut_calendar_source')->getDefinition(self::CALENDAR_KIND, FALSE);
    if (!$definition) {
      return;
    }
    $style = $palette->style(self::CALENDAR_KIND, $definition);

    $colors = [];
    foreach ($palette->getRoles() as $key => $info) {
      $colors[$key] = Markup::create('<span class="ut-calendar-swatch" aria-hidden="true" style="background: ' . $palette->roleCss($key) . '"></span> ' . htmlspecialchars((string) $info['label'], ENT_QUOTES));
    }
    $colors[CalendarPalette::CUSTOM] = $this->t('Another colour');
    $shapes = [];
    foreach ($palette->getShapes() as $shape => $info) {
      $shapes[$shape] = new FormattableMarkup('<span class="ut-calendar-shape" aria-hidden="true">@glyph</span> @label', ['@glyph' => $info['glyph'], '@label' => $info['label']]);
    }

    $form['calendar'] = [
      '#type' => 'details',
      '#title' => $this->t('Calendar'),
      '#description' => $this->t('Strava activities are shown on the <a href=":url">calendar</a>, each with this colour and shape. They are seen only by those who may administer Strava activities.', [
        ':url' => Url::fromRoute('ut_calendar.page')->toString(),
      ]),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#attributes' => ['class' => ['ut-calendar-kind'], 'data-ut-kind' => self::CALENDAR_KIND],
      'preview' => [
        '#markup' => new FormattableMarkup('<p class="ut-calendar-preview"><span class="ut-calendar-preview__swatch" aria-hidden="true"></span> @label</p>', ['@label' => $definition['label']]),
      ],
      'color' => [
        '#type' => 'radios',
        '#title' => $this->t('Colour'),
        '#options' => $colors,
        '#default_value' => $style['role'] ?: CalendarPalette::CUSTOM,
        '#attributes' => ['class' => ['ut-calendar-colors']],
      ],
      'custom_color' => [
        '#type' => 'color',
        '#title' => $this->t('Colour'),
        '#title_display' => 'invisible',
        '#default_value' => $this->hex6($style['custom_color'] ?: '#374151'),
        '#states' => ['visible' => [':input[name="calendar[color]"]' => ['value' => CalendarPalette::CUSTOM]]],
      ],
      'shape' => [
        '#type' => 'radios',
        '#title' => $this->t('Shape'),
        '#options' => $shapes,
        '#default_value' => $style['shape'] ?: 'star',
        '#attributes' => ['class' => ['ut-calendar-shapes']],
      ],
    ];

    // The calendar's own form script draws the swatches and the preview.
    $form['#attached']['library'][] = 'ut_calendar/settings';
    $role_css = [];
    foreach (array_keys($palette->getRoles()) as $role) {
      $role_css[$role] = $palette->roleCss($role);
    }
    $form['#attached']['drupalSettings']['utCalendarSettings'] = [
      'properties' => array_column($palette->getRoles(), 'property'),
      'roles' => $role_css,
      'shapes' => array_map(fn (array $shape) => $shape['glyph'], $palette->getShapes()),
      'custom' => CalendarPalette::CUSTOM,
    ];
  }

  /**
   * A #rrggbb colour (the colour field takes no #rgb).
   */
  protected function hex6(string $hex): string {
    return strlen($hex) === 4 ? '#' . $hex[1] . $hex[1] . $hex[2] . $hex[2] . $hex[3] . $hex[3] : $hex;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->config('strava_api_user_data.settings')
      ->set('enabled', (bool) $form_state->getValue('enabled'))
      ->set('sync_interval', (int) $form_state->getValue('sync_interval'))
      ->set('full_refresh_interval', (int) $form_state->getValue('full_refresh_interval'))
      ->save();

    // The calendar's colour and shape go where the calendar reads them.
    $calendar = $form_state->getValue('calendar');
    if (is_array($calendar) && \Drupal::hasService('ut_calendar.palette')) {
      $palette = \Drupal::service('ut_calendar.palette');
      $settings = $this->configFactory()->getEditable('ut_calendar.settings');
      $kinds = $settings->get('kinds') ?? [];
      $kinds[self::CALENDAR_KIND] = [
        'color' => isset($palette->getRoles()[$calendar['color'] ?? '']) ? $calendar['color'] : CalendarPalette::CUSTOM,
        'custom_color' => $palette->isHex((string) ($calendar['custom_color'] ?? '')) ? $calendar['custom_color'] : '',
        'shape' => isset($palette->getShapes()[$calendar['shape'] ?? '']) ? $calendar['shape'] : 'star',
      ];
      $settings->set('kinds', $kinds)->save();
    }
    parent::submitForm($form, $form_state);
  }

}
