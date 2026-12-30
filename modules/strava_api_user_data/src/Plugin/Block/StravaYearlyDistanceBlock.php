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
 * Shows distance totals for the current year, with an area chart by year.
 *
 * The chart has one line per year across a January-December axis, so years
 * can be compared month by month. Years are taken from each activity's local
 * start time, so a run on New Year's Eve counts toward the year it happened in
 * on the athlete's clock.
 */
#[Block(
  id: 'strava_yearly_distance',
  admin_label: new TranslatableMarkup('Strava distance this year'),
  category: new TranslatableMarkup('Strava'),
)]
class StravaYearlyDistanceBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * Unit => [meters per unit, suffix, label].
   */
  private const UNITS = [
    'miles' => [1609.344, 'mi', 'Miles'],
    'kilometers' => [1000.0, 'km', 'Kilometers'],
  ];

  /**
   * Line colors, newest year first (the Cove categorical palette).
   */
  private const COLORS = ['#257de0', '#f47230', '#00b894', '#f2a600', '#ee7fac', '#6a4ce2', '#ec4647', '#008a17'];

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
      'sport_types' => 'Run, TrailRun, VirtualRun',
      'tags' => '',
      'tags_mode' => 'include',
      'unit' => 'miles',
      'decimals' => 1,
      'show_count' => TRUE,
      'show_chart' => TRUE,
      'cumulative' => TRUE,
      'years' => 5,
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state): array {
    $form['sport_types'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Sport types to include'),
      '#description' => $this->t('Comma-separated Strava sport types, e.g. "Run, TrailRun, VirtualRun". Leave empty to total every activity.'),
      '#default_value' => $this->configuration['sport_types'],
    ];
    $form['tags'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Activity tags'),
      '#description' => $this->t('Comma-separated Strava tags: WithPet, Recovery, Competition, ForACause, Commute. Matches activities with any of them. Leave empty to ignore tags. Run "drush strava:import-activities --full" once so older activities have their tags stored.'),
      '#default_value' => $this->configuration['tags'],
    ];
    $form['tags_mode'] = [
      '#type' => 'select',
      '#title' => $this->t('Tag filter'),
      '#options' => [
        'include' => $this->t('Only activities with these tags'),
        'exclude' => $this->t('Only activities without these tags'),
      ],
      '#default_value' => $this->configuration['tags_mode'],
      '#states' => ['invisible' => [':input[name="settings[tags]"]' => ['empty' => TRUE]]],
    ];
    $form['unit'] = [
      '#type' => 'select',
      '#title' => $this->t('Unit'),
      '#options' => array_map(fn(array $u) => $this->t($u[2]), self::UNITS),
      '#default_value' => $this->configuration['unit'],
    ];
    $form['decimals'] = [
      '#type' => 'number',
      '#title' => $this->t('Decimal places'),
      '#min' => 0,
      '#max' => 4,
      '#default_value' => $this->configuration['decimals'],
    ];
    $form['show_count'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show the number of activities this year under the chart'),
      '#default_value' => $this->configuration['show_count'],
    ];
    $form['show_chart'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show an area chart comparing years'),
      '#default_value' => $this->configuration['show_chart'],
    ];
    $form['cumulative'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Chart the running total'),
      '#description' => $this->t('Each line climbs through the year to that year\'s total. Uncheck to chart each month\'s distance instead.'),
      '#default_value' => $this->configuration['cumulative'],
    ];
    $form['years'] = [
      '#type' => 'number',
      '#title' => $this->t('Years to chart'),
      '#description' => $this->t('The current year plus this many years in total, newest first. 0 charts every year with activities.'),
      '#min' => 0,
      '#max' => 8,
      '#default_value' => $this->configuration['years'],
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
    $year = (int) date('Y');
    $month = (int) date('n');
    [$divisor, $suffix] = self::UNITS[$this->configuration['unit']] ?? self::UNITS['miles'];
    $decimals = (int) $this->configuration['decimals'];

    [$totals, $counts] = $this->yearlyStats();
    $library = $this->configFactory->get('charts.settings')->get('charts_default_settings.library') ?: 'chartjs';

    $build = [
      '#prefix' => '<div class="strava-yearly-distance-block" data-strava-yearly>',
      '#suffix' => '</div>',
      '#cache' => [
        'tags' => ['strava_activity_list'],
        // The totals must roll over on January 1st.
        'max-age' => max(60, mktime(0, 0, 0, 1, 1, $year + 1) - time()),
      ],
    ];

    // The chart leads; the totals sit underneath it. The totals cover the
    // years on the chart (every year is selected until one is toggled off in
    // the legend), or just this year when there is no chart.
    $years = [$year];
    if ($this->configuration['show_chart'] && $totals) {
      $years = $this->chartYears($totals, $year);
      $build['chart'] = $this->buildChart($totals, $years, $year, $month, $divisor, $suffix, $library);
    }

    $by_year = [];
    foreach ($years as $y) {
      $by_year[$y] = [
        'distance' => array_sum($totals[$y] ?? []) / $divisor,
        'count' => (int) ($counts[$y] ?? 0),
      ];
    }
    $libraries = ['strava_api_user_data/yearly_distance'];
    // Only Chart.js is wired up to update the totals from the legend.
    if ($library === 'chartjs' && count($years) > 1) {
      $libraries[] = 'strava_api_user_data/yearly_distance_chartjs';
    }
    $build['summary'] = [
      '#theme' => 'strava_yearly_distance',
      '#year' => $year,
      '#years_json' => json_encode($by_year),
      '#decimals' => $decimals,
      '#distance' => number_format(array_sum(array_column($by_year, 'distance')), $decimals),
      '#unit' => $suffix,
      '#count' => $this->configuration['show_count'] ? array_sum(array_column($by_year, 'count')) : NULL,
      '#attached' => ['library' => $libraries],
    ];
    return $build;
  }

  /**
   * Returns the years to chart, newest first.
   *
   * @param array $totals
   *   Meters by year and month: [year => [month => meters]].
   *
   * @return int[]
   *   Years, always including the current one.
   */
  private function chartYears(array $totals, int $year): array {
    $years = array_keys($totals + [$year => []]);
    rsort($years);
    $limit = (int) $this->configuration['years'];
    return $limit > 0 ? array_slice($years, 0, $limit) : $years;
  }

  /**
   * Builds the area chart: one series per year over January-December.
   *
   * @param array $totals
   *   Meters by year and month number: [year => [month => meters]].
   * @param int[] $years
   *   The years to chart, newest first.
   */
  private function buildChart(array $totals, array $years, int $year, int $month, float $divisor, string $suffix, string $library): array {
    $chart = [
      '#type' => 'chart',
      '#chart_type' => 'area',
      '#chart_library' => $library,
      '#legend' => TRUE,
      '#legend_position' => 'bottom',
      '#tooltips' => TRUE,
      'xaxis' => [
        '#type' => 'chart_xaxis',
        '#labels' => ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'],
      ],
      'yaxis' => [
        '#type' => 'chart_yaxis',
        '#title' => $this->t('@unit', ['@unit' => $suffix === 'mi' ? 'Miles' : 'Kilometers']),
        '#min' => 0,
      ],
    ];

    $index = 0;
    foreach ($years as $y) {
      $by_month = $totals[$y] ?? [];
      $running = 0.0;
      $data = [];
      for ($m = 1; $m <= 12; $m++) {
        // The current year stops at the current month instead of falling flat.
        if ($y === $year && $m > $month) {
          $data[] = NULL;
          continue;
        }
        $meters = (float) ($by_month[$m] ?? 0);
        $value = $this->configuration['cumulative'] ? ($running += $meters) : $meters;
        $data[] = round($value / $divisor, 1);
      }
      $chart['series_' . $y] = [
        '#type' => 'chart_data',
        '#title' => (string) $y,
        '#data' => $data,
        '#color' => self::COLORS[$index % count(self::COLORS)],
        '#line_width' => $y === $year ? 3 : 2,
      ];
      $index++;
    }
    return $chart;
  }

  /**
   * Sums distance and counts activities by year and month of local start time.
   *
   * @return array
   *   A pair: meters as [year => [month number => meters]], and activity
   *   counts as [year => count].
   */
  private function yearlyStats(): array {
    $query = $this->database->select('strava_activity', 's');
    $query->addExpression('SUBSTR(s.start_date_local, 1, 4)', 'y');
    $query->addExpression('SUBSTR(s.start_date_local, 6, 2)', 'm');
    $query->addExpression('SUM(s.distance)', 'meters');
    $query->addExpression('COUNT(*)', 'n');
    $query->isNotNull('s.start_date_local');
    if ($types = $this->sportTypes()) {
      $query->condition('s.sport_type', $types, 'IN');
    }
    if ($tags = $this->tagList()) {
      // A subquery keeps one row per activity however many tags match.
      $tagged = $this->database->select('strava_activity__tags', 't')
        ->fields('t', ['entity_id'])
        ->condition('t.deleted', 0)
        ->condition('t.tags_value', $tags, 'IN');
      $tagged->where('t.entity_id = s.id');
      if ($this->configuration['tags_mode'] === 'exclude') {
        $query->notExists($tagged);
      }
      else {
        $query->exists($tagged);
      }
    }
    $query->groupBy('y')->groupBy('m');

    $totals = [];
    $counts = [];
    foreach ($query->execute() as $row) {
      $totals[(int) $row->y][(int) $row->m] = (float) $row->meters;
      $counts[(int) $row->y] = ($counts[(int) $row->y] ?? 0) + (int) $row->n;
    }
    return [$totals, $counts];
  }

  /**
   * Returns the configured sport types as a list.
   */
  private function sportTypes(): array {
    return array_values(array_filter(array_map('trim', explode(',', (string) $this->configuration['sport_types']))));
  }

  /**
   * Returns the configured activity tags as a list.
   */
  private function tagList(): array {
    return array_values(array_filter(array_map('trim', explode(',', (string) ($this->configuration['tags'] ?? '')))));
  }

}
