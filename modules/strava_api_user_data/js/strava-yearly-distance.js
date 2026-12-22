/**
 * @file
 * Keeps the Strava yearly distance totals in step with the chart legend, and
 * adds "This Year" / "All Time" buttons that drive the same year selection.
 *
 * Clicking a year in the Chart.js legend hides or shows its line. The totals
 * under the chart then cover only the years whose lines are showing. The
 * buttons set that selection in one click, and light up to match it: "This
 * Year" when only the current year is showing, "All Time" when every year is,
 * and neither when the legend has been used to pick some other combination.
 */

/* global Chart */
(function (Drupal) {
  if (typeof Chart === 'undefined') {
    return;
  }

  function format(number, decimals) {
    return number.toLocaleString('en-US', {
      minimumFractionDigits: decimals,
      maximumFractionDigits: decimals,
    });
  }

  function setText(root, name, text) {
    const element = root.querySelector(`[data-strava-total="${name}"]`);
    if (element) {
      element.textContent = text;
    }
  }

  /**
   * Returns which preset the chart's current year selection matches.
   *
   * @return {string}
   *   'all', 'current' or 'custom'.
   */
  function currentMode(chart, thisYear) {
    const visible = chart.data.datasets.filter((dataset, index) =>
      chart.isDatasetVisible(index),
    );
    if (visible.length === chart.data.datasets.length) {
      return 'all';
    }
    if (visible.length === 1 && visible[0].label === thisYear) {
      return 'current';
    }
    return 'custom';
  }

  /**
   * Builds the button group above the chart, once per block.
   */
  function ensureToggle(block, thisYear) {
    let group = block.querySelector('.strava-yearly-distance__toggle');
    if (group) {
      return group;
    }

    group = document.createElement('div');
    group.className = 'strava-yearly-distance__toggle';
    group.setAttribute('role', 'group');
    group.setAttribute('aria-label', Drupal.t('Years shown'));

    [
      ['current', Drupal.t('This Year')],
      ['all', Drupal.t('All Time')],
    ].forEach(([mode, label]) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'strava-yearly-distance__toggle-button';
      button.dataset.stravaMode = mode;
      button.setAttribute('aria-pressed', 'false');
      button.textContent = label;
      button.addEventListener('click', () => {
        // The chart is looked up at click time: it is replaced if the block is
        // ever redrawn.
        const chart = group.stravaChart;
        if (!chart) {
          return;
        }
        chart.data.datasets.forEach((dataset, index) => {
          chart.setDatasetVisibility(
            index,
            mode === 'all' || dataset.label === thisYear,
          );
        });
        chart.update();
      });
      group.append(button);
    });

    block.insertBefore(group, block.firstChild);
    return group;
  }

  // A plugin runs on every Chart.js chart on the page, so it only acts on the
  // charts inside a yearly distance block. "afterUpdate" fires on the first
  // draw and whenever a legend click or a button shows or hides a dataset.
  Chart.register({
    id: 'stravaYearlyTotals',
    afterUpdate(chart) {
      const block = chart.canvas.closest('[data-strava-yearly]');
      const stats = block && block.querySelector('.strava-yearly-distance');
      if (!stats) {
        return;
      }

      const years = JSON.parse(stats.dataset.years || '{}');
      const decimals = parseInt(stats.dataset.decimals, 10) || 0;
      let distance = 0;
      let count = 0;

      chart.data.datasets.forEach((dataset, index) => {
        const year = years[dataset.label];
        if (year && chart.isDatasetVisible(index)) {
          distance += year.distance;
          count += year.count;
        }
      });

      setText(stats, 'distance', format(distance, decimals));
      setText(stats, 'count', format(count, 0));
      const label = stats.querySelector('[data-strava-label="count"]');
      if (label) {
        label.textContent =
          count === 1 ? stats.dataset.labelOne : stats.dataset.labelMany;
      }

      const thisYear = stats.dataset.year;
      const group = ensureToggle(block, thisYear);
      group.stravaChart = chart;
      const mode = currentMode(chart, thisYear);
      group
        .querySelectorAll('.strava-yearly-distance__toggle-button')
        .forEach((button) => {
          const active = button.dataset.stravaMode === mode;
          button.setAttribute('aria-pressed', active ? 'true' : 'false');
          button.classList.toggle('is-active', active);
        });
    },
  });
})(Drupal);
