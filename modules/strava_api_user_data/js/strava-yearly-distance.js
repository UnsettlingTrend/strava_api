/**
 * @file
 * Keeps the Strava yearly distance totals in step with the chart legend.
 *
 * Clicking a year in the Chart.js legend hides or shows its line. The totals
 * under the chart then cover only the years whose lines are showing.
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

  // A plugin runs on every Chart.js chart on the page, so it only acts on the
  // charts inside a yearly distance block. "afterUpdate" fires on the first
  // draw and whenever a legend click shows or hides a dataset.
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
    },
  });
})(Drupal);
