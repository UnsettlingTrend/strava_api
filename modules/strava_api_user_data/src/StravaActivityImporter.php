<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\State\StateInterface;
use Drupal\strava_api\StravaRouteClient;
use Psr\Log\LoggerInterface;

/**
 * Imports the authorized athlete's Strava activities as strava_activity entities.
 *
 * Re-running is safe: activities are matched on their Strava ID and updated in
 * place, never duplicated.
 */
class StravaActivityImporter {

  /**
   * Activities requested per API page (Strava's maximum).
   */
  public const PER_PAGE = 200;

  /**
   * State key set once a full import has walked the whole history.
   *
   * Strava lists newest activities first, so an incremental run is only
   * trustworthy after one complete pass; until then every run is a full one.
   */
  public const FULL_IMPORT_STATE = 'strava_api_user_data.full_import_complete';

  /**
   * State key holding the time the last full pass finished.
   */
  public const LAST_FULL_STATE = 'strava_api_user_data.last_full_import';

  public function __construct(
    private readonly StravaRouteClient $client,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerInterface $logger,
    private readonly StateInterface $state,
  ) {}

  /**
   * Imports activities from Strava, page after page, in one go.
   *
   * @param bool $full
   *   TRUE to walk the athlete's entire history and refresh every stored
   *   activity. FALSE to fetch only activities that started after the newest
   *   one already imported; this still does a full run until one full import
   *   has completed.
   * @param int|null $maxPages
   *   Stop after this many API pages (useful to stay inside Strava's rate
   *   limit). NULL for no limit.
   * @param callable|null $progress
   *   Called after each page with (page, created so far, updated so far).
   *
   * @return array
   *   Keys: created (int), updated (int), pages (int), complete (bool). When
   *   "complete" is FALSE the run stopped early, because of $maxPages or
   *   because a request failed (for example Strava's rate limit); rerun later,
   *   as upserts make that safe.
   */
  public function import(bool $full = FALSE, ?int $maxPages = NULL, ?callable $progress = NULL): array {
    $full = $full || !$this->isFullImportComplete();
    $after = $full ? NULL : $this->latestStartDate();

    $result = ['created' => 0, 'updated' => 0, 'pages' => 0, 'complete' => FALSE];
    $page = 1;

    while ($maxPages === NULL || $result['pages'] < $maxPages) {
      $outcome = $this->importPage($page, $after);
      if ($outcome === NULL) {
        return $result;
      }

      $result['pages']++;
      $result['created'] += $outcome['created'];
      $result['updated'] += $outcome['updated'];
      if ($progress) {
        $progress($page, $result['created'], $result['updated']);
      }

      if ($outcome['last']) {
        $result['complete'] = TRUE;
        if ($full) {
          $this->markFullImportComplete();
        }
        break;
      }
      $page++;
    }

    $this->logger->info('Strava activity import: @created created, @updated updated over @pages page(s).', [
      '@created' => $result['created'],
      '@updated' => $result['updated'],
      '@pages' => $result['pages'],
    ]);
    return $result;
  }

  /**
   * Fetches and saves one page of activities.
   *
   * @param int $page
   *   1-based page number.
   * @param int|null $after
   *   Only fetch activities that started after this Unix timestamp.
   *
   * @return array|null
   *   Keys: created (int), updated (int), last (bool; TRUE when this was the
   *   final page). NULL when the request failed, for example because of
   *   Strava's rate limit.
   */
  public function importPage(int $page, ?int $after = NULL): ?array {
    $activities = $this->client->fetchAthleteActivities($page, self::PER_PAGE, $after);
    if ($activities === NULL) {
      $this->logger->warning('Strava activity import stopped on page @page: request failed.', ['@page' => $page]);
      return NULL;
    }

    $storage = $this->entityTypeManager->getStorage('strava_activity');
    return $this->saveActivities($storage, $activities) + [
      // A short (or empty) page is the last one.
      'last' => count($activities) < self::PER_PAGE,
    ];
  }

  /**
   * Whether a full pass over the athlete's history has finished.
   */
  public function isFullImportComplete(): bool {
    return (bool) $this->state->get(self::FULL_IMPORT_STATE, FALSE);
  }

  /**
   * Records that a full pass over the athlete's history has finished.
   */
  public function markFullImportComplete(): void {
    $this->state->setMultiple([
      self::FULL_IMPORT_STATE => TRUE,
      self::LAST_FULL_STATE => time(),
    ]);
  }

  /**
   * Returns the start timestamp of the newest imported activity, if any.
   */
  public function latestStartDate(): ?int {
    $storage = $this->entityTypeManager->getStorage('strava_activity');
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->sort('start_date', 'DESC')
      ->range(0, 1)
      ->execute();
    if (!$ids) {
      return NULL;
    }
    $start = (int) $storage->load(reset($ids))->get('start_date')->value;
    return $start > 0 ? $start : NULL;
  }

