<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data\Drush\Commands;

use Drupal\strava_api_user_data\StravaActivityImporter;
use Drupal\strava_api_user_data\StravaActivitySync;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands for importing Strava activities.
 */
final class StravaUserDataCommands extends DrushCommands {

  public function __construct(
    private readonly StravaActivityImporter $importer,
    private readonly StravaActivitySync $sync,
  ) {
    parent::__construct();
  }

  public static function create(ContainerInterface $container): self {
    return new self(
      $container->get('strava_api_user_data.activity_importer'),
      $container->get('strava_api_user_data.sync'),
    );
  }

  /**
   * Import the authorized athlete's Strava activities.
   *
   * Needs the activity:read_all scope: run "drush strava:auth-url
   * --scope=read,activity:read_all" and authorize again if the import returns
   * nothing or fails with HTTP 401/403.
   */
  #[CLI\Command(name: 'strava:import-activities', aliases: ['strava-import'])]
  #[CLI\Option(name: 'full', description: 'Walk the whole account history and refresh every stored activity, instead of only fetching activities newer than the latest import.')]
  #[CLI\Option(name: 'max-pages', description: 'Stop after this many pages of 200 activities (Strava rate limits are 100 requests per 15 minutes and 1,000 per day).')]
  #[CLI\Usage(name: 'drush strava:import-activities', description: 'Import activities newer than the latest one already stored (the first run is always a full import).')]
  #[CLI\Usage(name: 'drush strava:import-activities --full', description: 'Import (or refresh) every activity on the account.')]
  public function importActivities(array $options = ['full' => FALSE, 'max-pages' => NULL]): void {
    $max_pages = $options['max-pages'] !== NULL ? max(1, (int) $options['max-pages']) : NULL;

    $result = $this->importer->import(
      (bool) $options['full'],
      $max_pages,
      fn(int $page, int $created, int $updated) => $this->io()->writeln(sprintf('Page %d done: %d created, %d updated so far.', $page, $created, $updated)),
    );

    $summary = sprintf('%d created, %d updated over %d page(s).', $result['created'], $result['updated'], $result['pages']);
    if ($result['complete']) {
      $this->io()->success('Import finished: ' . $summary);
    }
    else {
      $this->io()->warning('Import stopped early (page limit reached or a Strava request failed; see the strava_api log): ' . $summary . ' Run it again to continue.');
    }
  }

  /**
   * Queue a background import of Strava activities, as cron would.
   *
   * The queued pages are imported by cron, or right away with
   * "drush queue:run strava_activity_import".
   */
  #[CLI\Command(name: 'strava:sync-activities', aliases: ['strava-sync'])]
  #[CLI\Option(name: 'full', description: 'Queue a pass over the whole history instead of only new activities.')]
  #[CLI\Usage(name: 'drush strava:sync-activities', description: 'Queue an import of new activities.')]
  public function syncActivities(array $options = ['full' => FALSE]): void {
    if ($this->sync->pending() > 0) {
      $this->io()->warning(sprintf('%d page(s) are already queued; nothing added.', $this->sync->pending()));
      return;
    }
    $this->sync->enqueue((bool) $options['full']);
    $this->io()->success('Queued. Run cron, or "drush queue:run ' . StravaActivitySync::QUEUE . '", to import it.');
  }

}
