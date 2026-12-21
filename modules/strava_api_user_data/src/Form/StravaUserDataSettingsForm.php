<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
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

    return parent::buildForm($form, $form_state);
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
    parent::submitForm($form, $form_state);
  }

}
