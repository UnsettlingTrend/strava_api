<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Url;

/**
 * Admin listing of imported Strava activities, newest first.
 */
class StravaActivityListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  protected function getEntityIds(): array {
    $query = $this->getStorage()->getQuery()
      ->accessCheck(TRUE)
      ->sort('start_date', 'DESC');
    if ($this->limit) {
      $query->pager($this->limit);
    }
    return array_values($query->execute());
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'start_date' => $this->t('Date'),
      'name' => $this->t('Name'),
      'sport_type' => $this->t('Sport'),
      'distance' => $this->t('Distance (mi)'),
      'moving_time' => $this->t('Moving time'),
      'elevation' => $this->t('Elevation gain (ft)'),
      'strava_id' => $this->t('Strava ID'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    $start = (int) $entity->get('start_date')->value;
    $seconds = (int) $entity->get('moving_time')->value;
    $strava_id = $entity->get('strava_id')->value;

    return [
      'start_date' => $start ? gmdate('Y-m-d', $start) : '',
      'name' => $entity->label(),
      'sport_type' => $entity->get('sport_type')->value,
      'distance' => number_format((float) $entity->get('distance')->value / 1609.344, 2),
      'moving_time' => sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60),
      'elevation' => number_format((float) $entity->get('total_elevation_gain')->value * 3.28084),
      'strava_id' => [
        'data' => [
          '#type' => 'link',
          '#title' => $strava_id,
          '#url' => Url::fromUri('https://www.strava.com/activities/' . $strava_id),
        ],
      ],
    ] + parent::buildRow($entity);
  }

}
