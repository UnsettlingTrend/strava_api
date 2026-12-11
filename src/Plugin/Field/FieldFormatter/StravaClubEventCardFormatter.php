<?php

declare(strict_types=1);

namespace Drupal\strava_api\Plugin\Field\FieldFormatter;

use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\strava_api\StravaRouteClient;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Shows a link to a Strava club event as a card.
 *
 * Falls back to a plain "View and RSVP on Strava" button when Strava returns
 * nothing for the event.
 */
#[FieldFormatter(
  id: 'strava_club_event_card',
  label: new TranslatableMarkup('Strava club event card'),
  field_types: ['link'],
)]
class StravaClubEventCardFormatter extends FormatterBase implements ContainerFactoryPluginInterface {

  /**
   * The Strava client.
   */
  protected StravaRouteClient $client;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = new static($plugin_id, $plugin_definition, $configuration['field_definition'], $configuration['settings'], $configuration['label'], $configuration['view_mode'], $configuration['third_party_settings']);
    $instance->client = $container->get('strava_api.route_client');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = [];
    foreach ($items as $delta => $item) {
      if (!preg_match('~^https?://(?:www\.)?strava\.com/clubs/([\w-]+)/group_events/(\d+)~', (string) $item->uri, $matches)) {
        continue;
      }
      [, $club, $event_id] = $matches;
      $event = $this->client->fetchClubEvent($club, $event_id);
      // The site's Strava account can see members-only events; the public
      // page must not repeat their details.
      if (!empty($event['private'])) {
        $event = NULL;
      }

      $elements[$delta] = [
        '#theme' => 'strava_club_event_card',
        '#url' => 'https://www.strava.com/clubs/' . $club . '/group_events/' . $event_id,
        '#title' => $event['title'] ?? NULL,
        '#start' => $event ? $this->occurrence($event, $items) : NULL,
        '#address' => $event['address'] ?? NULL,
        '#description' => $event['description'] ?? NULL,
        '#attached' => ['library' => ['strava_api/strava_club_event_card']],
        '#cache' => [
          'contexts' => ['timezone'],
          'tags' => [StravaRouteClient::EVENT_CACHE_TAG],
          'max-age' => $event ? 3600 : 300,
        ],
      ];
    }
    return $elements;
  }

  /**
   * Picks which date of a (possibly repeating) event to show.
   *
   * @return int|null
   *   The occurrence on the same day as the host entity, if it has a date,
   *   otherwise the next one.
   */
  protected function occurrence(array $event, FieldItemListInterface $items): ?int {
    $times = array_filter(array_map('strtotime', $event['upcoming_occurrences'] ?? []));
    $entity = $items->getEntity();
    if ($entity->hasField('date_and_time') && ($value = $entity->get('date_and_time')->value)) {
      $day = (new DrupalDateTime($value, 'UTC'))->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d');
      foreach ($times as $time) {
        if (date('Y-m-d', $time) === $day) {
          return $time;
        }
      }
    }
    return $times ? reset($times) : NULL;
  }

}