  /**
   * Creates or updates entities for one page of API results.
   *
   * @return array
   *   Keys: created (int), updated (int).
   */
  private function saveActivities(EntityStorageInterface $storage, array $activities): array {
    $counts = ['created' => 0, 'updated' => 0];

    $ids = [];
    foreach ($activities as $activity) {
      if (is_array($activity) && isset($activity['id'])) {
        $ids[] = (int) $activity['id'];
      }
    }
    if (!$ids) {
      return $counts;
    }

    $existing = [];
    $entity_ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('strava_id', $ids, 'IN')
      ->execute();
    foreach ($storage->loadMultiple($entity_ids) as $entity) {
      $existing[(int) $entity->get('strava_id')->value] = $entity;
    }

    foreach ($activities as $activity) {
      if (!is_array($activity) || !isset($activity['id'])) {
        continue;
      }
      $strava_id = (int) $activity['id'];
      $values = $this->mapValues($activity);

      if (isset($existing[$strava_id])) {
        $entity = $existing[$strava_id];
        foreach ($values as $field => $value) {
          $entity->set($field, $value);
        }
        $counts['updated']++;
      }
      else {
        $entity = $storage->create(['strava_id' => $strava_id] + $values);
        $counts['created']++;
      }
      $entity->save();
    }

    return $counts;
  }

  /**
   * Maps a Strava SummaryActivity payload to entity field values.
   */
  private function mapValues(array $a): array {
    $start = isset($a['start_date']) ? strtotime((string) $a['start_date']) : FALSE;

    return [
      'name' => (string) ($a['name'] ?? ''),
      'sport_type' => $a['sport_type'] ?? ($a['type'] ?? NULL),
      'activity_type' => $a['type'] ?? NULL,
      'workout_type' => $a['workout_type'] ?? NULL,
      'start_date' => $start === FALSE ? NULL : $start,
      'start_date_local' => $a['start_date_local'] ?? NULL,
      'timezone' => $a['timezone'] ?? NULL,
      'distance' => $a['distance'] ?? NULL,
      'moving_time' => $a['moving_time'] ?? NULL,
      'elapsed_time' => $a['elapsed_time'] ?? NULL,
      'total_elevation_gain' => $a['total_elevation_gain'] ?? NULL,
      'elev_high' => $a['elev_high'] ?? NULL,
      'elev_low' => $a['elev_low'] ?? NULL,
      'average_speed' => $a['average_speed'] ?? NULL,
      'max_speed' => $a['max_speed'] ?? NULL,
      'average_heartrate' => $a['average_heartrate'] ?? NULL,
      'max_heartrate' => $a['max_heartrate'] ?? NULL,
      'average_cadence' => $a['average_cadence'] ?? NULL,
      'average_watts' => $a['average_watts'] ?? NULL,
      'max_watts' => $a['max_watts'] ?? NULL,
      'weighted_average_watts' => $a['weighted_average_watts'] ?? NULL,
      'kilojoules' => $a['kilojoules'] ?? NULL,
      'average_temp' => $a['average_temp'] ?? NULL,
      'start_lat' => $a['start_latlng'][0] ?? NULL,
      'start_lng' => $a['start_latlng'][1] ?? NULL,
      'end_lat' => $a['end_latlng'][0] ?? NULL,
      'end_lng' => $a['end_latlng'][1] ?? NULL,
      'summary_polyline' => $a['map']['summary_polyline'] ?? NULL,
      'gear_id' => $a['gear_id'] ?? NULL,
      'device_name' => $a['device_name'] ?? NULL,
      // Strava's activity tags (WithPet, Recovery, ...). Absent on payloads
      // from before Strava added them, which clears any stored tags.
      'tags' => array_values(array_unique(array_filter(
        is_array($a['tags'] ?? NULL) ? $a['tags'] : [],
        fn($tag) => is_string($tag) && $tag !== '',
      ))),
      'commute' => (bool) ($a['commute'] ?? FALSE),
      'trainer' => (bool) ($a['trainer'] ?? FALSE),
      'manual' => (bool) ($a['manual'] ?? FALSE),
      'private' => (bool) ($a['private'] ?? FALSE),
      'kudos_count' => (int) ($a['kudos_count'] ?? 0),
      'comment_count' => (int) ($a['comment_count'] ?? 0),
      'achievement_count' => (int) ($a['achievement_count'] ?? 0),
      'athlete_count' => (int) ($a['athlete_count'] ?? 0),
      'photo_count' => (int) ($a['photo_count'] ?? 0),
      'pr_count' => (int) ($a['pr_count'] ?? 0),
      'raw_data' => json_encode($a, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    ];
  }

}
