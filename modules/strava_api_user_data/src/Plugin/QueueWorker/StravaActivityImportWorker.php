<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\strava_api_user_data\StravaActivityImporter;
use Drupal\strava_api_user_data\StravaActivitySync;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Imports one page of Strava activities, then queues the next page.
 */
#[QueueWorker(
  id: StravaActivitySync::QUEUE,
  title: new TranslatableMarkup('Strava activity import'),
  cron: ['time' => 60],
)]
class StravaActivityImportWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly StravaActivityImporter $importer,
    private readonly StravaActivitySync $sync,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('strava_api_user_data.activity_importer'),
      $container->get('strava_api_user_data.sync'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $outcome = $this->importer->importPage((int) $data['page'], $data['after'] ?? NULL);

    if ($outcome === NULL) {
      // Most likely Strava's rate limit. Keep this page queued and stop the
      // queue for this cron run; it is retried on the next one.
      throw new SuspendQueueException('Strava request failed; will retry on a later cron run.');
    }

    if (!$outcome['last']) {
      $this->sync->enqueueNextPage($data);
    }
    elseif (!empty($data['full'])) {
      $this->importer->markFullImportComplete();
    }
  }

}
