<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_webform\Service;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\mcp_tools\Service\ConfigDependents;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ContentAtStake;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AuditLogger;

/**
 * Service for webform operations.
 */
class WebformService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected ?object $elementsValidator = NULL,
    protected ?RendererInterface $renderer = NULL,
  ) {}

  /**
   * Why Webform's own validator refuses these elements, or NULL.
   *
   * Its source editor uses it: names, nesting, properties, and no element
   * removed from a webform that has results (their data would no longer
   * show). Its message names the ways on.
   */
  protected function elementsRefused(object $webform): ?string {
    if ($this->elementsValidator === NULL || !method_exists($this->elementsValidator, 'validate')) {
      return NULL;
    }
    // Rendering the whole form is the slow part, and the tool's own check
    // and Drupal's save cover what it would find.
    $messages = $this->elementsValidator->validate($webform, ['rendering' => FALSE]);
    if (empty($messages)) {
      return NULL;
    }
    $text = [];
    foreach ((array) $messages as $message) {
      $markup = is_array($message) ? (string) $this->renderer?->renderInIsolation($message) : (string) $message;
      // Its list items become sentences, not one run of words.
      $text[] = trim(preg_replace(['/\s+/', '/ ([.,])/'], [' ', '$1'], html_entity_decode(preg_replace('/<[^>]+>/', ' ', $markup))));
    }
    return 'Webform refuses these elements: ' . implode(' ', $text) . ' Nothing was saved.';
  }

  /**
   * List the webforms with submission counts, all or some.
   *
   * @param string|null $search
   *   Only webforms with this in their id or title (any case).
   * @param int|null $limit
   *   At most this many.
   *
   * @return array
   *   Webforms data.
   */
  public function listWebforms(?string $search = NULL, ?int $limit = NULL): array {
    if ($limit !== NULL && $limit < 1) {
      return ['success' => FALSE, 'error' => "limit is at least 1, not $limit. Leave it out for every webform."];
    }
    $webformStorage = $this->entityTypeManager->getStorage('webform');
    $submissionStorage = $this->entityTypeManager->getStorage('webform_submission');

    // The webforms the user may see, as Drupal's own access to each: a
    // closed or private form was listed with its elements' count to anyone
    // (audit of 1.0.0-beta43).
    $webforms = $webformStorage->loadMultiple();
    $loaded = count($webforms);
    $webforms = array_filter($webforms, fn($webform): bool => $this->formDenied($webform) === NULL);
    $notShown = $loaded - count($webforms);
    $all = count($webforms);
    $search = $search === NULL || trim($search) === '' ? NULL : mb_strtolower(trim($search));
    if ($search !== NULL) {
      $webforms = array_filter($webforms, static fn($webform): bool => str_contains(mb_strtolower($webform->id() . ' ' . $webform->label()), $search));
    }
    $matching = count($webforms);
    if ($limit !== NULL) {
      $webforms = array_slice($webforms, 0, $limit, TRUE);
    }

    $result = [];
    foreach ($webforms as $webform) {
      // Count submissions for this webform.
      $submissionCount = $submissionStorage->getQuery()
        ->accessCheck(TRUE)
        ->condition('webform_id', $webform->id())
        ->count()
        ->execute();

      $result[] = [
        'id' => $webform->id(),
        'title' => $webform->label(),
        'description' => $webform->getDescription(),
        'status' => $webform->isOpen() ? 'open' : 'closed',
        'submission_count' => (int) $submissionCount,
        'created' => $webform->get('created') ? date('Y-m-d H:i:s', (int) $webform->get('created')) : NULL,
        'updated' => $webform->get('updated') ? date('Y-m-d H:i:s', (int) $webform->get('updated')) : NULL,
      ];
    }

    $data = ['total' => $all, 'not_shown' => $notShown, 'webforms' => $result];
    if ($search !== NULL) {
      $data['matching'] = $matching;
    }
    return ['success' => TRUE, 'data' => $data];
  }

  /**
   * The refusal when the user may not see this form, or NULL.
   *
   * Webform's "view" of a form is the right to submit it: one who builds
   * forms and is not among those who may submit a staff-only one lost it
   * (review of the audit fixes). As Webform's overview: submit, edit, or
   * see every submission.
   *
   * @param object $webform
   *   The webform.
   */
  protected function formDenied(object $webform): ?array {
    $denied = EntityAccess::denied($webform, 'view');
    if ($denied === NULL || EntityAccess::denied($webform, 'update') === NULL || EntityAccess::denied($webform, 'submission_view_any') === NULL) {
      return NULL;
    }
    return $denied;
  }

  /**
   * Get webform details including elements.
   *
   * @param string $id
   *   The webform ID.
   *
   * @return array
   *   Webform details.
   */
  public function getWebform(string $id): array {
    $webform = $this->entityTypeManager->getStorage('webform')->load($id);

    if (!$webform) {
      return ['success' => FALSE, 'error' => "Webform '$id' not found."];
    }
    // Drupal's access to the form, as on the site (audit of 1.0.0-beta43).
    if (($denied = $this->formDenied($webform)) !== NULL) {
      return $denied;
    }

    $submissionStorage = $this->entityTypeManager->getStorage('webform_submission');
    $submissionCount = $submissionStorage->getQuery()
      ->accessCheck(TRUE)
      ->condition('webform_id', $id)
      ->count()
      ->execute();

    $elements = $webform->getElementsDecoded();
    // Who may not edit the form gets the elements it would show them, not
    // the private ones or those kept for some roles.
    $shown = EntityAccess::denied($webform, 'update') === NULL ? NULL : array_map('strval', array_keys($webform->getElementsInitializedAndFlattened('create')));
    $processedElements = $this->processElements($elements, $shown);

    return [
      'success' => TRUE,
      'data' => [
        'id' => $webform->id(),
        'title' => $webform->label(),
        'description' => $webform->getDescription(),
        'status' => $webform->isOpen() ? 'open' : 'closed',
        'submission_count' => (int) $submissionCount,
        'elements' => $processedElements,
        'settings' => [
          'confirmation_type' => $webform->getSetting('confirmation_type'),
          'confirmation_message' => $webform->getSetting('confirmation_message'),
          'submission_limit' => $webform->getSetting('limit_total'),
          'submission_limit_user' => $webform->getSetting('limit_user'),
        ],
      ],
    ];
  }

  /**
   * Get webform submissions.
   *
   * @param string $webformId
   *   The webform ID.
   * @param int $limit
   *   Maximum number of submissions to return.
   * @param int $offset
   *   Offset for pagination.
   *
   * @return array
   *   Submissions data.
   */
  public function getSubmissions(string $webformId, int $limit = 50, int $offset = 0): array {
    $webform = $this->entityTypeManager->getStorage('webform')->load($webformId);

    if (!$webform) {
      return ['success' => FALSE, 'error' => "Webform '$webformId' not found."];
    }

    $submissionStorage = $this->entityTypeManager->getStorage('webform_submission');

    // Get total count.
    $totalCount = $submissionStorage->getQuery()
      ->accessCheck(TRUE)
      ->condition('webform_id', $webformId)
      ->count()
      ->execute();

    // Get submissions.
    $sids = $submissionStorage->getQuery()
      ->accessCheck(TRUE)
      ->condition('webform_id', $webformId)
      ->sort('created', 'DESC')
      ->range($offset, $limit)
      ->execute();

    $submissions = $submissionStorage->loadMultiple($sids);

    // The elements this user may view, as Webform shows a submission: one
    // marked private needs "view any submission", and one can be for some
    // roles only. Every element went out before, so a user who may read
    // their own submissions read the private notes on them.
    $visible = array_flip(array_keys($webform->getElementsInitializedFlattenedAndHasValue('view')));
    $result = [];
    foreach ($submissions as $submission) {
      $data = array_intersect_key($submission->getData(), $visible);

      $result[] = [
        'sid' => $submission->id(),
        'uuid' => $submission->uuid(),
        'created' => date('Y-m-d H:i:s', (int) $submission->getCreatedTime()),
        'completed' => $submission->getCompletedTime() ? date('Y-m-d H:i:s', (int) $submission->getCompletedTime()) : NULL,
        'changed' => date('Y-m-d H:i:s', (int) $submission->getChangedTime()),
        'uid' => $submission->getOwnerId(),
        'remote_addr' => $submission->getRemoteAddr(),
        'data' => $data,
      ];
    }

    return [
      'success' => TRUE,
      'data' => [
        'webform_id' => $webformId,
        'webform_title' => $webform->label(),
        'total' => (int) $totalCount,
        'limit' => $limit,
        'offset' => $offset,
        'submissions' => $result,
      ],
    ];
  }

  /**
   * Create a new webform.
   *
   * @param string $id
   *   The webform machine name.
   * @param string $title
   *   The webform title.
   * @param array $elements
   *   The webform elements definition.
   *
   * @return array
   *   Result of the operation.
   */
  public function createWebform(string $id, string $title, array $elements = []): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    // Validate ID format.
    if (!preg_match('/^[a-z][a-z0-9_]*$/', $id)) {
      return [
        'success' => FALSE,
        'error' => "Invalid webform ID '$id'. Must start with a lowercase letter and contain only lowercase letters, numbers, and underscores.",
      ];
    }

    // Check if webform already exists.
    $existing = $this->entityTypeManager->getStorage('webform')->load($id);
    if ($existing) {
      return ['success' => FALSE, 'error' => "Webform with ID '$id' already exists."];
    }
    // What the user may do in Drupal: the webform tools asked only the
    // connection's scope (see EntityAccess).
    if (($denied = EntityAccess::createDenied('webform')) !== NULL) {
      return $denied;
    }
    if (($denied = $this->sourceDenied($elements)) !== NULL) {
      return $denied;
    }

    $encoded = $this->elementProperties($elements, '');
    if (is_string($encoded)) {
      return ['success' => FALSE, 'error' => $encoded];
    }

    try {
      $webformData = [
        'id' => $id,
        'title' => $title,
        'status' => 'open',
      ];

      if ($encoded !== []) {
        $webformData['elements'] = Yaml::encode($encoded);
      }

      $webform = $this->entityTypeManager->getStorage('webform')->create($webformData);
      if ($encoded !== [] && ($why = $this->elementsRefused($webform)) !== NULL) {
        return ['success' => FALSE, 'error' => $why];
      }
      $webform->save();

      $this->auditLogger->logSuccess('create_webform', 'webform', $id, [
        'title' => $title,
        'element_count' => count($elements),
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'id' => $webform->id(),
          'title' => $webform->label(),
          'status' => 'open',
          'message' => "Webform '$title' created successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_webform', 'webform', $id, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to create webform: ' . $e->getMessage()];
    }
  }

  /**
   * Update a webform.
   *
   * @param string $id
   *   The webform ID.
   * @param array $updates
   *   The updates to apply.
   *
   * @return array
   *   Result of the operation.
   */
  public function updateWebform(string $id, array $updates): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $webform = $this->entityTypeManager->getStorage('webform')->load($id);

    if (!$webform) {
      return ['success' => FALSE, 'error' => "Webform '$id' not found."];
    }
    if (($denied = EntityAccess::denied($webform, 'update')) !== NULL) {
      return $denied;
    }
    if (($denied = $this->sourceDenied(array_merge((array) ($updates['elements'] ?? []), (array) ($updates['set_elements'] ?? [])))) !== NULL) {
      return $denied;
    }

    // A purge setting has webform's cron delete submissions: not in
    // config-only mode while there are any. Asked before anything is set.
    $settings = (array) ($updates['settings'] ?? []);
    if (array_key_exists('purge', $settings) || array_key_exists('purge_days', $settings)) {
      $purge = $settings['purge'] ?? $webform->getSetting('purge');
      if (!in_array($purge, [NULL, '', 'none'], TRUE) && ($refusal = ContentAtStake::refusal($this->accessManager, ContentAtStake::count($this->entityTypeManager, $webform), 'submissions that the purge setting deletes')) !== NULL) {
        return $refusal;
      }
    }

    try {
      if (isset($updates['title'])) {
        $webform->set('title', $updates['title']);
      }

      if (isset($updates['description'])) {
        $webform->set('description', $updates['description']);
      }

      // Webform's own statuses. Any value but exactly "open" closed the form,
      // "Open" and "true" too.
      if (isset($updates['status'])) {
        $status = is_bool($updates['status']) ? ($updates['status'] ? 'open' : 'closed') : strtolower(trim((string) $updates['status']));
        if (!in_array($status, ['open', 'closed', 'scheduled'], TRUE)) {
          return ['success' => FALSE, 'error' => "status is open, closed or scheduled, not '{$updates['status']}'."];
        }
        $webform->setStatus($status);
      }

      if (isset($updates['elements'])) {
        $encoded = $this->elementProperties((array) $updates['elements'], '');
        if (is_string($encoded)) {
          return ['success' => FALSE, 'error' => $encoded];
        }
        $webform->set('elements', Yaml::encode($encoded));
      }

      // One element at a time: a model that had to send all of them back
      // to add one often could not write so large a call.
      if (isset($updates['set_elements']) || isset($updates['remove_elements'])) {
        // Those this call gave, if it did: Webform's decoded copy is of before.
        $elements = isset($updates['elements']) ? $encoded : $webform->getElementsDecoded();
        foreach ((array) ($updates['remove_elements'] ?? []) as $name) {
          if (!array_key_exists((string) $name, $elements)) {
            return [
              'success' => FALSE,
              'error' => "Webform '$id' has no element '$name'. Its elements: " . implode(', ', array_keys($elements)) . '.',
            ];
          }
          unset($elements[(string) $name]);
        }
        if (isset($updates['set_elements'])) {
          $encoded = $this->elementProperties((array) $updates['set_elements'], '');
          if (is_string($encoded)) {
            return ['success' => FALSE, 'error' => $encoded];
          }
          foreach ($encoded as $name => $element) {
            $elements[$name] = $element;
          }
        }
        $webform->set('elements', Yaml::encode($elements));
      }

      if (isset($updates['settings'])) {
        // A key webform does not have was stored and did nothing: the
        // tool's own example, submission_limit, is not one (limit_total is).
        $known = method_exists($webform, 'getDefaultSettings') ? array_keys($webform::getDefaultSettings()) : NULL;
        if ($known !== NULL) {
          $unknown = array_values(array_diff(array_keys((array) $updates['settings']), $known));
          if ($unknown !== []) {
            // The settings that share the rarest words with what was asked:
            // "limit" says more than "submission", which dozens have.
            $frequency = array_count_values(array_merge(...array_map(static fn($c) => array_unique(explode('_', $c)), $known)));
            $near = [];
            foreach ($unknown as $key) {
              $words = array_filter(explode('_', strtolower((string) $key)));
              $scores = [];
              foreach ($known as $candidate) {
                $shared = array_intersect($words, explode('_', $candidate));
                if ($shared !== []) {
                  $scores[$candidate] = array_sum(array_map(static fn($w) => 1000 / $frequency[$w], $shared)) - levenshtein((string) $key, $candidate);
                }
              }
              arsort($scores);
              $near += array_combine(array_keys(array_slice($scores, 0, 5, TRUE)), array_keys(array_slice($scores, 0, 5, TRUE)));
            }
            return [
              'success' => FALSE,
              'error' => 'Webform has no setting ' . implode(', ', $unknown) . '.' . ($near ? ' Did you mean ' . implode(', ', array_slice($near, 0, 6)) . '?' : '') . ' Nothing was saved.',
            ];
          }
        }
        foreach ($updates['settings'] as $key => $value) {
          $webform->setSetting($key, $value);
        }
      }

      if ((isset($updates['elements']) || isset($updates['set_elements']) || isset($updates['remove_elements'])) && ($why = $this->elementsRefused($webform)) !== NULL) {
        return ['success' => FALSE, 'error' => $why];
      }
      $webform->save();

      $this->auditLogger->logSuccess('update_webform', 'webform', $id, [
        'updates' => array_keys($updates),
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'id' => $webform->id(),
          'title' => $webform->label(),
          'status' => $webform->isOpen() ? 'open' : 'closed',
          'message' => "Webform '$id' updated successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('update_webform', 'webform', $id, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to update webform: ' . $e->getMessage()];
    }
  }

  /**
   * Why an update needs a person's yes, if it does.
   *
   * A purge setting has cron delete submissions, and the answers to an
   * element that goes show nowhere. Only where the call would go on: a
   * call that is refused anyway says why itself.
   *
   * @param string $id
   *   The webform ID.
   * @param array $updates
   *   The arguments of the update.
   */
  public function reasonToAsk(string $id, array $updates): ?string {
    $webform = $id === '' ? NULL : $this->entityTypeManager->getStorage('webform')->load($id);
    if (!$webform || EntityAccess::denied($webform, 'update') !== NULL) {
      return NULL;
    }
    $count = ContentAtStake::count($this->entityTypeManager, $webform);
    if ($count === 0) {
      return NULL;
    }

    $what = [];
    $settings = (array) ($updates['settings'] ?? []);
    [$kinds, $days] = self::purging($settings['purge'] ?? $webform->getSetting('purge'), $settings['purge_days'] ?? $webform->getSetting('purge_days'));
    [$oldKinds, $oldDays] = self::purging($webform->getSetting('purge'), $webform->getSetting('purge_days'));
    if ($kinds !== [] && (array_diff($kinds, $oldKinds) !== [] || $days < $oldDays)) {
      if (ContentAtStake::refusal($this->accessManager, $count, 'submissions') !== NULL) {
        return NULL;
      }
      $what[] = sprintf('has cron delete %s submissions older than %d days', implode(' and ', $kinds), $days);
    }

    $gone = $this->elementsTakenAway($webform, $updates);
    if ($gone !== []) {
      // Webform refuses this itself where there are completed results.
      if ($this->elementsValidator !== NULL && $webform->hasSubmissions()) {
        return NULL;
      }
      $what[] = sprintf('takes away the elements %s, and the answers to them no longer show', implode(', ', $gone));
    }

    return $what === [] ? NULL : sprintf("The webform '%s' (%s) has %d submission(s). This %s.", $webform->label(), $webform->id(), $count, implode(', and ', $what));
  }

  /**
   * What a purge setting deletes, and after how many days.
   *
   * As saved (text and a whole number) and as Webform's cron reads it: it
   * finds the setting in any letter case, and takes any spelling but its
   * own "draft" and "completed" as both.
   *
   * @return array{0: string[], 1: int}
   *   The kinds of submissions, none when nothing is purged, and the days.
   */
  private static function purging(mixed $purge, mixed $days): array {
    $purge = (string) $purge;
    $days = (int) $days;
    if ($days <= 0 || !in_array(strtolower($purge), ['draft', 'completed', 'all'], TRUE)) {
      return [[], 0];
    }
    return [in_array($purge, ['draft', 'completed'], TRUE) ? [$purge] : ['draft', 'completed'], $days];
  }

  /**
   * The names of the elements an update takes away.
   *
   * @return string[]
   *   None when the call changes no elements, or would be refused.
   */
  private function elementsTakenAway(object $webform, array $updates): array {
    if (!isset($updates['elements']) && empty($updates['set_elements']) && empty($updates['remove_elements'])) {
      return [];
    }
    if ($this->sourceDenied(array_merge((array) ($updates['elements'] ?? []), (array) ($updates['set_elements'] ?? []))) !== NULL) {
      return [];
    }
    // Decoded here: the entity's own copy is kept and would go stale.
    $before = (array) Yaml::decode((string) $webform->get('elements'));
    $after = isset($updates['elements']) ? $this->elementProperties((array) $updates['elements'], '') : $before;
    $set = $this->elementProperties((array) ($updates['set_elements'] ?? []), '');
    if (is_string($after) || is_string($set)) {
      return [];
    }
    foreach ((array) ($updates['remove_elements'] ?? []) as $name) {
      unset($after[(string) $name]);
    }
    foreach ($set as $name => $element) {
      $after[$name] = $element;
    }
    return array_values(array_diff(self::elementNames($before), self::elementNames($after)));
  }

  /**
   * The names of all elements, those inside a container too.
   *
   * @return string[]
   *   The names.
   */
  private static function elementNames(array $elements): array {
    $names = [];
    foreach ($elements as $key => $element) {
      if (!str_starts_with((string) $key, '#') && is_array($element)) {
        if (isset($element['#type'])) {
          $names[] = (string) $key;
        }
        $names = array_merge($names, self::elementNames($element));
      }
    }
    return $names;
  }

  /**
   * Delete a webform.
   *
   * @param string $id
   *   The webform ID.
   *
   * @return array
   *   Result of the operation.
   */
  public function deleteWebform(string $id): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $webform = $this->entityTypeManager->getStorage('webform')->load($id);

    if (!$webform) {
      return ['success' => FALSE, 'error' => "Webform '$id' not found."];
    }
    if (($denied = EntityAccess::denied($webform, 'delete')) !== NULL) {
      return $denied;
    }

    // The webform module deletes every submission with it, whoever may see
    // them: so they are counted whoever may see them.
    $submissionCount = ContentAtStake::count($this->entityTypeManager, $webform);
    if (($refusal = ContentAtStake::refusal($this->accessManager, $submissionCount, 'submissions')) !== NULL) {
      return $refusal;
    }

    try {
      $title = $webform->label();

      // What Drupal deletes with the webform: a block that shows it, and
      // whatever else depends on it. Asked before the delete.
      $dependents = ConfigDependents::of($webform);
      $webform->delete();

      $this->auditLogger->logSuccess('delete_webform', 'webform', $id, [
        'title' => $title,
        'submissions_deleted' => (int) $submissionCount,
      ] + ConfigDependents::names($dependents));

      return [
        'success' => TRUE,
        'data' => [
          'id' => $id,
          'title' => $title,
          'submissions_deleted' => (int) $submissionCount,
          'message' => "Webform '$title' and $submissionCount submission(s) deleted successfully." . ConfigDependents::after($dependents),
        ] + ConfigDependents::names($dependents),
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_webform', 'webform', $id, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to delete webform: ' . $e->getMessage()];
    }
  }

  /**
   * Delete a submission.
   *
   * @param int $sid
   *   The submission ID.
   *
   * @return array
   *   Result of the operation.
   */
  public function deleteSubmission(int $sid): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $submission = $this->entityTypeManager->getStorage('webform_submission')->load($sid);

    if (!$submission) {
      return ['success' => FALSE, 'error' => "Submission with ID $sid not found."];
    }
    // A user who may read only their own submissions deleted anyone's.
    if (($denied = EntityAccess::denied($submission, 'delete')) !== NULL) {
      return $denied;
    }

    try {
      $webformId = $submission->getWebform()->id();
      $webformTitle = $submission->getWebform()->label();

      $submission->delete();

      $this->auditLogger->logSuccess('delete_submission', 'webform_submission', (string) $sid, [
        'webform_id' => $webformId,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'sid' => $sid,
          'webform_id' => $webformId,
          'webform_title' => $webformTitle,
          'message' => "Submission $sid deleted successfully.",
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_submission', 'webform_submission', (string) $sid, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to delete submission: ' . $e->getMessage()];
    }
  }

  /**
   * Process elements for output, those inside a container under "elements".
   *
   * @param array $elements
   *   Raw elements array.
   * @param string[]|null $shown
   *   The keys of the elements to give; NULL for all.
   *
   * @return array
   *   Processed elements.
   */
  protected function processElements(array $elements, ?array $shown = NULL): array {
    $processed = [];

    foreach ($elements as $key => $element) {
      $key = (string) $key;
      if (str_starts_with($key, '#') || !is_array($element) || ($shown !== NULL && !in_array($key, $shown, TRUE))) {
        continue;
      }

      $processed[$key] = [
        'type' => $element['#type'] ?? 'unknown',
        'title' => $element['#title'] ?? $key,
        'required' => $element['#required'] ?? FALSE,
        'description' => $element['#description'] ?? NULL,
      ];

      // Add type-specific properties.
      if (isset($element['#options'])) {
        $processed[$key]['options'] = $element['#options'];
      }
      if (isset($element['#default_value'])) {
        $processed[$key]['default_value'] = $element['#default_value'];
      }
      if (isset($element['#placeholder'])) {
        $processed[$key]['placeholder'] = $element['#placeholder'];
      }
      // A fieldset, a wizard page: only the top level was given, and the
      // form looked as if it had no fields (audit before 1.0.0).
      $inside = $this->processElements($element, $shown);
      if ($inside !== []) {
        $processed[$key]['elements'] = $inside;
      }
    }

    return $processed;
  }

  /**
   * The refusal when the user may not write these elements, or NULL.
   *
   * Elements given as properties are Webform's source: any type and any
   * property. Webform's own source editor needs "edit webform source", a
   * Twig template "edit webform twig" too, and its View element "edit
   * webform source" or "administer views". The tools asked only create or
   * update access. Taking an element away is an update, as in Webform's UI.
   */
  private function sourceDenied(array $elements): ?array {
    if ($elements === []) {
      return NULL;
    }
    if (($denied = EntityAccess::permissionDenied('edit webform source', 'write the elements of a webform as source')) !== NULL) {
      return $denied;
    }
    $twig = FALSE;
    $look = static function (array $properties) use (&$look, &$twig): void {
      foreach ($properties as $key => $value) {
        $key = ltrim((string) $key, '#');
        // A custom display format is Twig too, and Webform's element form asks
        // the same for it, on a composite's own parts as well.
        if ($key === 'template' || ($key === 'type' && is_string($value) && str_contains($value, 'twig'))
          || (preg_match('/(^|__)format(_items)?_(html|text)$/', $key) && !empty($value))) {
          $twig = TRUE;
        }
        if (is_array($value)) {
          $look($value);
        }
      }
    };
    $look($elements);
    return $twig ? EntityAccess::permissionDenied('edit webform twig', 'write a Twig template into a webform') : NULL;
  }

  /**
   * The elements with "#" property keys, as Drupal stores them, or an error.
   *
   * Both ways of writing a property are taken: "#type" as webform's YAML has
   * it, and "type". Before, only plain keys of seven names were read, and an
   * element written with "#" keys, as the tools' descriptions said, was
   * stored empty with "success".
   */
  private function elementProperties(array $elements, string $parent): array|string {
    $out = [];
    foreach ($elements as $key => $element) {
      $name = $parent . $key;
      if (!is_array($element)) {
        return "Element '$name' must be an object, like {\"#type\": \"textfield\", \"#title\": \"Name\"}.";
      }
      $properties = [];
      foreach ($element as $property => $value) {
        $property = (string) $property;
        // A child of a container (a fieldset) is an element of its own.
        if (is_array($value) && (isset($value['#type']) || isset($value['type']))) {
          $child = $this->elementProperties([$property => $value], $name . '.');
          if (is_string($child)) {
            return $child;
          }
          $properties += $child;
          continue;
        }
        $property = str_starts_with($property, '#') ? $property : '#' . $property;
        $properties[$property] = $property === '#required' ? (bool) $value : $value;
      }
      if (!isset($properties['#type'])) {
        return "Element '$name' has no type. Give each element one, like {\"#type\": \"email\", \"#title\": \"Email\"}.";
      }
      $out[$key] = $properties;
    }
    return $out;
  }

}
