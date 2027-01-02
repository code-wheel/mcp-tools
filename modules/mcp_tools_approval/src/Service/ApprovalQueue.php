<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_approval\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\PrivateKey;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Approval\ApprovalGate;
use Drupal\mcp_tools\Approval\ApprovalGateInterface;
use Drupal\mcp_tools\Approval\ApprovalOutcome;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\ControlledAccounts;
use Drupal\mcp_tools\Service\WhereUsed;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Strong calls that wait for a person's approval in Drupal.
 *
 * Where a strong call is refused because nobody could be asked, the first
 * call becomes a request here. A person with "approve mcp tool calls"
 * approves or denies it on the admin page (never through a tool). The same
 * call made again, by the same user, from the same client, with the same
 * arguments, takes the approval as its yes, once, and runs with every
 * other check as usual: scopes, Drupal's access, limits.
 *
 * The call is matched by a keyed hash of the tool and its arguments. The
 * person reads a copy of the arguments in full, but for the values of
 * secrets (a password, a token), which are marked as hidden.
 */
class ApprovalQueue implements ApprovalGateInterface {

  /**
   * How long an approval waits to be taken, and a denial stands.
   */
  public const DECIDED_HOURS = 24;

  /**
   * How long a request waits for a decision.
   */
  public const PENDING_DAYS = 7;

  /**
   * How long a taken or ended request stays in the list of decisions.
   */
  public const KEEP_DAYS = 30;

  /**
   * How many requests of one user may wait at once.
   */
  public const PENDING_PER_USER = 20;

  /**
   * The longest copy of the arguments a person is asked to read, in bytes.
   */
  public const SHOWN_BYTES = 262144;

  /**
   * How much of a call may be hidden as secrets, in bytes.
   *
   * A password or a key is short: more than this hidden is a call a person
   * would approve unseen, so it does not wait.
   */
  public const HIDDEN_BYTES = 4096;

  /**
   * How deep the arguments may go and still be shown.
   */
  private const SHOWN_DEPTH = 64;

  /**
   * Keys whose values are secrets: the person sees that one is there.
   *
   * A key matches as a whole, or by its last words after "_" (camelCase
   * and "-" read as "_"), or "password_..." and "passwd_...". The copy a
   * person approves hides nothing else, so a value under a key the caller
   * chose ("pass_through", "pass_x", "key", "private_note") is shown.
   */
  private const SECRET_KEYS = [
    'password', 'passwd', 'pass', 'pwd', 'passphrase', 'secret',
    'client_secret', 'secret_key', 'access_key', 'token', 'access_token',
    'refresh_token', 'api_key', 'apikey', 'authorization', 'bearer',
    'credential', 'credentials', 'private_key', 'salt', 'dsn',
  ];

  /**
   * Characters that reorder, hide or fake text: shown by their code.
   *
   * Format and control characters (bidi marks, tags, soft hyphens, C1
   * controls), and the fillers and selectors that show as nothing.
   */
  private const INVISIBLE = '/(?!\n)[\p{Cf}\p{Cc}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{3164}\x{FFA0}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u';

  /**
   * How much of a reason is kept: a text column of MySQL holds 64 kB.
   */
  private const REASON_LENGTH = 12000;

