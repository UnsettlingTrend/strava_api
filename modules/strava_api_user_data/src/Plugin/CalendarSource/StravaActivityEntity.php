<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data\Plugin\CalendarSource;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\IndexInterface;
use Drupal\strava_api_user_data\CalendarIndex;
use Drupal\ut_calendar\Attribute\CalendarSource;
use Drupal\ut_calendar\CalendarSourceBase;

/**
 * Strava activities, on the UT Calendar where a site has it.
 *
 * Discovered only by UT Calendar's plugin manager, so this needs nothing from
 * that module until it is installed. Colour and shape are set on this
 * module's settings page (see StravaUserDataSettingsForm), which writes them
 * where the calendar reads them; the calendar's own settings page links here.
 *
 * Who sees them is decided by the entity's access: by default only those who
 * may administer Strava activities, since the athlete's training is private.
 */
#[CalendarSource(
  id: 'strava_activity',
  label: new TranslatableMarkup('Strava activity'),
  glyph: 'star',
  color: 'primary_alt',
  datasource: 'entity:strava_activity',
  start_field: CalendarIndex::START_FIELD,
  weight: 30,
  style_route: 'strava_api_user_data.settings',
)]
class StravaActivityEntity extends CalendarSourceBase {

  /**
   * {@inheritdoc}
   */
  public function isAvailable(IndexInterface $index): bool {
    return \Drupal::entityTypeManager()->hasDefinition('strava_activity') && parent::isAvailable($index);
  }

  /**
   * {@inheritdoc}
   *
   * From the start (a timestamp) for the activity's elapsed time.
   */
  public function getDates(EntityInterface $entity): array {
    $start = (int) $entity->get('start_date')->value;
    if (!$start) {
      return [];
    }
    $elapsed = (int) $entity->get('elapsed_time')->value;
    return [[
      $this->localFromTimestamp($start),
      $elapsed > 0 ? $this->localFromTimestamp($start + $elapsed) : NULL,
      FALSE,
    ]];
  }

  /**
   * {@inheritdoc}
   *
   * The sport, how far, and how long.
   */
  public function describe(EntityInterface $entity): array {
    $parts = [];
    if ($sport = (string) $entity->get('sport_type')->value) {
      $parts[] = trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $sport));
    }
    if ($meters = (float) $entity->get('distance')->value) {
      $parts[] = sprintf('%.2f mi (%.2f km)', $meters / 1609.344, $meters / 1000);
    }
    if ($seconds = (int) $entity->get('moving_time')->value) {
      $hours = intdiv($seconds, 3600);
      $parts[] = $hours
        ? sprintf('%d:%02d:%02d', $hours, intdiv($seconds % 3600, 60), $seconds % 60)
        : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }
    return ['description' => implode(' · ', $parts), 'where' => ''];
  }

  /**
   * {@inheritdoc}
   *
   * Activities have no page on the site: the link goes to Strava.
   */
  public function getUrl(EntityInterface $entity): string {
    return 'https://www.strava.com/activities/' . (int) $entity->get('strava_id')->value;
  }

}
