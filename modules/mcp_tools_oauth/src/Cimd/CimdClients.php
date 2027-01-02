<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth\Cimd;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\consumers\Entity\ConsumerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Url;
use Drupal\simple_oauth\Oauth2ScopeProviderInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The clients this site knows by their client ID metadata document.
 *
 * Simple OAuth knows the clients a person made by hand. For a client ID
 * that is an https address on a host the site named, this makes the client
 * record from the document at that address, and keeps it in step with the
 * document. Off unless the site turns it on, names hosts and names the
 * scopes such clients may ask for.
 */
class CimdClients {

  /**
   * The key-value collection of what was made from a document.
   *
   * By key(): a client ID can be longer than a key may be.
   */
  public const COLLECTION = 'mcp_tools_oauth.cimd';

  /**
   * After a fetch that failed for now, the next try is this much later.
   */
  private const RETRY = 60;

  /**
   * At most this many first fetches a minute go to one host.
   */
  private const FETCHES_A_MINUTE = 30;

  /**
   * Of those, at most this many a minute for one requester.
   */
  private const FETCHES_A_MINUTE_FOR_ONE = 5;

  /**
   * What was good is kept over fetches that fail for now this long at most.
   */
  private const KEPT_AT_MOST = 86400;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected KeyValueFactoryInterface $keyValue,
    protected DocumentFetcher $fetcher,
    protected FloodInterface $flood,
    protected TimeInterface $time,
    protected Oauth2ScopeProviderInterface $scopeProvider,
    protected LoggerInterface $logger,
    protected LockBackendInterface $lock,
    protected RequestStack $requestStack,
  ) {}

  /**
   * The key a client ID is kept under.
   */
  public static function key(string $clientId): string {
    return hash('sha256', $clientId);
  }

  /**
   * The setting, with what is missing read as off.
   *
   * @return array{enabled: bool, hosts: string[], scopes: string[]}
   *   The setting.
   */
  public function settings(): array {
    $cimd = (array) ($this->configFactory->get('mcp_tools_oauth.settings')->get('cimd') ?? []);
    $list = static fn(mixed $value): array => array_values(array_filter(array_map('strval', (array) $value), static fn(string $item): bool => $item !== ''));
    return [
      'enabled' => !empty($cimd['enabled']),
      'hosts' => array_map('strtolower', $list($cimd['hosts'] ?? [])),
      'scopes' => $list($cimd['scopes'] ?? []),
    ];
  }

  /**
   * Whether clients are taken by their document at all.
   *
   * On, with a host and a scope named: turning it on alone opens nothing.
   */
  public function enabled(): bool {
    $settings = $this->settings();
    return $settings['enabled'] && $settings['hosts'] !== [] && $settings['scopes'] !== [];
  }

  /**
   * Whether a client ID is an address this site takes a document from.
   */
  public function accepts(string $clientId): bool {
    return $this->enabled()
      && ClientDocument::urlProblem($clientId) === NULL
      && in_array((string) parse_url($clientId, PHP_URL_HOST), $this->settings()['hosts'], TRUE);
  }

  /**
   * Whether a client was made here from its document, and is still taken.
   */
  public function isManaged(string $clientId): bool {
    return $this->accepts($clientId) && is_array($this->keyValue->get(self::COLLECTION)->get(self::key($clientId)));
  }

  /**
   * Whether a client was made here from its document, taken or not.
   */
  public function hasRecord(string $clientId): bool {
    return is_array($this->keyValue->get(self::COLLECTION)->get(self::key($clientId)));
  }

  /**
   * Whether the rules for such clients hold for a client ID.
   *
   * They do for an address the site takes documents from, unless a person
   * registered that address by hand: that client is Simple OAuth's alone.
   */
  public function governs(string $clientId): bool {
    return $this->accepts($clientId)
      && (is_array($this->keyValue->get(self::COLLECTION)->get(self::key($clientId))) || $this->consumer($clientId) === NULL);
  }

  /**
   * The names of the scopes such a client may ask for.
   *
   * @return string[]
   *   Scope names.
   */
  public function scopes(): array {
    return $this->settings()['scopes'];
  }

  /**
   * Makes or refreshes the client record of a client ID, where it is ours.
   *
   * @return bool
   *   FALSE when the client is one made here that may no longer log in
   *   (the site turned this off or took its host away, or its document is
   *   gone or wrong). TRUE otherwise: Simple OAuth then looks the client
   *   up as always, and finds it or not.
   */
  public function prepare(string $clientId): bool {
    if (!str_starts_with($clientId, 'https://')) {
      return TRUE;
    }
    $store = $this->keyValue->get(self::COLLECTION);
    $key = self::key($clientId);
    $record = $store->get($key);
    $known = is_array($record);
    if (!$this->accepts($clientId)) {
      // A client made here stops with the setting; one made by hand is not
      // ours to stop.
      return !$known;
    }
    $now = $this->time->getCurrentTime();
    if ($known && $now < (int) ($record['expires'] ?? 0)) {
      return TRUE;
    }
    if (!$known && $this->consumer($clientId) !== NULL) {
      // A person registered this address by hand: that record stands.
      return TRUE;
    }
    // A client made here is fetched again when its record is old, and that
    // record says when: once a minute at most. A first fetch anybody can
    // ask for, with any address on a named host: so many a minute for one
    // requester, so many for a host, and no more (not logged: that line
    // would be theirs to repeat). Clients the site knows are not held up
    // by someone who uses those up.
    $host = (string) parse_url($clientId, PHP_URL_HOST);
    $requester = "$host " . $this->requester();
    if (!$known && (!$this->flood->isAllowed('mcp_tools_oauth.cimd_first', self::FETCHES_A_MINUTE_FOR_ONE, 60, $requester)
      || !$this->flood->isAllowed('mcp_tools_oauth.cimd_fetch', self::FETCHES_A_MINUTE, 60, $host))) {
      return TRUE;
    }
    // One at a time for a client, or two first logins at once make two
    // records.
    $name = "mcp_tools_oauth.cimd:$key";
    if (!$this->lock->acquire($name, 15.0)) {
      // Another request fetches this client right now: what it makes is
      // what this one gets.
      $this->lock->wait($name, 8);
      return $known || is_array($store->get($key));
    }
    try {
      $record = $store->get($key);
      if (is_array($record) && $now < (int) ($record['expires'] ?? 0)) {
        return TRUE;
      }
      if (!is_array($record)) {
        $this->flood->register('mcp_tools_oauth.cimd_first', 60, $requester);
        $this->flood->register('mcp_tools_oauth.cimd_fetch', 60, $host);
      }
      return $this->refresh($clientId, is_array($record) ? $record : NULL, $now);
    }
    finally {
      $this->lock->release($name);
    }
  }

  /**
   * Who asks: the address, and for IPv6 its /64, which one holder has.
   */
  private function requester(): string {
    $ip = (string) $this->requestStack->getCurrentRequest()?->getClientIp();
    $packed = @inet_pton($ip);
    if ($packed !== FALSE && strlen($packed) === 16) {
      return (string) inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return $ip;
  }

  /**
   * Fetches the document and makes, updates or ends the client record.
   *
   * @param string $clientId
   *   The client ID.
   * @param array|null $record
   *   What is kept of an earlier fetch, if any.
   * @param int $now
   *   The time.
   *
   * @return bool
   *   As prepare().
   */
  private function refresh(string $clientId, ?array $record, int $now): bool {
    $store = $this->keyValue->get(self::COLLECTION);
    $key = self::key($clientId);
    $known = $record !== NULL;
    $fetched = $this->fetcher->fetch($clientId);
    $problem = $fetched['error'] ?? ClientDocument::problem($fetched['document'], $clientId, $this->own());
    if ($problem === NULL) {
      $scopeIds = $this->scopeIds();
      if ($scopeIds === []) {
        $problem = 'none of the scopes named for such clients exists on this site';
        $fetched['transient'] = TRUE;
      }
    }
    if ($problem !== NULL) {
      $this->logger->warning('Client ID document @url not taken: @why.', ['@url' => $clientId, '@why' => $problem]);
      if (!$known) {
        return TRUE;
      }
      if (!empty($fetched['transient']) && $now - (int) ($record['fetched'] ?? 0) < self::KEPT_AT_MOST) {
        // What was good is kept over a fetch that failed for now; the next
        // call tries again a little later.
        $store->set($key, ['expires' => $now + self::RETRY] + $record);
        return TRUE;
      }
      $consumer = $this->consumer($clientId);
      if ($consumer !== NULL && !$consumer->get('status')->value) {
        // An administrator unpublished it. Removed, it would be made anew,
        // and published, as soon as its document is back.
        $store->set($key, ['expires' => $now + self::RETRY] + $record);
        return FALSE;
      }
      // The document is gone or wrong, or no fetch worked for a day: the
      // client is no more, and Simple OAuth takes its tokens with it.
      $consumer?->delete();
      $store->delete($key);
      return FALSE;
    }

    $values = $this->values($fetched['document'], $clientId, $scopeIds);
    // Simple OAuth ends a client's access tokens when its record is saved,
    // for every user of that app. So it is saved when where a login may go
    // changes: its redirect addresses or its grants. A new name waits for
    // such a change; the scopes follow the setting (applyScopes()).
    $hash = hash('sha256', (string) json_encode([$values['redirect'], $values['grant_types']]));
    $consumer = $this->consumer($clientId);
    if ($consumer === NULL) {
      $consumer = $this->entityTypeManager->getStorage('consumer')->create(['client_id' => $clientId] + $values);
      $consumer->save();
      $this->logger->notice('Client @name made from its client ID document @url.', [
        '@name' => $values['label'],
        '@url' => $clientId,
      ]);
    }
    elseif (($record['hash'] ?? '') !== $hash) {
      // Published or not is the administrator's word, not the document's.
      unset($values['status']);
      foreach ($values as $field => $value) {
        $consumer->set($field, $value);
      }
      $consumer->save();
      $this->logger->notice('Client @name updated from its client ID document @url.', [
        '@name' => $values['label'],
        '@url' => $clientId,
      ]);
    }
    $store->set($key, [
      'client_id' => $clientId,
      'expires' => $now + (int) $fetched['ttl'],
      'fetched' => $now,
      'hash' => $hash,
    ]);
    return TRUE;
  }

  /**
   * Removes the clients made here that the setting no longer takes.
   *
   * Called when the setting is saved: a client of a host the site took
   * away, or every one when this was turned off, goes with its tokens.
   * Left alone, such a client and its tokens stayed in Simple OAuth,
   * refused by the lookup but there, and back the day the host was named
   * again.
   *
   * @return int
   *   How many were removed.
   */
  public function removeNotAccepted(): int {
    $store = $this->keyValue->get(self::COLLECTION);
    $removed = 0;
    foreach ($store->getAll() as $key => $record) {
      $clientId = (string) ($record['client_id'] ?? '');
      if ($clientId !== '' && $this->accepts($clientId)) {
        continue;
      }
      if ($clientId !== '' && ($consumer = $this->consumer($clientId)) !== NULL) {
        $consumer->delete();
        $removed++;
      }
      $store->delete((string) $key);
    }
    return $removed;
  }

  /**
   * Gives every client made here the scopes the setting names now.
   *
   * Called when that list changes. A client gets its record's scopes when
   * it asks for none, so a scope taken away was given on until the record
   * was next saved. Saving it ends the client's access tokens (Simple
   * OAuth); with a scope taken away its refresh tokens go too, or they
   * would get new tokens with that scope.
   *
   * @return int
   *   How many client records changed.
   */
  public function applyScopes(): int {
    $scopeIds = $this->scopeIds();
    sort($scopeIds);
    $changed = 0;
    foreach ($this->keyValue->get(self::COLLECTION)->getAll() as $record) {
      $consumer = $this->consumer((string) ($record['client_id'] ?? ''));
      if ($consumer === NULL) {
        continue;
      }
      $had = array_column($consumer->get('authorization_code_scopes')->getValue(), 'scope_id');
      sort($had);
      if ($had === $scopeIds) {
        continue;
      }
      $consumer->set('authorization_code_scopes', $scopeIds);
      $consumer->save();
      $changed++;
      if (array_diff($had, $scopeIds) !== []) {
        $tokens = $this->entityTypeManager->getStorage('oauth2_token');
        $tokens->delete($tokens->loadMultiple($tokens->getQuery()->accessCheck(FALSE)->condition('client', $consumer->id())->execute()));
      }
    }
    return $changed;
  }

  /**
   * Removes every client made here, with its tokens.
   *
   * @return int
   *   How many were removed.
   */
  public function removeAll(): int {
    $store = $this->keyValue->get(self::COLLECTION);
    $removed = 0;
    foreach ($store->getAll() as $record) {
      $consumer = $this->consumer((string) ($record['client_id'] ?? ''));
      if ($consumer !== NULL) {
        $consumer->delete();
        $removed++;
      }
    }
    $store->deleteAll();
    return $removed;
  }

  /**
   * The client record with this client ID, published or not.
   */
  private function consumer(string $clientId): ?ConsumerInterface {
    $found = $this->entityTypeManager->getStorage('consumer')->loadByProperties(['client_id' => $clientId]);
    $consumer = reset($found);
    return $consumer instanceof ConsumerInterface ? $consumer : NULL;
  }

  /**
   * The IDs of the scopes named for such clients that the site has.
   *
   * @return string[]
   *   Scope IDs.
   */
  private function scopeIds(): array {
    $ids = [];
    foreach ($this->scopes() as $name) {
      $scope = $this->scopeProvider->loadByName($name);
      if ($scope !== NULL && $scope->isGrantTypeEnabled('authorization_code')) {
        $ids[] = (string) $scope->id();
      }
    }
    return $ids;
  }

  /**
   * Addresses of this site that are not a client.
   *
   * @return string[]
   *   The issuer and the endpoint.
   */
  private function own(): array {
    $front = Url::fromRoute('<front>', [], ['absolute' => TRUE])->toString();
    return [rtrim($front, '/'), $front, Url::fromRoute('mcp_tools_remote.handle', [], ['absolute' => TRUE])->toString()];
  }

  /**
   * The client record's values for a document.
   *
   * @return array<string, mixed>
   *   Field values. A public client with PKCE that shows the consent page
   *   every time: a client that redirects to localhost can be played by
   *   any program on that computer, so an earlier yes is not kept.
   */
  private function values(array $document, string $clientId, array $scopeIds): array {
    $host = (string) parse_url($clientId, PHP_URL_HOST);
    $name = trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', strip_tags((string) $document['client_name'])));
    return [
      // The host is part of the name: it is the one thing about the client
      // that the client did not choose.
      'label' => mb_substr($name, 0, 200) . " ($host)",
      'description' => "Made from its client ID document at $clientId by MCP Tools OAuth. Kept in step with that document; changes made here are overwritten.",
      'third_party' => TRUE,
      'is_default' => FALSE,
      'status' => TRUE,
      'confidential' => FALSE,
      'pkce' => TRUE,
      'grant_types' => ClientDocument::grants($document),
      'redirect' => array_values(array_unique($document['redirect_uris'])),
      'authorization_code_scopes' => $scopeIds,
      'automatic_authorization' => FALSE,
      'remember_approval' => FALSE,
    ];
  }

}
