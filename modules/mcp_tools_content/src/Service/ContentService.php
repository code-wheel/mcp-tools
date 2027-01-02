<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_content\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\mcp_tools\Service\FieldValue;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\ActiveWorkspace;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\WhereUsed;
use Drupal\mcp_tools\Service\EntityReferences;
use Drupal\mcp_tools\Service\TextFormatUse;
use Drupal\mcp_tools\Service\TextLoss;
use Drupal\node\NodeInterface;

/**
 * Service for content CRUD operations.
 */
class ContentService {

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected AccountProxyInterface $currentUser,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected TimeInterface $time,
    protected ModuleHandlerInterface $moduleHandler,
    protected ?object $moderationInformation = NULL,
    protected ?WhereUsed $whereUsed = NULL,
  ) {}

  /**
   * Create new content.
   */
  public function createContent(string $type, string $title, array $fields = [], array $options = []): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $nodeType = $this->entityTypeManager->getStorage('node_type')->load($type);
    if ($nodeType && ($denied = EntityAccess::createDenied('node', $type)) !== NULL) {
      return $denied;
    }
    if (!$nodeType) {
      return [
        'success' => FALSE,
        'error' => "Content type '$type' not found."
          . " Use mcp_tools_list_content_types to see available types.",
      ];
    }

    $fieldDefinitions = $this->entityFieldManager->getFieldDefinitions('node', $type);

    // Fail loudly on unknown keys, as updateContent() does: a node drops a
    // field it does not have without a word, and the call would report
    // success for a value that was never stored.
    $unknown = [];
    foreach (array_keys($fields) as $fieldName) {
      if (!isset($fieldDefinitions[$this->resolveFieldName((string) $fieldName, $fieldDefinitions)])) {
        $unknown[] = (string) $fieldName;
      }
    }
    if (!empty($unknown)) {
      return [
        'success' => FALSE,
        'error' => sprintf("Unknown field(s) on content type '%s': %s. Nothing was created. %s", $type, implode(', ', $unknown), $this->ownFields($fieldDefinitions)),
      ];
    }

    try {
      $nodeData = [
        'type' => $type,
        'title' => $title,
        'uid' => $options['uid'] ?? $this->currentUser->id(),
        'status' => $options['status'] ?? 0,
      ];

      $asGiven = [];
      foreach ($fields as $fieldName => $value) {
        if (!str_starts_with($fieldName, 'field_') && !in_array($fieldName, ['body'])) {
          $checkName = 'field_' . $fieldName;
          if (isset($fieldDefinitions[$checkName])) {
            $fieldName = $checkName;
          }
        }
        // Create access was asked for this type, not for one among the fields.
        if ($fieldName === 'type') {
          return [
            'success' => FALSE,
            'error' => "The content type goes in 'type', not among the fields. Nothing was created.",
          ];
        }
        $asGiven[$fieldName] = $value;
        $nodeData[$fieldName] = $this->normalizeFieldValue($fieldName, $value, $fieldDefinitions);
      }

      $node = $this->entityTypeManager->getStorage('node')->create($nodeData);
      // Use getCurrentTime() to avoid frozen REQUEST_TIME in server mode.
      $now = $this->time->getCurrentTime();
      $node->setCreatedTime($now);
      $node->setChangedTime($now);
      // On moderated content the workflow's state decides the status, as
      // updateContent() says for an update.
      // An owner or a status given among the fields is given all the same:
      // it went in unasked, and a writer published as user 1.
      $statusGiven = isset($options['status']) || array_key_exists('status', $asGiven);
      if ($statusGiven && $this->moderationInformation !== NULL && $this->moderationInformation->isModeratedEntity($node)) {
        return [
          'success' => FALSE,
          'error' => "Content type '$type' is under a moderation workflow: its state decides whether new content is published. Leave status out, and use mcp_moderation_set_state for that. Nothing was created.",
          'code' => 'MODERATED',
        ];
      }
      // The fields the call set: the owner and the status only when given,
      // the defaults are the tool's.
      $given = array_diff(array_keys($nodeData), ['type', 'uid', 'status']);
      foreach (['status', 'uid'] as $field) {
        if (isset($options[$field]) || array_key_exists($field, $asGiven)) {
          $given[] = $field;
        }
      }
      if (($denied = EntityAccess::fieldsDenied($node, $given)) !== NULL) {
        return $denied;
      }
      if (($problem = EntityReferences::problem($node)) !== NULL) {
        return ['success' => FALSE, 'error' => $problem];
      }
      $node->save();

      $this->auditLogger->logSuccess('create_content', 'node', (string) $node->id(), [
        'title' => $title,
        'type' => $type,
      ]);

      // Say which it is: "created successfully" read as "published" to a
      // model, and without a status the item is a draft.
      $message = $node->isPublished()
        ? "Content '$title' created and published."
        : "Content '$title' created as an unpublished draft. Publish it with mcp_publish_content.";
      if (($notice = TextLoss::notice($node, $asGiven)) !== '') {
        $message .= ' ' . $notice;
      }
      // And say when nothing but the title was given. A model that was
      // asked for a body text sent none and reported it as set.
      if ($fields === []) {
        $unset = [];
        foreach ($fieldDefinitions as $fieldName => $definition) {
          if (!$definition->getFieldStorageDefinition()->isBaseField() && $node->get($fieldName)->isEmpty()) {
            $unset[] = $fieldName;
          }
        }
        if ($unset !== []) {
          $message .= ' Only the title was set. This content type also has: ' . implode(', ', array_slice($unset, 0, 10))
            . (count($unset) > 10 ? ' and ' . (count($unset) - 10) . ' more' : '') . '. Set them with mcp_update_content.';
        }
      }

      return [
        'success' => TRUE,
        'data' => [
          'nid' => $node->id(),
          'uuid' => $node->uuid(),
          'title' => $title,
          'status' => $node->isPublished() ? 'published' : 'draft',
          'url' => $node->toUrl()->toString(),
          'message' => $message,
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('create_content', 'node', 'new', ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to create content: ' . $e->getMessage()];
    }
  }

  /**
   * Update existing content in its source language.
   *
   * Per-language updates of translations are handled by the
   * mcp_tools_translate submodule; this method always operates on the
   * node's default (source) translation.
   *
   * @param int $nid
   *   The node ID.
   * @param array $updates
   *   Field values keyed by field name, plus the special keys "title" and
   *   "status". Unknown field names are rejected before anything is saved.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function updateContent(int $nid, array $updates): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $node = LatestRevision::forEdit($this->entityTypeManager, 'node', $nid);
    if ($node && ($denied = EntityAccess::denied($node, 'update')) !== NULL) {
      return $denied;
    }
    if (!$node instanceof NodeInterface) {
      return [
        'success' => FALSE,
        'error' => "Content with ID $nid not found."
          . " Use mcp_tools_search_content to find content by title or mcp_tools_get_recent_content to browse.",
      ];
    }

    $fieldDefinitions = $this->entityFieldManager->getFieldDefinitions('node', $node->bundle());

    // Fail loudly on unknown keys before touching the node: a silently
    // skipped field would report success without applying the change.
    if (array_key_exists('paragraphs', $updates)) {
      return [
        'success' => FALSE,
        'error' => "The 'paragraphs' map is only supported for per-language updates."
          . " Pass language (a language code such as 'fr') to update a translation's paragraphs, or set the"
          . ' paragraph reference field itself (e.g. field_paragraphs) to replace the'
          . ' composition in the source language.',
      ];
    }
    if (array_key_exists('status', $updates) && $this->moderationInformation !== NULL && $this->moderationInformation->isModeratedEntity($node)) {
      return [
        'success' => FALSE,
        'error' => "Content $nid is under a moderation workflow: its state decides whether it is published. Leave status out, and use mcp_moderation_set_state for that. Nothing was saved.",
        'code' => 'MODERATED',
      ];
    }
    if (array_key_exists('status', $updates)) {
      $updates['status'] = FieldValue::yesOrNo($updates['status']);
      if ($updates['status'] === NULL) {
        return [
          'success' => FALSE,
          'error' => 'status takes true or false: true publishes, false unpublishes. Nothing was updated.',
          'code' => 'VALIDATION_ERROR',
        ];
      }
    }
    $unknown = [];
    foreach (array_keys($updates) as $fieldName) {
      if (in_array($fieldName, ['title', 'status'], TRUE)) {
        continue;
      }
      if (!$node->hasField($this->resolveFieldName((string) $fieldName, $fieldDefinitions))) {
        $unknown[] = (string) $fieldName;
      }
    }
    if (!empty($unknown)) {
      return [
        'success' => FALSE,
        'error' => sprintf(
          "Unknown field(s) on node %d (%s): %s. Nothing was updated. %s",
          $nid,
          $node->bundle(),
          implode(', ', $unknown),
          $this->ownFields($fieldDefinitions),
        ),
      ];
    }

    $given = [];
    foreach (array_keys($updates) as $fieldName) {
      $given[] = in_array($fieldName, ['title', 'status'], TRUE) ? (string) $fieldName : $this->resolveFieldName((string) $fieldName, $fieldDefinitions);
    }
    if (($denied = EntityAccess::fieldsDenied($node, $given)) !== NULL) {
      return $denied;
    }

    $sourceLangcode = $node->language()->getId();

    try {
      $updatedFields = [];
      foreach ($updates as $fieldName => $value) {
        if ($fieldName === 'title') {
          $node->setTitle($value);
          $updatedFields[] = 'title';
          continue;
        }
        if ($fieldName === 'status') {
          $value ? $node->setPublished() : $node->setUnpublished();
          $updatedFields[] = 'status';
          continue;
        }

        $fieldName = $this->resolveFieldName((string) $fieldName, $fieldDefinitions);
        $node->set($fieldName, $this->normalizeFieldValue($fieldName, $value, $fieldDefinitions));
        $updatedFields[] = $fieldName;
      }

      $node->setNewRevision(TRUE);
      $node->setRevisionLogMessage('Updated via MCP Tools');
      if (($problem = EntityReferences::problem($node)) !== NULL) {
        return ['success' => FALSE, 'error' => $problem];
      }
      $node->save();

      $this->auditLogger->logSuccess('update_content', 'node', (string) $nid, [
        'updates' => array_keys($updates),
        'language' => $sourceLangcode,
      ]);

      $data = [
        'nid' => $nid,
        'title' => $node->getTitle(),
        'language' => $sourceLangcode,
        'fields_updated' => $updatedFields,
        'revision_id' => $node->getRevisionId(),
        'message' => sprintf(
          "Content updated successfully in '%s' (the source language).",
          $sourceLangcode,
        ),
      ];
      $asGiven = [];
      foreach ($updates as $fieldName => $value) {
        $asGiven[$this->resolveFieldName((string) $fieldName, $fieldDefinitions)] = $value;
      }
      if (($notice = TextLoss::notice($node, $asGiven)) !== '') {
        $data['message'] .= ' ' . $notice;
      }
      // The edit went to a draft that waits, not to what is live. The answer
      // gave the draft's title only, so a model that had found the live
      // title "corrected" it back, and undid the draft's own change.
      // In a workspace every save is pending there, and a load gives the
      // workspace's version: the tool base says where the change went.
      if (!$node->isDefaultRevision() && ActiveWorkspace::get() === NULL) {
        $live = $this->entityTypeManager->getStorage('node')->load($nid);
        $data['draft'] = TRUE;
        $data['live_title'] = $live?->getTitle();
        $data['message'] .= sprintf(
          " This is the draft that waits for publishing, not what is live: the draft's title is '%s', the live one stays '%s' until the draft is published (mcp_moderation_set_state). The draft's other changes are its own: leave them unless you were asked to change them.",
          $node->getTitle(),
          (string) $live?->getTitle(),
        );
      }

      return ['success' => TRUE, 'data' => $data];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('update_content', 'node', (string) $nid, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to update content: ' . $e->getMessage()];
    }
  }

  /**
   * Changes a part of a text field, and saves it as updateContent() does.
   *
   * A model that fixed one sentence sent the whole body back, and a long one
   * came back cut short or changed elsewhere. One kind of change a call:
   * find and replace (once, or every place with $all), or text added at the
   * end or the start. The text is read from the revision updateContent()
   * changes (a waiting draft too), in the source language, or in the
   * language given: then it is saved as a translation update is.
   *
   * @param int $nid
   *   The node ID.
   * @param string $fieldName
   *   The field, by name or without field_, or "title".
   * @param array $edit
   *   One of: find and replace_with (and all), append, prepend.
   * @param int $delta
   *   Which value of a field with several.
   * @param string|null $langcode
   *   The language version to change; NULL for the source language.
   * @param callable|null $saveTranslation
   *   Saves a language version: fn(int $nid, string $langcode, array
   *   $updates): array. The translate module's update, where it is on.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function editText(int $nid, string $fieldName, array $edit, int $delta = 0, ?string $langcode = NULL, ?callable $saveTranslation = NULL): array {
    $node = LatestRevision::load($this->entityTypeManager, 'node', $nid, $langcode);
    if (!$node instanceof NodeInterface) {
      return [
        'success' => FALSE,
        'error' => "Content with ID $nid not found. Use mcp_tools_search_content to find content by title.",
      ];
    }
    // Another language than the source one: its own text is read, and the
    // save is a translation's.
    $translated = $langcode !== NULL && $langcode !== $node->getUntranslated()->language()->getId();
    if ($translated && $node->language()->getId() !== $langcode) {
      $live = $this->entityTypeManager->getStorage('node')->load($nid);
      return [
        'success' => FALSE,
        'error' => sprintf("Content %d has no '%s' version. Its languages: %s.", $nid, $langcode, implode(', ', array_keys(($live ?? $node)->getTranslationLanguages()))),
      ];
    }
    if ($translated && $saveTranslation === NULL) {
      return [
        'success' => FALSE,
        'error' => 'A change in another language needs the module mcp_tools_translate. Leave language out to change the source language.',
      ];
    }
    // It is saved by the translate tools' service: their permission too, as
    // for a call of them (found 2026-11-28).
    if ($translated && !$this->currentUser->hasPermission('mcp_tools use translation')) {
      return [
        'success' => FALSE,
        'error' => "A change in another language needs the permission 'mcp_tools use translation', as the translate tools do. Nothing was changed.",
        'code' => 'ACCESS_DENIED',
      ];
    }
    if (($denied = EntityAccess::denied($node, 'view')) !== NULL) {
      return $denied;
    }
    $definitions = $this->entityFieldManager->getFieldDefinitions('node', $node->bundle());
    $textTypes = ['string', 'string_long', 'text', 'text_long', 'text_with_summary'];
    $textFields = array_keys(array_filter($definitions, static fn($d) => in_array($d->getType(), $textTypes, TRUE) && ($d->getName() === 'title' || !$d->getFieldStorageDefinition()->isBaseField())));
    $name = $this->resolveFieldName($fieldName, $definitions);
    if (!in_array($name, $textFields, TRUE)) {
      return [
        'success' => FALSE,
        'error' => "'$fieldName' is not a text field of this content. Its text fields: " . implode(', ', $textFields) . '.',
      ];
    }
    // "Is not in the field" and "is there twice" tell what the field holds.
    if (($denied = EntityAccess::fieldHidden($node, $name)) !== NULL) {
      return $denied;
    }
    $kinds = array_values(array_filter(['find', 'append', 'prepend'], static fn($k) => isset($edit[$k]) && $edit[$k] !== ''));
    if (count($kinds) !== 1) {
      return [
        'success' => FALSE,
        'error' => 'Give one kind of change: find with replace_with, or append, or prepend. Nothing was saved.',
      ];
    }
    $items = $node->get($name);
    if (!isset($items[$delta])) {
      return [
        'success' => FALSE,
        'error' => "$name has " . count($items) . " value(s); there is no value $delta. Nothing was saved.",
      ];
    }
    // Drupal's form locks a text in a format the user may not use. Edited
    // here, all of it went over to another format with the few words.
    $format = (string) ($items[$delta]->getValue()['format'] ?? '');
    if ($format !== '' && TextFormatUse::refused($format)) {
      return [
        'success' => FALSE,
        'error' => "$name is written in the text format '$format', which this user may not use. Nothing was saved.",
        'code' => 'ACCESS_DENIED',
      ];
    }
    $current = (string) $items[$delta]->value;
    $replaced = 0;
    switch ($kinds[0]) {
      case 'find':
        $find = (string) $edit['find'];
        $count = substr_count($current, $find);
        if ($count === 0) {
          $hint = stripos($current, $find) !== FALSE ? ' It is there with other capitals: give it as the text has it.' : '';
          return ['success' => FALSE, 'error' => "'$find' is not in $name.$hint Nothing was saved."];
        }
        if ($count > 1 && empty($edit['all'])) {
          return [
            'success' => FALSE,
            'error' => "'$find' is in $name $count times. Give more of the text around it, or all: true to change every one. Nothing was saved.",
          ];
        }
        $with = (string) ($edit['replace_with'] ?? '');
        $new = empty($edit['all']) ? substr_replace($current, $with, strpos($current, $find), strlen($find)) : str_replace($find, $with, $current);
        $replaced = empty($edit['all']) ? 1 : $count;
        break;

      case 'append':
        $new = $current . (string) $edit['append'];
        break;

      default:
        $new = (string) $edit['prepend'] . $current;
    }
    if ($translated) {
      // A translation update takes one text and keeps the format and the
      // summary this language has.
      if ($name !== 'title' && count($items) > 1) {
        return [
          'success' => FALSE,
          'error' => "$name has several values: change it in another language with mcp_update_content and language. Nothing was saved.",
        ];
      }
      $result = $saveTranslation($nid, $langcode, [$name => $new]);
    }
    elseif ($name === 'title') {
      $result = $this->updateContent($nid, ['title' => $new]);
    }
    else {
      $values = $items->getValue();
      $values[$delta]['value'] = $new;
      $result = $this->updateContent($nid, [$name => $values]);
    }
    if (!($result['success'] ?? FALSE)) {
      return $result;
    }
    $keep = ['nid', 'title', 'revision_id', 'message', 'draft', 'live_title', 'language'];
    $data = array_intersect_key($result['data'] ?? [], array_flip($keep));
    $data += ['field' => $name, 'replaced' => $replaced, 'length' => mb_strlen($new)];
    return ['success' => TRUE, 'data' => $data];
  }

  /**
   * The markup an editor's text holds for a media item or a link to content.
   *
   * A model guessed the embed markup and wrote links by hand; a wrong uuid
   * or id showed as a broken embed or link. Only for an item that is there
   * and that the user may see. With a format, says whether it shows a media
   * embed (its Embed media filter).
   *
   * @return array
   *   Legacy MCP result.
   */
  public function embedMarkup(string $entityType, int $id, ?string $format = NULL): array {
    if (!in_array($entityType, ['media', 'node'], TRUE) || !$this->entityTypeManager->hasDefinition($entityType)) {
      return [
        'success' => FALSE,
        'error' => "entity_type is media or node (media needs the Media module on). Nothing else is put in text this way.",
      ];
    }
    $entity = $this->entityTypeManager->getStorage($entityType)->load($id);
    if ($entity === NULL) {
      return ['success' => FALSE, 'error' => "There is no $entityType $id."];
    }
    if (($denied = EntityAccess::denied($entity, 'view')) !== NULL) {
      return $denied;
    }
    $label = (string) $entity->label();
    if ($entityType === 'node') {
      $markup = '<a href="/node/' . $entity->id() . '">' . Html::escape($label) . '</a>';
      $message = "A link to '$label'. Put it in a text with mcp_content_edit_text.";
    }
    else {
      $markup = '<drupal-media data-entity-type="media" data-entity-uuid="' . $entity->uuid() . '"></drupal-media>';
      $message = "The embed of the media '$label'. Put it in a text with mcp_content_edit_text.";
      if ($format !== NULL && $format !== '') {
        $shows = [];
        foreach ($this->entityTypeManager->getStorage('filter_format')->loadMultiple() as $candidate) {
          if ($candidate->status() && $candidate->filters()->has('media_embed') && $candidate->filters('media_embed')->status) {
            $shows[] = (string) $candidate->id();
          }
        }
        if (!in_array($format, $shows, TRUE)) {
          $message .= " The text format '$format' does not show it (no Embed media filter): a reader gets nothing there." . ($shows !== [] ? ' Formats that show it: ' . implode(', ', $shows) . '.' : ' No format of this site shows it.');
        }
      }
    }
    return [
      'success' => TRUE,
      'data' => [
        'markup' => $markup,
        'label' => $label,
        'uuid' => $entity->uuid(),
        'message' => $message,
      ],
    ];
  }

  /**
   * Resolves a caller-supplied field name against the field definitions.
   *
   * Accepts both "description" and "field_description" for a field stored
   * as "field_description".
   *
   * @param string $fieldName
   *   The caller-supplied field name.
   * @param array $fieldDefinitions
   *   Field definitions for the bundle.
   *
   * @return string
   *   The resolved field name (unchanged when no prefixed variant exists).
   */
  protected function resolveFieldName(string $fieldName, array $fieldDefinitions): string {
    return FieldValue::fieldName($fieldDefinitions, $fieldName) ?? $fieldName;
  }

  /**
   * Delete a node, or a single translation of a node.
   *
   * The full-node delete removes every translation at once and therefore
   * requires the explicit $confirmDeleteAll flag; a bare nid is rejected so
   * that no ambiguous or mistyped call can fall through to the destructive
   * default.
   *
   * @param int $nid
   *   The node ID.
   * @param string|null $langcode
   *   When given, delete only this translation and keep all other language
   *   versions. Mutually exclusive with $confirmDeleteAll.
   * @param bool $confirmDeleteAll
   *   Explicit confirmation to delete the entire node with all translations.
   *
   * @return array
   *   Legacy MCP result naming the affected language version(s).
   */
  public function deleteContent(int $nid, ?string $langcode = NULL, bool $confirmDeleteAll = FALSE): array {
    if (!$this->accessManager->canWrite('delete')) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    if ($node && ($denied = EntityAccess::denied($node, 'delete')) !== NULL) {
      return $denied;
    }
    if (!$node instanceof NodeInterface) {
      return [
        'success' => FALSE,
        'error' => "Content with ID $nid not found."
          . " Use mcp_tools_search_content to find content by title or mcp_tools_get_recent_content to browse.",
      ];
    }

    if ($langcode !== NULL && $confirmDeleteAll) {
      return [
        'success' => FALSE,
        'error' => 'Ambiguous request: pass either language (delete a single translation)'
          . ' or confirm_delete_all (delete the whole node), never both.',
      ];
    }

    $languages = array_keys($node->getTranslationLanguages());
    $sourceLangcode = $node->getUntranslated()->language()->getId();

    if ($langcode !== NULL) {
      // The page stays, so nothing is left behind: the answer has the
      // fields of a delete, empty.
      $result = $this->deleteTranslation($node, $langcode, $languages, $sourceLangcode);
      if (!empty($result['success']) && isset($result['data'])) {
        $result['data'] += ['used_by' => [], 'used_by_count' => 0, 'goes_with_it' => []];
      }
      return $result;
    }

    if (!$confirmDeleteAll) {
      return [
        'success' => FALSE,
        'error' => sprintf(
          "Refused: node %d ('%s') has %d language version(s): %s. Deleting the node removes ALL of them."
          . " Pass confirm_delete_all: true to delete everything, or language with one of those codes to delete a single translation.",
          $nid,
          $node->getTitle(),
          count($languages),
          implode(', ', $languages),
        ),
      ];
    }

    try {
      $title = $node->getTitle();
      $type = $node->bundle();
      // Asked before the delete: what uses the page, and what Drupal
      // deletes with it. Drupal says neither.
      $left = $this->whereUsed?->left($node) ?? WhereUsed::NOTHING;
      $node->delete();

      $restorable = $this->moduleHandler->moduleExists('trash');
      $after = ($restorable ? ' It was moved to the trash and can be restored.' : ' This is permanent and cannot be undone.')
        . ($left['sentence'] !== '' ? ' ' . $left['sentence'] : '');
      $this->auditLogger->logSuccess('delete_content', 'node', (string) $nid, [
        'title' => $title,
        'type' => $type,
        'languages' => $languages,
        'used_by_count' => $left['used_by_count'],
        'goes_with_it' => $left['goes_with_it'],
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'nid' => $nid,
          'title' => $title,
          'languages_deleted' => $languages,
          'remaining_languages' => [],
          'used_by' => $left['used_by'],
          'used_by_count' => $left['used_by_count'],
          'goes_with_it' => $left['goes_with_it'],
          'message' => sprintf(
            "Content '%s' deleted, including all language versions (%s).",
            $title,
            implode(', ', $languages),
          ) . $after,
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_content', 'node', (string) $nid, ['error' => $e->getMessage()]);
      return ['success' => FALSE, 'error' => 'Failed to delete content: ' . $e->getMessage()];
    }
  }

  /**
   * Deletes a single translation of a node, keeping all other languages.
   *
   * The save creates a new revision, so earlier revisions retain the removed
   * translation as a recovery path (translation removal does not go through
   * the trash).
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node (default translation object).
   * @param string $langcode
   *   The language code of the translation to remove.
   * @param list<string> $languages
   *   All language codes currently present on the node.
   * @param string $sourceLangcode
   *   The node's default (source) language code.
   *
   * @return array
   *   Legacy MCP result.
   */
  protected function deleteTranslation(NodeInterface $node, string $langcode, array $languages, string $sourceLangcode): array {
    $nid = (int) $node->id();

    if (!in_array($langcode, $languages, TRUE)) {
      return [
        'success' => FALSE,
        'error' => sprintf(
          "Node %d has no '%s' translation. Existing language versions: %s.",
          $nid,
          $langcode,
          implode(', ', $languages),
        ),
      ];
    }

    if ($langcode === $sourceLangcode) {
      if (count($languages) > 1) {
        return [
          'success' => FALSE,
          'error' => sprintf(
            "'%s' is the source language of node %d and cannot be deleted while translations exist (%s)."
            . ' Delete the whole node with confirm_delete_all: true, or delete the other translations first.',
            $langcode,
            $nid,
            implode(', ', array_diff($languages, [$langcode])),
          ),
        ];
      }
      return [
        'success' => FALSE,
        'error' => sprintf(
          "'%s' is the only language version of node %d, so this equals deleting the whole node."
          . ' Pass confirm_delete_all: true (without language) to do that explicitly.',
          $langcode,
          $nid,
        ),
      ];
    }

    try {
      $title = $node->getTranslation($langcode)->getTitle();
      $node->removeTranslation($langcode);
      $node->setNewRevision(TRUE);
      $node->setRevisionLogMessage(sprintf('Removed %s translation via MCP Tools.', $langcode));
      $node->save();

      $remaining = array_values(array_diff($languages, [$langcode]));
      $this->auditLogger->logSuccess('delete_translation', 'node', (string) $nid, [
        'language' => $langcode,
        'title' => $title,
        'remaining_languages' => $remaining,
      ]);

      return [
        'success' => TRUE,
        'data' => [
          'nid' => $nid,
          'title' => $title,
          'language' => $langcode,
          'languages_deleted' => [$langcode],
          'remaining_languages' => $remaining,
          'message' => sprintf(
            "Deleted the '%s' translation of node %d ('%s'). Remaining language versions: %s."
            . ' Earlier revisions retain the removed translation.',
            $langcode,
            $nid,
            $title,
            implode(', ', $remaining),
          ),
        ],
      ];
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('delete_translation', 'node', (string) $nid, [
        'language' => $langcode,
        'error' => $e->getMessage(),
      ]);
      return ['success' => FALSE, 'error' => 'Failed to delete translation: ' . $e->getMessage()];
    }
  }

  /**
   * Publish or unpublish content.
   */
  public function setPublishStatus(int $nid, bool $publish, ?string $langcode = NULL): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }

    $node = LatestRevision::load($this->entityTypeManager, 'node', $nid);
    if ($node && ($denied = EntityAccess::denied($node, 'update')) !== NULL) {
      return $denied;
    }
    if (!$node) {
      return [
        'success' => FALSE,
        'error' => "Content with ID $nid not found."
          . " Use mcp_tools_search_content to find content by title or mcp_tools_get_recent_content to browse.",
      ];
    }
    // Content Moderation sets the status from the moderation state on save:
    // the tool said "published" and the node stayed a draft.
    if ($this->moderationInformation !== NULL && $this->moderationInformation->isModeratedEntity($node)) {
      return [
        'success' => FALSE,
        'error' => sprintf("Content %d is under the moderation workflow '%s': its state decides whether it is published. Use mcp_moderation_set_state with the state to go to (mcp_moderation_get_workflow lists them).", $nid, $this->moderationInformation->getWorkflowForEntity($node)?->id() ?? ''),
        'code' => 'MODERATED',
      ];
    }

    // Each language version of a node is published on its own. Without a
    // language this changes the source language, as it always did. It used
    // to say "unpublished" and no more, while the other languages stayed
    // public.
    $node = $node->getUntranslated();
    $languages = array_keys($node->getTranslationLanguages());
    $langcode = $langcode !== NULL && $langcode !== '' ? $langcode : $node->language()->getId();
    if (!in_array($langcode, $languages, TRUE)) {
      return [
        'success' => FALSE,
        'error' => sprintf("Node %d has no '%s' version. Its language versions: %s.", $nid, $langcode, implode(', ', $languages)),
      ];
    }
    $target = $node->getTranslation($langcode);
    // Node grants are per language: the version changed is checked.
    if ($langcode !== $node->language()->getId() && ($denied = EntityAccess::denied($target, 'update')) !== NULL) {
      return $denied;
    }
    $word = $publish ? 'published' : 'unpublished';

    $changed = $publish !== $target->isPublished();
    if ($changed && ($denied = EntityAccess::fieldsDenied($target, ['status'])) !== NULL) {
      return $denied;
    }
    if ($changed) {
      try {
        $publish ? $target->setPublished() : $target->setUnpublished();
        $target->setNewRevision(TRUE);
        $target->setRevisionLogMessage(($publish ? 'Published' : 'Unpublished') . ' via MCP Tools');
        $target->save();
        $this->auditLogger->logSuccess($publish ? 'publish_content' : 'unpublish_content', 'node', (string) $nid, count($languages) > 1 ? ['language' => $langcode] : []);
      }
      catch (\Exception $e) {
        $this->auditLogger->logFailure($publish ? 'publish_content' : 'unpublish_content', 'node', (string) $nid, ['error' => $e->getMessage()]);
        return ['success' => FALSE, 'error' => 'Failed to change publish status: ' . $e->getMessage()];
      }
    }

    $states = [];
    foreach ($languages as $code) {
      $states[$code] = $node->getTranslation($code)->isPublished() ? 'published' : 'unpublished';
    }
    $message = $changed ? "Content '" . $target->getTitle() . "' $word." : "Content was already $word.";
    if (count($languages) > 1) {
      $message = $changed
        ? sprintf("Content '%s' %s in '%s'%s.", $target->getTitle(), $word, $langcode, $target->isDefaultTranslation() ? ' (the source language)' : '')
        : sprintf("The '%s' version was already %s.", $langcode, $word);
      $others = array_keys(array_filter($states, static fn(string $state, string $code): bool => $code !== $langcode && $state !== $word, ARRAY_FILTER_USE_BOTH));
      if ($others !== []) {
        $message .= sprintf(' Other language versions are still %s: %s. Pass language to change one of them.', $publish ? 'unpublished' : 'published', implode(', ', $others));
      }
    }

    return [
      'success' => TRUE,
      'data' => [
        'nid' => $nid,
        'title' => $target->getTitle(),
        'status' => $word,
        'language' => $langcode,
        'languages' => $states,
        'message' => $message,
        'changed' => $changed,
      ],
    ];
  }

  /**
   * Normalize field value based on field type.
   */
  protected function normalizeFieldValue(string $fieldName, mixed $value, array $fieldDefinitions): mixed {
    if (!isset($fieldDefinitions[$fieldName])) {
      return $value;
    }
    return FieldValue::normalize($this->entityTypeManager, $fieldDefinitions[$fieldName], $value, $this->entityFieldManager);
  }

  /**
   * The fields a content type has besides the base ones, as a way on.
   *
   * @param \Drupal\Core\Field\FieldDefinitionInterface[] $fieldDefinitions
   *   The type's field definitions.
   */
  private function ownFields(array $fieldDefinitions): string {
    $own = array_keys(array_filter($fieldDefinitions, static fn($definition): bool => !$definition->getFieldStorageDefinition()->isBaseField()));
    return $own === []
      ? 'It has no fields of its own, only the base ones such as title and status.'
      : 'Its own fields: ' . implode(', ', $own) . '.';
  }

}
