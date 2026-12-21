<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\State\StateInterface;

/**
 * Schedules background imports of Strava activities.
 *
 * Each page of activities becomes one queue item, so a cron run does a bounded
 * amount of work, a rate-limited or failed run resumes from the same page, and
 * a large first import spreads itself across several cron runs.
 */
class StravaActivitySync {

  /**
   * Name of the queue (and of its worker plugin).
   */
  public const QUEUE = 'strava_activity_import';

  /**
   * State key holding the time a sync was last queued.
   */
  public const LAST_SYNC_STATE = 'strava_api_user_data.last_sync';

  /**
   * Defaults used when the settings have never been saved.
   */
  public const DEFAULTS = [
    'enabled' => TRUE,
    'sync_interval' => 3600,
    'full_refresh_interval' => 604800,
  ];

  public function __construct(
    private readonly QueueFactory $queueFactory,
    private readonly StateInterface $state,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StravaActivityImporter $importer,
  ) {}

  /**
   * Returns a setting, falling back to its default.
   */
  public function setting(string $key): mixed {
    return $this->configFactory->get('strava_api_user_data.settings')->get($key) ?? self::DEFAULTS[$key];
  }

  /**
   * Queues a sync when background sync is enabled and one is due.
   *
   * @return bool
   *   TRUE if a sync was queued.
   */
  public function enqueueIfDue(): bool {
    if (!$this->setting('enabled') || $this->pending() > 0) {
      return FALSE;
    }

    $now = time();
    if ($now - (int) $this->state->get(self::LAST_SYNC_STATE, 0) < (int) $this->setting('sync_interval')) {
      return FALSE;
    }

    // A full pass also refreshes edits made to older activities.
    $refresh = (int) $this->setting('full_refresh_interval');
    $full = $refresh > 0 && $now - (int) $this->state->get(StravaActivityImporter::LAST_FULL_STATE, 0) >= $refresh;
    $this->enqueue($full);
    return TRUE;
  }

  /**
   * Queues a sync starting at page 1.
   *
   * @param bool $full
   *   TRUE to walk the whole history. FALSE for only new activities, which
   *   still becomes a full pass until one has completed.
   */
  public function enqueue(bool $full = FALSE): void {
    $full = $full || !$this->importer->isFullImportComplete();
    $this->queue()->createItem([
      'page' => 1,
      'after' => $full ? NULL : $this->importer->latestStartDate(),
      'full' => $full,
    ]);
    $this->state->set(self::LAST_SYNC_STATE, time());
  }

  /**
   * Queues the page after the one just processed.
   */
  public function enqueueNextPage(array $item): void {
    $this->queue()->createItem(['page' => (int) $item['page'] + 1] + $item);
  }

  /**
   * Returns the number of pages waiting in the queue.
   */
  public function pending(): int {
    return $this->queue()->numberOfItems();
  }

  private function queue(): QueueInterface {
    return $this->queueFactory->get(self::QUEUE);
  }

}