  public function __construct(
    protected Connection $database,
    protected AccountInterface $currentUser,
    protected RequestStack $requestStack,
    protected TimeInterface $time,
    protected PrivateKey $privateKey,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AuditLogger $auditLogger,
    protected LockBackendInterface $lock,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function admit(string $pluginId, array $arguments, string $why): ApprovalOutcome {
    $this->prune();
    try {
      $hash = $this->hash($pluginId, $arguments);
    }
    catch (\InvalidArgumentException $e) {
      return new ApprovalOutcome(FALSE, $why . ' This call cannot wait for a person: ' . $e->getMessage() . ' Nothing was run.');
    }
    // What the call would do was not looked up, for want of a minute. That
    // is no news: an approval on what a person read was given up for it, and
    // the next try gave up the new request (review before 1.0.0-beta55).
    if (str_ends_with($why, WhereUsed::NOT_NOW)) {
      return new ApprovalOutcome(FALSE, $why . ' Nothing was run. An approval of this call stands. Make the call again in a minute.');
    }
    $uid = (int) $this->currentUser->id();
    $client = $this->client($uid);
    // One request per call: two calls at the same moment do not make two,
    // nor take one approval twice.
    $lock = 'mcp_tools_approval:' . substr($hash, 0, 32);
    if (!$this->lock->acquire($lock, 10) && ($this->lock->wait($lock, 10) || !$this->lock->acquire($lock, 10))) {
      return new ApprovalOutcome(FALSE, $why . ' The approvals are busy with the same call. Nothing was run. Make the call again in a moment.');
    }
    try {
      return $this->admitLocked($pluginId, $arguments, $why, $hash, $uid, $client);
    }
    finally {
      $this->lock->release($lock);
    }
  }

  /**
   * The same, under the call's lock.
   */
  protected function admitLocked(string $pluginId, array $arguments, string $why, string $hash, int $uid, string $client): ApprovalOutcome {
    $now = $this->time->getCurrentTime();
    $live = $this->database->select('mcp_tools_approval', 'a')
      ->fields('a')
      ->condition('call_hash', $hash)
      ->condition('requester_uid', $uid)
      ->condition('client', $client)
      ->condition('status', ['pending', 'approved', 'denied'], 'IN')
      ->condition('expires', $now, '>=')
      ->orderBy('id')
      ->execute();
    $by = [];
    $reason = self::readable($why);
    foreach (self::rows($live) as $row) {
      // A person decides on what they read. When the reason says something
      // else by now (an export that was "1 changed" and is 500), the call
      // waits again, with what is true now. A denial stands.
      if ($row['status'] !== 'denied' && (string) $row['reason'] !== $reason) {
        $this->database->update('mcp_tools_approval')->fields(['status' => 'expired'])->condition('id', $row['id'])->condition('status', $row['status'])->execute();
        continue;
      }
      $by[$row['status']] ??= $row;
    }

    // A denial stands over anything else of the same call.
    if (isset($by['denied'])) {
      return new ApprovalOutcome(FALSE, sprintf('%s A person denied this call (approval request #%d). Nothing was run. Do not call it again.', $why, $by['denied']['id']), (int) $by['denied']['id']);
    }
    if (isset($by['approved'])) {
      $row = $by['approved'];
      $taken = $this->database->update('mcp_tools_approval')
        ->fields(['status' => 'used', 'used' => $now])
        ->condition('id', $row['id'])
        ->condition('status', 'approved')
        ->execute();
      if ($taken === 1) {
        $this->auditLogger->logSuccess('take_approval', 'mcp_tool_approval', (string) $row['id'], [
          'tool' => $pluginId,
          'approved_by' => $this->name((int) $row['decided_by']),
        ]);
        return new ApprovalOutcome(TRUE, '', (int) $row['id']);
      }
    }
    if (isset($by['pending'])) {
      return new ApprovalOutcome(FALSE, $why . ' ' . $this->waits((int) $by['pending']['id'], TRUE), (int) $by['pending']['id']);
    }

    $count = $this->database->select('mcp_tools_approval', 'a')
      ->condition('requester_uid', $uid)
      ->condition('status', 'pending')
      ->condition('expires', $now, '>=');
    // Anonymous callers are many: each address has its own. So does each of
    // our server's keys, as they all run as one user: one key filled the
    // list for the others (audit before 1.0.0). Not a login's client: a
    // user can bring as many of those as they like.
    if ($uid === 0 || str_starts_with($client, 'remote_key:')) {
      $count->condition('client', $client);
    }
    $waiting = (int) $count->countQuery()->execute()->fetchField();
    if ($waiting >= self::PENDING_PER_USER) {
      return new ApprovalOutcome(FALSE, sprintf('%s %d calls of this user wait for a person already, the most there may be. Nothing was run, and this call does not wait. Tell the user to have the waiting ones decided first.', $why, $waiting));
    }
    $shown = $this->shown($arguments);
    if ($shown === NULL) {
      return new ApprovalOutcome(FALSE, $why . ' This call is too large or too deep for a person to read and approve, or hides too much as secrets, so it cannot wait for one. Nothing was run.');
    }
    $id = (int) $this->database->insert('mcp_tools_approval')
      ->fields([
        'plugin_id' => $pluginId,
        'call_hash' => $hash,
        'requester_uid' => $uid,
        'client' => $client,
        'arguments' => $shown,
        'reason' => $reason,
        'status' => 'pending',
        'created' => $now,
        'expires' => $now + self::PENDING_DAYS * 86400,
      ])
      ->execute();
    return new ApprovalOutcome(FALSE, $why . ' ' . $this->waits($id, FALSE), $id);
  }

  /**
   * {@inheritdoc}
   */
  public function giveBack(int $requestId): void {
    $given = $this->database->update('mcp_tools_approval')
      ->fields(['status' => 'approved', 'used' => 0])
      ->condition('id', $requestId)
      ->condition('status', 'used')
      ->execute();
    if ($given !== 1) {
      return;
    }
    $row = $this->load($requestId);
    // A request the same call made while this one was taken (another call
    // of the same POST) is not needed: the approval stands again.
    $this->database->update('mcp_tools_approval')
      ->fields(['status' => 'expired'])
      ->condition('call_hash', $row['call_hash'])
      ->condition('requester_uid', $row['requester_uid'])
      ->condition('client', $row['client'])
      ->condition('status', 'pending')
      ->execute();
    $this->auditLogger->logSuccess('give_back_approval', 'mcp_tool_approval', (string) $requestId, [
      'tool' => $row['plugin_id'] ?? '',
      'why' => 'the call did not run',
    ]);
  }

  /**
   * Approves or denies a request that waits.
   *
   * @return string|null
   *   NULL when it was decided, or why not.
   */
  public function decide(int $id, bool $approve, AccountInterface $by): ?string {
    // An account a connection made, or whose address it set, is one the
    // agent can log in as: its decision would be the agent's own.
    if (ControlledAccounts::has((int) $by->id())) {
      return 'This account was made or changed through MCP Tools, so a connection can log in as it: it cannot decide approvals. A person decides with an account of their own.';
    }
    $now = $this->time->getCurrentTime();
    $row = $this->load($id);
    if ($row === NULL) {
      return "There is no approval request #$id.";
    }
    if ($row['status'] !== 'pending' || (int) $row['expires'] < $now) {
      return "Approval request #$id does not wait any more (it is {$row['status']}).";
    }
    $done = $this->database->update('mcp_tools_approval')
      ->fields([
        'status' => $approve ? 'approved' : 'denied',
        'decided' => $now,
        'decided_by' => (int) $by->id(),
        'expires' => $now + self::DECIDED_HOURS * 3600,
      ])
      ->condition('id', $id)
      ->condition('status', 'pending')
      ->execute();
    if ($done !== 1) {
      return "Approval request #$id was decided by someone else just now.";
    }
    $this->auditLogger->logSuccess($approve ? 'approve_tool_call' : 'deny_tool_call', 'mcp_tool_approval', (string) $id, [
      'tool' => $row['plugin_id'],
      'requester' => $this->name((int) $row['requester_uid']),
      'client' => $row['client'],
    ]);
    return NULL;
  }

  /**
   * One request, or NULL.
   *
   * @return array<string, mixed>|null
   *   Its row.
   */
  public function load(int $id): ?array {
    $row = $this->database->select('mcp_tools_approval', 'a')->fields('a')->condition('id', $id)->execute()->fetchAssoc();
    return $row ?: NULL;
  }

  /**
   * The requests that wait, oldest first.
   *
   * @return array<int, array<string, mixed>>
   *   Their rows.
   */
  public function pending(): array {
    return self::rows($this->database->select('mcp_tools_approval', 'a')->fields('a')
      ->condition('status', 'pending')
      ->condition('expires', $this->time->getCurrentTime(), '>=')
      ->orderBy('id')
      ->execute());
  }

  /**
   * The newest decisions.
   *
   * @return array<int, array<string, mixed>>
   *   Their rows.
   */
  public function decided(int $limit = 25): array {
    return self::rows($this->database->select('mcp_tools_approval', 'a')->fields('a')
      ->condition('status', ['approved', 'denied', 'used'], 'IN')
      ->orderBy('decided', 'DESC')
      ->range(0, $limit)
      ->execute());
  }

  /**
   * The rows of a result as arrays, by ID.
   *
   * Read one by one: a fetch mode passed as an integer is deprecated from
   * Drupal 11.2, and its enum does not exist before.
   *
   * @return array<int, array<string, mixed>>
   *   The rows.
   */
  protected static function rows(iterable $result): array {
    $rows = [];
    foreach ($result as $row) {
      $row = (array) $row;
      $rows[(int) $row['id']] = $row;
    }
    return $rows;
  }

  /**
   * The name of an account, or its number when it is gone.
   */
  public function name(int $uid): string {
    $account = $uid > 0 ? $this->entityTypeManager->getStorage('user')->load($uid) : NULL;
    return $account ? (string) $account->getAccountName() : ($uid > 0 ? "uid $uid" : 'anonymous');
  }

  /**
   * Requests that ended: taken, ran out, or kept long enough.
   *
   * On each call that may wait, and from cron, so that copies of
   * arguments do not stay longer than KEEP_DAYS when no call comes.
   */
  public function prune(): void {
    $now = $this->time->getCurrentTime();
    $this->database->update('mcp_tools_approval')
      ->fields(['status' => 'expired'])
      ->condition('status', ['pending', 'approved', 'denied'], 'IN')
      ->condition('expires', $now, '<')
      ->execute();
    $this->database->delete('mcp_tools_approval')
      ->condition('status', ['used', 'expired'], 'IN')
      ->condition('created', $now - self::KEEP_DAYS * 86400, '<')
      ->execute();
  }

  /**
   * The copy of the arguments a person reads, or NULL when it cannot be.
   *
   * In full, but the values of secrets, which say they are hidden and how
   * long they are. Characters that reorder or hide text are shown by their
   * code, so the text reads as the tool gets it.
   */
  protected function shown(array $arguments): ?string {
    $tooDeep = FALSE;
    $hidden = 0;
    $copy = static function (mixed $value, int $depth) use (&$copy, &$tooDeep, &$hidden): mixed {
      if ($depth > self::SHOWN_DEPTH) {
        $tooDeep = TRUE;
        return NULL;
      }
      if (!is_array($value)) {
        return $value;
      }
      foreach ($value as $key => $item) {
        // Under a secret's key the whole value is hidden, a list or a map
        // too; TRUE, FALSE and NULL hide nothing and are shown.
        if (is_string($key) && self::isSecretKey($key) && (is_string($item) || is_int($item) || is_float($item) || is_array($item))) {
          $bytes = is_array($item) ? strlen((string) json_encode($item, JSON_PARTIAL_OUTPUT_ON_ERROR)) : strlen((string) $item);
          $hidden += $bytes;
          $value[$key] = sprintf('[hidden secret: %d bytes]', $bytes);
          continue;
        }
        $value[$key] = $copy($item, $depth + 1);
      }
      return $value;
    };
    $copied = $copy($arguments, 0);
    if ($tooDeep || $hidden > self::HIDDEN_BYTES) {
      return NULL;
    }
    try {
      $json = json_encode($copied, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return NULL;
    }
    $json = self::visible($json);
    // What is hidden counts too: nothing large is approved unseen.
    return strlen($json) + $hidden <= self::SHOWN_BYTES ? $json : NULL;
  }

  /**
   * Text with the characters that reorder, hide or fake text by code.
   */
  protected static function visible(string $text): string {
    return (string) preg_replace_callback(self::INVISIBLE, static fn(array $m): string => sprintf('\u{%04X}', mb_ord($m[0])), $text);
  }

  /**
   * The reason as a person reads it, and what an approval is held to.
   *
   * One that is too long is cut, and says so: it was cut without a word, and
   * a recipe that changes much could have its worst change after the cut.
   * The mark of the whole text makes a change after the cut a new reason.
   */
  protected static function readable(string $why): string {
    $why = self::visible($why);
    $more = mb_strlen($why) - self::REASON_LENGTH;
    return $more <= 0 ? $why : mb_substr($why, 0, self::REASON_LENGTH)
      . sprintf("\n\n[This is not all: %d more characters do not fit here (%s). Look at what the call does before you approve it.]", $more, hash('sha256', $why));
  }

  /**
   * Whether a key's value is a secret.
   */
  protected static function isSecretKey(string $key): bool {
    // accessToken, X-Api-Key and client-secret read as access_token,
    // x_api_key and client_secret.
    $key = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key)), '_'));
    if (str_starts_with($key, 'password_') || str_starts_with($key, 'passwd_')) {
      return TRUE;
    }
    foreach (self::SECRET_KEYS as $secret) {
      if ($key === $secret || str_ends_with($key, '_' . $secret)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The answer for a call that waits.
   */
  protected function waits(int $id, bool $already): string {
    return sprintf(
      '%s as approval request #%d. On this site a person can approve such a call: someone with the permission "Approve MCP tool calls" decides it under Reports, "MCP tool call approvals" (/admin/reports/mcp-tools/approvals). Tell the user. Once it is approved, make the same call again with the same arguments: it then runs, once. Nothing was run now.',
      $already ? 'This call still waits' : 'This call now waits',
      $id,
    );
  }

  /**
   * The client the call came from, as the audit line names it.
   *
   * Our server's key or token over HTTP; where the site cannot tell
   * clients apart (MCP Server, Drupal AI, a page of the site), "site", and
   * on the command line "cli": there the user alone binds the approval.
   * For an anonymous caller, also the address it calls from: anonymous
   * callers are many people.
   */
  protected function client(int $uid): string {
    $request = $this->requestStack->getCurrentRequest();
    $client = $request ? (string) $request->attributes->get('mcp_tools.client_id', '') : '';
    if ($client === '') {
      $client = PHP_SAPI === 'cli' ? 'cli' : 'site';
    }
    if ($uid === 0 && $request !== NULL) {
      $client .= '@' . ($request->getClientIp() ?? '');
    }
    return strlen($client) <= 64 ? $client : 'sha256:' . hash('sha256', $client);
  }

  /**
   * A keyed hash of the tool and its arguments, in their canonical form.
   *
   * @throws \InvalidArgumentException
   *   Arguments that cannot be told apart safely (ApprovalGate::key()).
   */
  protected function hash(string $pluginId, array $arguments): string {
    return hash_hmac('sha256', ApprovalGate::key($pluginId, $arguments), 'mcp_tools_approval:' . $this->privateKey->get());
  }

}
