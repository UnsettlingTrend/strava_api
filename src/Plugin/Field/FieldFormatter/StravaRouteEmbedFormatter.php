<?php
declare(strict_types=1);
namespace Drupal\strava_api\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\Attribute\FieldFormatter;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\FormatterBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Renders a Strava route with Strava's own embed widget.
 *
 * Needs only the route ID: no Strava API call, no saved polyline. Strava's
 * embed script (strava-embeds.com/embed.js) finds the placeholder element and
 * draws the route itself, so nothing is downloaded for a route that isn't
 * shown.
 */
#[FieldFormatter(
  id: 'strava_route_embed',
  label: new TranslatableMarkup('Strava Route Embed'),
  field_types: ['string'],
)]
class StravaRouteEmbedFormatter extends FormatterBase {

  /**
   * {@inheritdoc}
   */
  public static function defaultSettings(): array {
    return ['style' => 'standard'] + parent::defaultSettings();
  }

  /**
   * {@inheritdoc}
   */
  public function settingsForm(array $form, FormStateInterface $form_state): array {
    $form = parent::settingsForm($form, $form_state);
    $form['style'] = [
      '#type' => 'select',
      '#title' => $this->t('Embed style'),
      '#options' => $this->styles(),
      '#default_value' => $this->getSetting('style'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function settingsSummary(): array {
    return [$this->t('Embed style: @style', ['@style' => $this->styles()[$this->getSetting('style')] ?? $this->getSetting('style')])];
  }

  /**
   * {@inheritdoc}
   */
  public function viewElements(FieldItemListInterface $items, $langcode): array {
    $elements = [];
    foreach ($items as $delta => $item) {
      $route_id = trim($item->value ?? '');
      // Strava route IDs are numeric; anything else would not embed.
      if ($route_id === '' || !ctype_digit($route_id)) {
        continue;
      }
      $elements[$delta] = [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#attributes' => [
          'class' => ['strava-embed-placeholder'],
          'data-embed-type' => 'route',
          'data-embed-id' => $route_id,
          'data-style' => $this->getSetting('style'),
        ],
        '#attached' => ['library' => ['strava_api/strava_route_embed']],
      ];
    }
    return $elements;
  }

  /**
   * The embed styles Strava offers.
   */
  protected function styles(): array {
    return [
      'standard' => $this->t('Standard'),
      'hybrid' => $this->t('Hybrid'),
    ];
  }

}
