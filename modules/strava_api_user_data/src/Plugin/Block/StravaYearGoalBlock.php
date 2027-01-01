<?php

declare(strict_types=1);

namespace Drupal\strava_api_user_data\Plugin\Block;

use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A yearly mileage goal: miles so far, and whether the pace will reach it.
 *
 * A chart of the running total through the year against the straight line
 * that would end the year exactly on the goal, and a calculation from the
 * average miles per day so far: where that average would end the year, and
 * whether the runner is ahead of or behind the schedule for the goal.
 *
 * Days are counted on the athlete's clock (each activity's local start date),
 * like the yearly distance block.
 */
#[Block(
  id: 'strava_year_goal',
  admin_label: new TranslatableMarkup('Strava miles this year (goal)'),
  category: new TranslatableMarkup('Strava'),
)]
class StravaYearGoalBlock extends BlockBase implements ContainerFactoryPluginInterface {

  private const METERS_PER_MILE = 1609.344;

  /**
   * The chart's colours (the Cove categorical palette).
   */
  private const COLOR_ACTUAL = '#257de0';
  private const COLOR_PACE = '#9aa0a6';
  private const COLOR_PROJECTED = '#f47230';

  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    private readonly Connection $database,
    private readonly ConfigFactoryInterface $configFactory,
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
      $container->get('database'),
      $container->get('config.factory'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function defaultConfiguration(): array {
    return [
      'goal' => 1000,
      'sport_types' => 'Run, TrailRun, VirtualRun',
      'tags' => '',
      'tags_mode' => 'include',
      'decimals' => 1,
      'show_chart' => TRUE,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $form['goal'] = [
      '#type' => 'number',
      '#title' => $this->t('Miles to run this year'),
      '#description' => $this->t('The goal for each calendar year.'),
      '#min' => 1,
      '#step' => 'any',
      '#required' => TRUE,
      '#default_value' => $this->configuration['goal'],
    ];
    $form['sport_types'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Sport types to count'),
      '#description' => $this->t('Comma-separated Strava sport types, e.g. "Run, TrailRun, VirtualRun". Leave empty to count every activity.'),
      '#default_value' => $this->configuration['sport_types'],
    ];
    $form['tags'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Activity tags'),
      '#description' => $this->t('Comma-separated Strava tags: WithPet, Recovery, Competition, ForACause, Commute. Matches activities with any of them. Leave empty to ignore tags. Run "drush strava:import-activities --full" once so older activities have their tags stored.'),
      '#default_value' => $this->configuration['tags'],
    ];
    $form['tags_mode'] = [
      '#type' => 'radios',
      '#title' => $this->t('Tag filter'),
      '#options' => [
        'include' => $this->t('Only activities with these tags'),
        'exclude' => $this->t('Only activities without these tags'),
      ],
      '#default_value' => $this->configuration['tags_mode'],
      '#states' => ['invisible' => [':input[name="settings[tags]"]' => ['empty' => TRUE]]],
    ];
    $form['decimals'] = [
      '#type' => 'number',
      '#title' => $this->t('Decimal places'),
      '#min' => 0,
      '#max' => 4,
      '#default_value' => $this->configuration['decimals'],
    ];
    $form['show_chart'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show the chart'),
      '#default_value' => $this->configuration['show_chart'],
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state): void {
    foreach (array_keys($this->defaultConfiguration()) as $key) {
      $this->configuration[$key] = $form_state->getValue($key);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function build(): array {
    $goal = (float) $this->configuration['goal'];
    $decimals = (int) $this->configuration['decimals'];
    $today = new \DateTimeImmutable('today');
    $year = (int) $today->format('Y');

    $build = [
      '#cache' => [
        'tags' => ['strava_activity_list'],
        // Today's numbers change at midnight.
        'max-age' => max(60, $today->modify('+1 day')->getTimestamp() - time()),
      ],
    ];
    if ($goal <= 0) {
      $build['message'] = ['#markup' => '<p>' . $this->t('Set a mileage goal in this block\'s settings.') . '</p>'];
      return $build;
    }

    $by_day = $this->milesByDay($year);
    $miles = array_sum($by_day);
    $days_in_year = (int) (new \DateTimeImmutable("$year-12-31"))->format('z') + 1;
    // Today counts as a day run in: the average is over the days so far.
    $elapsed = (int) $today->format('z') + 1;
    $remaining = $days_in_year - $elapsed;

    $average = $miles / $elapsed;
    $projected = $average * $days_in_year;
    $expected = $goal * $elapsed / $days_in_year;
    $difference = $miles - $expected;
    $reached = $miles >= $goal;
    // The day the goal is met at the average so far, if that is this year.
    $goal_date = NULL;
    if (!$reached && $average > 0) {
      $goal_day = (int) ceil($goal / $average);
      if ($goal_day <= $days_in_year) {
        $goal_date = (new \DateTimeImmutable("$year-01-01"))->modify('+' . ($goal_day - 1) . ' days')->format('F j, Y');
      }
    }
    // What each remaining day needs to add up to the goal.
    $needed = $remaining > 0 ? max(0.0, $goal - $miles) / $remaining : 0.0;

    if ($reached) {
      $status = 'reached';
      $summary = $this->t('Goal reached: @miles of @goal miles.', [
        '@miles' => number_format($miles, $decimals),
        '@goal' => number_format($goal, $decimals),
      ]);
    }
    elseif ($difference >= 0) {
      $status = 'ahead';
      $summary = $this->t('Ahead of schedule by @miles miles. At @avg miles a day you would finish the year with @projected miles.', [
        '@miles' => number_format($difference, $decimals),
        '@avg' => number_format($average, 2),
        '@projected' => number_format($projected, $decimals),
      ]);
    }
    else {
      $status = 'behind';
      $summary = $this->t('Behind schedule by @miles miles. At @avg miles a day you would finish the year with @projected miles; @needed miles a day from here reaches the goal.', [
        '@miles' => number_format(-$difference, $decimals),
        '@avg' => number_format($average, 2),
        '@projected' => number_format($projected, $decimals),
        '@needed' => number_format($needed, 2),
      ]);
    }

    if ($this->configuration['show_chart']) {
      $library = $this->configFactory->get('charts.settings')->get('charts_default_settings.library') ?: 'chartjs';
      $build['chart'] = $this->buildChart($by_day, $year, $days_in_year, $elapsed, $goal, $average, $library);
    }

    $build['summary'] = [
      '#theme' => 'strava_year_goal',
      '#status' => $status,
      '#summary' => $summary,
      '#miles' => number_format($miles, $decimals),
      '#goal' => number_format($goal, $decimals),
      '#percent' => (int) min(100, floor($miles / $goal * 100)),
      '#average' => number_format($average, 2),
      '#projected' => number_format($projected, $decimals),
      '#goal_date' => $goal_date,
      '#attached' => ['library' => ['strava_api_user_data/yearly_distance', 'strava_api_user_data/year_goal']],
    ];
    return $build;
  }

  /**
   * Builds the line chart: the running total, the pace to the goal, and where
   * the average so far would take the year.
   *
   * One point a week, from January 1st, and the last day of the year.
   */
  private function buildChart(array $by_day, int $year, int $days_in_year, int $elapsed, float $goal, float $average, string $library): array {
    // Day numbers (1 = January 1st) to plot.
    $days = range(1, $days_in_year, 7);
    if (end($days) !== $days_in_year) {
      $days[] = $days_in_year;
    }
    $start = new \DateTimeImmutable("$year-01-01");

    $labels = [];
    $actual = [];
    $pace = [];
    $projection = [];
    $running = 0.0;
    $cursor = 1;
    // Cumulative miles by day number.
    $cumulative = [];
    foreach ($by_day as $date => $miles) {
      $cumulative[(int) (new \DateTimeImmutable($date))->format('z') + 1] = $miles;
    }
    ksort($cumulative);
    foreach ($days as $day) {
      while ($cursor <= $day) {
        $running += $cumulative[$cursor] ?? 0.0;
        $cursor++;
      }
      $labels[] = $start->modify('+' . ($day - 1) . ' days')->format('M j');
      $actual[] = $day <= $elapsed ? round($running, 1) : NULL;
      $pace[] = round($goal * $day / $days_in_year, 1);
      $projection[] = $day >= $elapsed ? round($average * $day, 1) : NULL;
    }

    return [
      '#type' => 'chart',
      '#chart_type' => 'line',
      '#chart_library' => $library,
      '#legend' => TRUE,
      '#legend_position' => 'bottom',
      '#tooltips' => TRUE,
      'xaxis' => [
        '#type' => 'chart_xaxis',
        '#labels' => $labels,
      ],
      'yaxis' => [
        '#type' => 'chart_yaxis',
        '#title' => $this->t('Miles'),
        '#min' => 0,
      ],
      'actual' => [
        '#type' => 'chart_data',
        '#title' => $this->t('Miles run'),
        '#data' => $actual,
        '#color' => self::COLOR_ACTUAL,
        '#line_width' => 3,
      ],
      'pace' => [
        '#type' => 'chart_data',
        '#title' => $this->t('Pace for the goal'),
        '#data' => $pace,
        '#color' => self::COLOR_PACE,
        '#line_width' => 2,
      ],
      'projection' => [
        '#type' => 'chart_data',
        '#title' => $this->t('At the current average'),
        '#data' => $projection,
        '#color' => self::COLOR_PROJECTED,
        '#line_width' => 2,
      ],
    ];
  }

  /**
   * Miles run on each day of a year, by local date.
   *
   * @return array<string, float>
   *   Miles by "Y-m-d" date, for days with an activity.
   */
  private function milesByDay(int $year): array {
    $query = $this->database->select('strava_activity', 's');
    $query->addExpression('SUBSTR(s.start_date_local, 1, 10)', 'd');
    $query->addExpression('SUM(s.distance)', 'meters');
    $query->condition('s.start_date_local', $year . '-%', 'LIKE');
    if ($types = array_values(array_filter(array_map('trim', explode(',', (string) $this->configuration['sport_types']))))) {
      $query->condition('s.sport_type', $types, 'IN');
    }
    if ($tags = array_values(array_filter(array_map('trim', explode(',', (string) ($this->configuration['tags'] ?? '')))))) {
      // A subquery keeps one row per activity however many tags match.
      $tagged = $this->database->select('strava_activity__tags', 't')
        ->fields('t', ['entity_id'])
        ->condition('t.deleted', 0)
        ->condition('t.tags_value', $tags, 'IN');
      $tagged->where('t.entity_id = s.id');
      if (($this->configuration['tags_mode'] ?? 'include') === 'exclude') {
        $query->notExists($tagged);
      }
      else {
        $query->exists($tagged);
      }
    }
    $query->groupBy('d');

    $days = [];
    foreach ($query->execute() as $row) {
      $days[$row->d] = (float) $row->meters / self::METERS_PER_MILE;
    }
    return $days;
  }

}
