<?php
declare(strict_types=1);
namespace Drupal\strava_api;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
/**
 * Lightweight client for reading Strava route payloads.
 *
 * Handles OAuth token refresh automatically: proactively refreshes when the
 * stored access token is within 5 minutes of expiry, and retries once on a
 * 401 in case the token expired between requests.
 *
 * The OAuth tokens live in Drupal's State, not in config. Strava issues a new
 * refresh token on every refresh, so they change at runtime and must not be
 * overridden by settings.php, environment variables or exported config (a
 * deploy would otherwise restore stale ones). The access_token, refresh_token
 * and token_expires config values are only a seed, used until the first
 * authorization or refresh stores tokens in State.
 */
class StravaRouteClient {

  /**
   * State key holding the current OAuth tokens.
   */
  public const TOKEN_STATE = 'strava_api.tokens';

  /**
   * Cache tag on rendered event cards, cleared hourly on cron.
   */
  public const EVENT_CACHE_TAG = 'strava_api_club_event';

  private const API_BASE = 'https://www.strava.com/api/v3';
  private const TOKEN_URL = 'https://www.strava.com/oauth/token';
  private const REFRESH_BUFFER = 300;

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly LoggerInterface $logger,
    private readonly CacheBackendInterface $cache,
    private readonly StateInterface $state,
  ) {}

  /**
   * Returns the current OAuth tokens.
   *
   * @return array
   *   Keys: access_token (string), refresh_token (string), expires_at (int
   *   Unix timestamp, 0 when unknown).
   */
  public function getTokens(): array {
    $stored = $this->state->get(self::TOKEN_STATE);
    if (is_array($stored) && trim((string) ($stored['access_token'] ?? '')) !== '') {
      return [
        'access_token' => trim((string) $stored['access_token']),
        'refresh_token' => trim((string) ($stored['refresh_token'] ?? '')),
        'expires_at' => (int) ($stored['expires_at'] ?? 0),
      ];
    }

    // Nothing stored yet: fall back to the config values as a seed.
    $config = $this->configFactory->get('strava_api.settings');
    return [
      'access_token' => trim((string) $config->get('access_token')),
      'refresh_token' => trim((string) $config->get('refresh_token')),
      'expires_at' => (int) $config->get('token_expires'),
    ];
  }

  /**
   * Stores OAuth tokens in State.
   */
  public function saveTokens(string $accessToken, string $refreshToken, int $expiresAt = 0): void {
    $this->state->set(self::TOKEN_STATE, [
      'access_token' => trim($accessToken),
      'refresh_token' => trim($refreshToken),
      'expires_at' => $expiresAt,
    ]);
  }

  /**
   * Fetches one of a club's group events, cached.
   *
   * Strava no longer lists this endpoint in its API reference, so callers must
   * cope with NULL: it may stop answering without notice.
   *
   * @param string $club
   *   The club's numeric ID or URL slug.
   * @param string $eventId
   *   The group event ID.
   */
  public function fetchClubEvent(string $club, string $eventId): ?array {
    $cid = 'strava_api:club_event:' . $club . ':' . $eventId;
    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }

    $event = NULL;
    $clubId = ctype_digit($club) ? $club : $this->clubId($club, $eventId);
    if ($clubId !== NULL) {
      foreach ($this->apiGet('/clubs/' . $clubId . '/group_events', $eventId) ?? [] as $candidate) {
        if (is_array($candidate) && (string) ($candidate['id'] ?? '') === $eventId) {
          $event = $candidate;
          break;
        }
      }
    }

    // Remember failures briefly, so a broken endpoint isn't hit on every view.
    $this->cache->set($cid, $event, time() + ($event ? 3600 : 300));
    return $event;
  }

  /**
   * Finds a club's numeric ID from its URL slug.
   *
   * The events endpoint only takes the ID, and Strava can only look up slugs
   * among the clubs the authorized athlete belongs to.
   */
  private function clubId(string $slug, string $eventId): ?string {
    foreach ($this->apiGet('/athlete/clubs', $eventId) ?? [] as $club) {
      if (is_array($club) && strcasecmp((string) ($club['url'] ?? ''), $slug) === 0) {
        return (string) $club['id'];
      }
    }
    return NULL;
  }

  /**
   * Fetches route details from Strava, refreshing the token if needed.
   */
  public function fetchRoute(string $routeId): ?array {
    return $this->apiGet('/routes/' . $routeId, $routeId);
  }

  /**
   * Fetches a route's distance/altitude/latlng streams from Strava.
   */
  public function fetchRouteStreams(string $routeId): ?array {
    return $this->apiGet('/routes/' . $routeId . '/streams', $routeId);
  }

  /**
   * Fetches one page of the authorized athlete's activities (summary data).
   *
   * Requires the activity:read (or activity:read_all) OAuth scope.
   *
   * @param int $page
   *   1-based page number.
   * @param int $perPage
   *   Activities per page (Strava allows at most 200).
   * @param int|null $after
   *   Only return activities that started after this Unix timestamp.
   *
   * @return array|null
   *   The activities on the page (empty past the last page), or NULL when the
   *   request failed (including Strava rate limiting).
   */
  public function fetchAthleteActivities(int $page = 1, int $perPage = 200, ?int $after = NULL): ?array {
    $query = ['page' => max(1, $page), 'per_page' => min(200, max(1, $perPage))];
    if ($after !== NULL && $after > 0) {
      $query['after'] = $after;
    }
    return $this->request('/athlete/activities', $query);
  }

  /**
   * Issues a GET request for a numeric resource ID.
   */
  private function apiGet(string $path, string $routeId): ?array {
    if (!ctype_digit($routeId)) {
      return NULL;
    }
    return $this->request($path);
  }

  /**
   * Issues a GET request against Strava, refreshing the token if needed.
   *
   * @param string $path
   *   API path beginning with a slash.
   * @param array $query
   *   Optional query-string parameters.
   */
  private function request(string $path, array $query = []): ?array {
    $token = $this->getValidToken();
    if ($token === NULL) {
      return NULL;
    }

    try {
      $response = $this->doRequest($path, $token, $query);

      // On 401, attempt one token refresh and retry.
      if ($response->getStatusCode() === 401) {
        $token = $this->refreshToken();
        if ($token === NULL) {
          $this->logger->warning('Unable to fetch Strava @path: token refresh failed.', ['@path' => $path]);
          return NULL;
        }
        $response = $this->doRequest($path, $token, $query);
      }

      if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
        $this->logger->warning('Unable to fetch Strava @path: Strava API returned HTTP @status.', [
          '@path' => $path,
          '@status' => $response->getStatusCode(),
        ]);
        return NULL;
      }

      $payload = json_decode((string) $response->getBody(), TRUE);
      return is_array($payload) ? $payload : NULL;
    }
    catch (\Throwable $e) {
      $this->logger->warning('Unable to fetch Strava @path: @message', [
        '@path' => $path,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Issues a single GET request against the Strava API.
   */
  private function doRequest(string $path, string $token, array $query = []): ResponseInterface {
    return $this->httpClient->request('GET', self::API_BASE . $path, [
      'query' => $query,
      'headers' => ['Authorization' => 'Bearer ' . $token, 'Accept' => 'application/json'],
      'http_errors' => FALSE,
      'timeout' => 15,
    ]);
  }

  /**
   * Returns a valid access token, refreshing proactively if near expiry.
   */
  private function getValidToken(): ?string {
    $tokens  = $this->getTokens();
    $token   = $tokens['access_token'];
    $expires = $tokens['expires_at'];

    if ($token === '') {
      $this->logger->warning('Strava API: no access token configured.');
      return NULL;
    }

    // Proactively refresh if the token expires within the buffer window.
    if ($expires > 0 && time() >= ($expires - self::REFRESH_BUFFER)) {
      return $this->refreshToken() ?? $token;
    }

    return $token;
  }

  /**
   * Exchanges the refresh token for a new access token and persists it.
   *
   * @return string|null The new access token, or NULL on failure.
   */
  private function refreshToken(): ?string {
    $config        = $this->configFactory->get('strava_api.settings');
    $client_id     = trim((string) $config->get('client_id'));
    $client_secret = trim((string) $config->get('client_secret'));
    $refresh_token = $this->getTokens()['refresh_token'];

    if ($client_id === '' || $client_secret === '' || $refresh_token === '') {
      $this->logger->warning('Strava API: cannot refresh token — client_id, client_secret, or refresh_token not configured.');
      return NULL;
    }

    try {
      $response = $this->httpClient->request('POST', self::TOKEN_URL, [
        'form_params' => [
          'client_id'     => $client_id,
          'client_secret' => $client_secret,
          'refresh_token' => $refresh_token,
          'grant_type'    => 'refresh_token',
        ],
        'http_errors' => FALSE,
        'timeout'     => 15,
      ]);

      if ($response->getStatusCode() !== 200) {
        $body = (string) $response->getBody();
        $this->logger->warning('Strava token refresh failed with HTTP @status: @body', [
          '@status' => $response->getStatusCode(),
          '@body'   => $body,
        ]);
        return NULL;
      }

      $data = json_decode((string) $response->getBody(), TRUE);
      if (empty($data['access_token'])) {
        $this->logger->warning('Strava token refresh returned an unexpected response.');
        return NULL;
      }

      $this->saveTokens(
        $data['access_token'],
        $data['refresh_token'] ?? $refresh_token,
        (int) ($data['expires_at'] ?? 0),
      );

      $this->logger->info('Strava access token refreshed successfully.');
      return $data['access_token'];
    }
    catch (\Throwable $e) {
      $this->logger->warning('Strava token refresh threw an exception: @message', ['@message' => $e->getMessage()]);
      return NULL;
    }
  }

}
