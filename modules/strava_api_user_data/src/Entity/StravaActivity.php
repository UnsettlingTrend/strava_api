<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data\Entity;

use Drupal\Core\Entity\Attribute\ContentEntityType;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityChangedTrait;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\strava_api_user_data\StravaActivityListBuilder;
use Drupal\views\EntityViewsData;

/**
 * An activity imported from the authorized Strava athlete's account.
 *
 * Holds the commonly used summary fields as queryable base fields, plus the
 * full Strava payload in "raw_data" so nothing returned by the API is lost.
 */
#[ContentEntityType(
  id: 'strava_activity',
  label: new TranslatableMarkup('Strava activity'),
  label_collection: new TranslatableMarkup('Strava activities'),
  label_singular: new TranslatableMarkup('Strava activity'),
  label_plural: new TranslatableMarkup('Strava activities'),
  entity_keys: [
    'id' => 'id',
    'uuid' => 'uuid',
    'label' => 'name',
  ],
  handlers: [
    'list_builder' => StravaActivityListBuilder::class,
    'views_data' => EntityViewsData::class,
    'route_provider' => [
      'html' => AdminHtmlRouteProvider::class,
    ],
  ],
  links: [
    'collection' => '/admin/content/strava-activities',
  ],
  admin_permission: 'administer strava activities',
  base_table: 'strava_activity',
)]
class StravaActivity extends ContentEntityBase {

  use EntityChangedTrait;

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type): array {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['strava_id'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Strava ID'))
      ->setDescription(new TranslatableMarkup('The activity ID on Strava.'))
      ->setSetting('size', 'big')
      ->setSetting('unsigned', TRUE)
      ->setRequired(TRUE)
      ->addConstraint('UniqueField')
      ->setDisplayConfigurable('view', TRUE);

    $fields['name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Name'))
      ->setSetting('max_length', 255)
      ->setDisplayConfigurable('view', TRUE);

    $fields['sport_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Sport type'))
      ->setSetting('max_length', 64)
      ->setDisplayConfigurable('view', TRUE);

    $fields['activity_type'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Activity type'))
      ->setDescription(new TranslatableMarkup("Strava's legacy, coarser type (e.g. Run, Ride)."))
      ->setSetting('max_length', 64)
      ->setDisplayConfigurable('view', TRUE);

    $fields['workout_type'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Workout type'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['start_date'] = BaseFieldDefinition::create('timestamp')
      ->setLabel(new TranslatableMarkup('Start date (UTC)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['start_date_local'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Start date (local)'))
      ->setDescription(new TranslatableMarkup('Local wall-clock start time as reported by Strava (ISO 8601).'))
      ->setSetting('max_length', 32)
      ->setDisplayConfigurable('view', TRUE);

    $fields['timezone'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Timezone'))
      ->setSetting('max_length', 128)
      ->setDisplayConfigurable('view', TRUE);

    // Metric values below are stored exactly as Strava reports them: meters,
    // seconds and meters per second.
    $fields['distance'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Distance (m)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['moving_time'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Moving time (s)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['elapsed_time'] = BaseFieldDefinition::create('integer')
      ->setLabel(new TranslatableMarkup('Elapsed time (s)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['total_elevation_gain'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Total elevation gain (m)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['elev_high'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Highest elevation (m)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['elev_low'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Lowest elevation (m)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['average_speed'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Average speed (m/s)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['max_speed'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Max speed (m/s)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['average_heartrate'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Average heart rate (bpm)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['max_heartrate'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Max heart rate (bpm)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['average_cadence'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Average cadence'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['average_watts'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Average power (W)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['max_watts'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Max power (W)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['weighted_average_watts'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Weighted average power (W)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['kilojoules'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Energy (kJ)'))
      ->setDisplayConfigurable('view', TRUE);

    $fields['average_temp'] = BaseFieldDefinition::create('float')
      ->setLabel(new TranslatableMarkup('Average temperature (°C)'))
      ->setDisplayConfigurable('view', TRUE);

    foreach ([
      'start_lat' => 'Start latitude',
      'start_lng' => 'Start longitude',
      'end_lat' => 'End latitude',
      'end_lng' => 'End longitude',
    ] as $name => $label) {
      $fields[$name] = BaseFieldDefinition::create('float')
        ->setLabel(new TranslatableMarkup($label))
        ->setDisplayConfigurable('view', TRUE);
    }

    $fields['summary_polyline'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Summary polyline'))
      ->setDescription(new TranslatableMarkup('Simplified encoded route polyline.'));

    $fields['gear_id'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Gear ID'))
      ->setSetting('max_length', 64)
      ->setDisplayConfigurable('view', TRUE);

    $fields['device_name'] = BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Device name'))
      ->setSetting('max_length', 255)
      ->setDisplayConfigurable('view', TRUE);

    foreach ([
      'commute' => 'Commute',
      'trainer' => 'Trainer',
      'manual' => 'Manual entry',
      'private' => 'Private',
    ] as $name => $label) {
      $fields[$name] = BaseFieldDefinition::create('boolean')
        ->setLabel(new TranslatableMarkup($label))
        ->setDefaultValue(FALSE)
        ->setDisplayConfigurable('view', TRUE);
    }

    $fields['tags'] = static::tagsFieldDefinition();

    foreach ([
      'kudos_count' => 'Kudos',
      'comment_count' => 'Comments',
      'achievement_count' => 'Achievements',
      'athlete_count' => 'Athletes',
      'photo_count' => 'Photos',
      'pr_count' => 'PRs',
    ] as $name => $label) {
      $fields[$name] = BaseFieldDefinition::create('integer')
        ->setLabel(new TranslatableMarkup($label))
        ->setDefaultValue(0)
        ->setDisplayConfigurable('view', TRUE);
    }

    $fields['raw_data'] = BaseFieldDefinition::create('string_long')
      ->setLabel(new TranslatableMarkup('Raw data'))
      ->setDescription(new TranslatableMarkup('Full Strava API payload for this activity (JSON).'));

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(new TranslatableMarkup('Imported'));

    $fields['changed'] = BaseFieldDefinition::create('changed')
      ->setLabel(new TranslatableMarkup('Last updated'));

    return $fields;
  }

  /**
   * Defines the multi-value activity tags field.
   *
   * Shared with the update hook that adds the field to existing sites.
   * Values are Strava's tag names: WithPet, Recovery, Competition,
   * ForACause and Commute.
   */
  public static function tagsFieldDefinition(): BaseFieldDefinition {
    return BaseFieldDefinition::create('string')
      ->setLabel(new TranslatableMarkup('Tags'))
      ->setDescription(new TranslatableMarkup('Activity tags applied on Strava, e.g. WithPet, Recovery, Competition, ForACause, Commute.'))
      ->setSetting('max_length', 64)
      ->setCardinality(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED)
      ->setDisplayConfigurable('view', TRUE);
  }

}
