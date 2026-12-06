<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_translate\Service;

use Drupal\content_translation\ContentTranslationManagerInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionLogInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\EntityAccess;
use Drupal\mcp_tools\Service\FieldValue;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\mcp_tools\Service\TextLoss;
use Drupal\mcp_tools\Service\WaitingState;

/**
 * A language version of a term, a menu link, a media item and the like.
 *
 * The translate tools knew nodes and their paragraphs. A site in two
 * languages has its terms and its menu in two languages too. This is the
 * plain case for every other content entity that Drupal can translate:
 * its translatable fields, one language at a time. Nodes keep their own
 * tools, which also know paragraphs.
 */
class EntityTranslationService {

  /**
   * Entity types with a tool of their own, or that are nobody's to translate.
   */
  private const NOT_HERE = [
    'node' => 'Content has its own tools: mcp_get_translatable_content and mcp_translate_content.',
    'paragraph' => 'A paragraph is translated with the content it belongs to: mcp_translate_content.',
    'user' => 'Accounts are not translated with this tool.',
    'content_moderation_state' => 'That is Content Moderation\'s own record.',
    'mcp_tool_call' => 'That is the record of a tool call.',
  ];

  /**
   * Fields that are a translation's bookkeeping, not its text.
   */
  private const BOOKKEEPING = [
    'langcode', 'default_langcode', 'revision_translation_affected', 'revision_default', 'changed',
    'content_translation_source', 'content_translation_outdated', 'content_translation_uid',
    'content_translation_status', 'content_translation_created', 'content_translation_changed', 'moderation_state',
  ];

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected EntityFieldManagerInterface $entityFieldManager,
    protected LanguageManagerInterface $languageManager,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
    protected ContentTranslationAccess $translationAccess,
    protected ?ContentTranslationManagerInterface $translationManager = NULL,
    protected ?object $moderationInformation = NULL,
  ) {}

  /**
   * The translatable fields of an entity, in the source and one language.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function getTranslatable(string $entityType, int $id, ?string $langcode = NULL): array {
    $entity = $this->entity($entityType, $id);
    if (is_array($entity)) {
      return $entity;
    }
    if (($denied = EntityAccess::denied($entity, 'view')) !== NULL) {
      return $denied;
    }
    $translation = NULL;
    if ($langcode !== NULL && $langcode !== '') {
      $newest = LatestRevision::load($this->entityTypeManager, $entityType, $id, $langcode);
      $translation = $newest instanceof ContentEntityInterface && $newest->language()->getId() === $langcode ? $newest : NULL;
    }
    // The language shown is asked too: view access was asked of the source
    // language alone, and an unpublished translation, or its draft, was
    // shown (audit of 1.0.0-beta43). One who may edit it sees it.
    if ($translation !== NULL) {
      $op = $translation->isDefaultRevision() ? 'view' : 'view revision';
      if (($denied = EntityAccess::denied($translation, $op)) !== NULL && EntityAccess::denied($translation, 'update') !== NULL) {
        return $denied;
      }
    }
    $fields = [];
    foreach ($this->translatableFields($entity) as $name => $definition) {
      if ($entity->get($name)->isEmpty() && ($translation === NULL || $translation->get($name)->isEmpty())) {
        continue;
      }
      // A field the user may not see on the site is not shown here.
      if (EntityAccess::applies() && !$entity->get($name)->access('view')) {
        continue;
      }
      $fields[$name] = [
        'label' => (string) $definition->getLabel(),
        'type' => $definition->getType(),
        'source' => self::shown($entity->get($name)->getValue()),
      ];
      if ($langcode !== NULL && $langcode !== '') {
        $fields[$name]['translation'] = $translation === NULL ? NULL : self::shown($translation->get($name)->getValue());
      }
    }
    $enabled = $this->translationManager === NULL || $this->translationManager->isEnabled($entityType, $entity->bundle());
    return [
      'success' => TRUE,
      'data' => [
        'entity_type' => $entityType,
        'id' => $id,
        'label' => (string) $entity->label(),
        'bundle' => $entity->bundle(),
        'source_language' => $entity->language()->getId(),
        'languages' => array_keys($entity->getTranslationLanguages()),
        'translation_enabled' => $enabled,
        'fields' => $fields,
        'message' => sprintf("%d translatable fields of the %s '%s'. Translate with mcp_translate_entity: values by field name.", count($fields), $entityType, $entity->label())
          . ($enabled ? '' : ' Translation is not enabled for this ' . $entity->bundle() . ': ' . self::whereToEnable()),
      ],
    ];
  }

  /**
   * Creates or updates one language version.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function translateEntity(string $entityType, int $id, string $langcode, array $values): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }
    $entity = $this->entity($entityType, $id);
    if (is_array($entity)) {
      return $entity;
    }
    $what = "$entityType $id";
    if ($this->translationManager !== NULL && !$this->translationManager->isEnabled($entityType, $entity->bundle())) {
      return [
        'success' => FALSE,
        'error' => sprintf("The %s '%s' is not enabled for translation, so the %s was not translated. %s", $entity->getEntityType()->getBundleLabel() ?: 'bundle', $entity->bundle(), $what, self::whereToEnable()),
      ];
    }
    if ($this->languageManager->getLanguage($langcode) === NULL) {
      return [
        'success' => FALSE,
        'error' => "The site has no language '$langcode'. Its languages: " . implode(', ', array_keys($this->languageManager->getLanguages())) . '.',
      ];
    }
    if ($langcode === $entity->language()->getId()) {
      return [
        'success' => FALSE,
        'error' => "'$langcode' is the source language of the $what: change it with the tool that updates it, not with a translation.",
      ];
    }
    if ($values === []) {
      return [
        'success' => FALSE,
        'error' => 'values is empty: give the translated fields by name. mcp_translate_get_entity lists them.',
      ];
    }
    $definitions = $this->translatableFields($entity);
    $given = [];
    foreach ($values as $name => $value) {
      $field = isset($definitions[$name]) ? (string) $name : (isset($definitions['field_' . $name]) ? 'field_' . $name : NULL);
      if ($field === NULL) {
        return [
          'success' => FALSE,
          'error' => "'$name' is not a translatable field of the $what. Its translatable fields: " . implode(', ', array_keys($definitions)) . '. Nothing was saved.',
        ];
      }
      $given[$field] = $value;
    }

    $newest = LatestRevision::load($this->entityTypeManager, $entityType, $id, $langcode);
    $created = !($newest instanceof ContentEntityInterface && $newest->language()->getId() === $langcode);
    // Who may translate, and then field by field: a field this user may
    // not edit on the site is not set through a translation either.
    $denied = $this->translationAccess->checkTranslateAccess($entity, $created ? 'create' : 'update') ?? EntityAccess::fieldsDenied($entity, array_keys($given));
    if ($denied !== NULL) {
      return $denied;
    }
    try {
      if ($created) {
        // As Drupal's own form: the new version starts from the source.
        $translation = $entity->addTranslation($langcode, $entity->toArray());
        // On moderated content it waits, as a new translation of a node.
        $waiting = WaitingState::of($this->moderationInformation, $translation);
        if ($waiting !== NULL) {
          $translation->set('moderation_state', $waiting);
        }
      }
      else {
        $translation = LatestRevision::forEdit($this->entityTypeManager, $entityType, $id, $langcode);
        $waiting = NULL;
      }
      foreach ($given as $field => $value) {
        $translation->set($field, FieldValue::normalize($this->entityTypeManager, $definitions[$field], $value));
      }
      if (!$created && $translation instanceof RevisionLogInterface && $translation->isNewRevision()) {
        $translation->setRevisionLogMessage("Translation ($langcode) updated via MCP Tools");
      }
      $translation->save();
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('translate_entity', $entityType, (string) $id, [
        'language' => $langcode,
        'error' => $e->getMessage(),
      ]);
      return ['success' => FALSE, 'error' => 'The translation was not saved: ' . $e->getMessage()];
    }
    $this->auditLogger->logSuccess('translate_entity', $entityType, (string) $id, [
      'language' => $langcode,
      'fields' => array_keys($given),
      'created' => $created,
    ]);

    $languageName = $this->languageManager->getLanguage($langcode)->getName();
    $message = ($created ? "$languageName version of the $what made" : "$languageName version of the $what updated") . ": '" . $translation->label() . "'.";
    if ($waiting !== NULL) {
      $message .= " It waits in the state '$waiting' and is not live.";
    }
    if (($notice = TextLoss::notice($translation, $given)) !== '') {
      $message .= ' ' . $notice;
    }
    return [
      'success' => TRUE,
      'data' => [
        'entity_type' => $entityType,
        'id' => $id,
        'language' => $langcode,
        'label' => (string) $translation->label(),
        'created' => $created,
        'fields_updated' => array_keys($given),
        'languages' => array_keys($translation->getTranslationLanguages()),
        'message' => $message,
      ],
    ];
  }

  /**
   * The entity in its source language, or why it is not for this tool.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|array
   *   The entity, or a refusal.
   */
  private function entity(string $entityType, int $id): ContentEntityInterface|array {
    if (isset(self::NOT_HERE[$entityType])) {
      return ['success' => FALSE, 'error' => self::NOT_HERE[$entityType]];
    }
    $definition = $this->entityTypeManager->getDefinition($entityType, FALSE);
    if ($definition === NULL || !$definition->entityClassImplements(ContentEntityInterface::class)) {
      return [
        'success' => FALSE,
        'error' => "'$entityType' is not a content entity type of this site. Such as: taxonomy_term, menu_link_content, media, block_content.",
      ];
    }
    if (!$definition->isTranslatable()) {
      return ['success' => FALSE, 'error' => "A $entityType has no language versions."];
    }
    $entity = $this->entityTypeManager->getStorage($entityType)->load($id);
    if (!$entity instanceof ContentEntityInterface) {
      return ['success' => FALSE, 'error' => "There is no $entityType with the ID $id."];
    }
    return $entity->getUntranslated();
  }

  /**
   * The fields of the entity that hold text of one language.
   *
   * @return \Drupal\Core\Field\FieldDefinitionInterface[]
   *   Field definitions by name.
   */
  private function translatableFields(ContentEntityInterface $entity): array {
    $keys = $entity->getEntityType()->getKeys();
    $own = [$keys['id'] ?? NULL, $keys['uuid'] ?? NULL, $keys['revision'] ?? NULL, $keys['bundle'] ?? NULL];
    $never = array_merge(self::BOOKKEEPING, array_filter($own));
    $fields = [];
    foreach ($this->entityFieldManager->getFieldDefinitions($entity->getEntityTypeId(), $entity->bundle()) as $name => $definition) {
      if ($definition->isTranslatable() && !$definition->isComputed() && !$definition->isReadOnly() && !in_array($name, $never, TRUE)
        && !str_starts_with($name, 'revision_')) {
        $fields[$name] = $definition;
      }
    }
    return $fields;
  }

  /**
   * Where a person turns translation on.
   */
  private static function whereToEnable(): string {
    return 'A person enables it under Configuration, Content language and translation (/admin/config/regional/content-language).';
  }

  /**
   * A field value as a reader takes it in: one plain value where it is one.
   */
  private static function shown(array $value): mixed {
    if (count($value) === 1 && is_array($value[0])) {
      $text = array_flip(['value', 'format', 'summary']);
      if (array_key_exists('value', $value[0]) && array_diff_key($value[0], $text) === []) {
        return $value[0]['value'];
      }
      if (count($value[0]) === 1) {
        return reset($value[0]);
      }
      return $value[0];
    }
    return $value;
  }

}
