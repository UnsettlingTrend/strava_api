<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data;

use Drupal\search_api\Entity\Index;

/**
 * Puts Strava activities in the calendar's Search API index.
 *
 * The same index UT Calendar reads for events, runs and races (its setting
 * "index"), so activities are searchable alongside them and can be shown on
 * the calendar.
 */
final class CalendarIndex {

  /**
   * The search datasource of Strava activities.
   */
  public const DATASOURCE = 'entity:strava_activity';

  /**
   * The index field holding an activity's start.
   */
  public const START_FIELD = 'strava_start_date';

  /**
   * Adds the datasource and start date to the calendar's index, if needed.
   *
   * Does nothing where UT Calendar or Search API is not installed, the index
   * is missing, or it already has both.
   *
   * @return bool
   *   Whether the index was changed (its content then needs indexing).
   */
  public static function ensure(): bool {
    $handler = \Drupal::moduleHandler();
    if (!$handler->moduleExists('ut_calendar') || !$handler->moduleExists('search_api')) {
      return FALSE;
    }
    $id = \Drupal::config('ut_calendar.settings')->get('index');
    $index = $id ? Index::load($id) : NULL;
    if (!$index || !\Drupal::entityTypeManager()->hasDefinition('strava_activity')) {
      return FALSE;
    }

    $changed = FALSE;
    if (!$index->isValidDatasource(self::DATASOURCE)) {
      $datasource = \Drupal::getContainer()->get('plugin.manager.search_api.datasource')
        ->createInstance(self::DATASOURCE, ['#index' => $index]);
      $index->addDatasource($datasource);
      $changed = TRUE;
    }
    if (!isset($index->getFields()[self::START_FIELD])) {
      $field = \Drupal::getContainer()->get('search_api.fields_helper')->createField($index, self::START_FIELD, [
        'label' => 'Strava activity start',
        'datasource_id' => self::DATASOURCE,
        'property_path' => 'start_date',
        'type' => 'date',
      ]);
      $index->addField($field);
      $changed = TRUE;
    }
    if ($changed) {
      $index->save();
    }
    return $changed;
  }

}
