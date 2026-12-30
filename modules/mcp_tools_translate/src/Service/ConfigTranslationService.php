<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_translate\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\TypedData\TraversableTypedDataInterface;
use Drupal\Core\TypedData\TypedDataInterface;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\TextFormatUse;

/**
 * The text in configuration, in another language.
 *
 * The site name, a menu's title, a content type's and a field's label are
 * configuration. Drupal keeps their text of another language beside the
 * configuration, which itself does not change (Configuration Translation).
 * What counts as text is what the configuration's schema calls
 * translatable: a label or a text, not a path, an address or a setting.
 */
class ConfigTranslationService {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected TypedConfigManagerInterface $typedConfig,
    protected LanguageManagerInterface $languageManager,
    protected ModuleHandlerInterface $moduleHandler,
    protected AccountInterface $currentUser,
    protected AccessManager $accessManager,
    protected AuditLogger $auditLogger,
  ) {}

  /**
   * The translatable text of one configuration, and one language's.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function getStrings(string $name, ?string $langcode = NULL): array {
    // Drupal shows these texts only to whom may translate them.
    if (($refusal = $this->gate()) !== NULL) {
      return $refusal;
    }
    $source = $this->source($name);
    if (isset($source['error'])) {
      return $source;
    }
    $override = NULL;
    if ($langcode !== NULL && $langcode !== '') {
      if (($refusal = $this->language($langcode, $source['langcode'], $name)) !== NULL) {
        return $refusal;
      }
      $override = $this->languageManager->getLanguageConfigOverride($langcode, $name);
    }
    $strings = [];
    foreach ($source['strings'] as $key => $text) {
      $strings[$key] = ['source' => $text] + ($override !== NULL ? ['translation' => $override->get($key)] : []);
    }
    return [
      'success' => TRUE,
      'data' => [
        'name' => $name,
        'source_language' => $source['langcode'],
        'language' => $langcode,
        'strings' => $strings,
        'message' => sprintf("%d texts in %s (written in '%s'). Translate with mcp_translate_config: values by key.", count($strings), $name, $source['langcode']),
      ],
    ];
  }

  /**
   * Sets the text of one language for keys of one configuration.
   *
   * @param string $name
   *   The configuration name.
   * @param string $langcode
   *   The language.
   * @param array<string, mixed> $values
   *   Text by key; an empty text takes that key's translation back.
   *
   * @return array
   *   Legacy MCP result.
   */
  public function translate(string $name, string $langcode, array $values): array {
    if (!$this->accessManager->canWrite()) {
      return $this->accessManager->getWriteAccessDenied();
    }
    if (($refusal = $this->gate()) !== NULL) {
      return $refusal;
    }
    $source = $this->source($name);
    if (isset($source['error'])) {
      return $source;
    }
    if (($refusal = $this->language($langcode, $source['langcode'], $name)) !== NULL) {
      return $refusal;
    }
    if ($values === []) {
      return [
        'success' => FALSE,
        'error' => 'values is empty: give the translated texts by key. mcp_translate_get_config lists the keys.',
      ];
    }
    $unknown = array_diff(array_map('strval', array_keys($values)), array_keys($source['strings']));
    if ($unknown !== []) {
      return [
        'success' => FALSE,
        'error' => sprintf('%s has no text under %s. Its texts: %s. Nothing was saved.', $name, implode(', ', $unknown), implode(', ', array_keys($source['strings'])) ?: 'none'),
      ];
    }
    foreach ($values as $key => $value) {
      if (!is_scalar($value) && $value !== NULL) {
        return ['success' => FALSE, 'error' => "The text for $key is not a text. Nothing was saved."];
      }
    }

    // A text in a format this user may not use is locked on Drupal's form,
    // to clear as well as to change (audit before 1.0.0).
    foreach (array_intersect_key($source['formats'], $values) as $key => $format) {
      if (TextFormatUse::refused($format)) {
        return [
          'success' => FALSE,
          'error' => "$key is a text in the text format '$format', which this user may not use. Nothing was saved.",
          'code' => 'ACCESS_DENIED',
        ];
      }
    }

    $override = $this->languageManager->getLanguageConfigOverride($langcode, $name);
    $set = $cleared = [];
    foreach ($values as $key => $value) {
      $key = (string) $key;
      // The words with their format, as Drupal keeps them: alone they were
      // shown in whatever format the original has later.
      $format = $source['formats'][$key] ?? NULL;
      $formatKey = $format === NULL ? NULL : substr($key, 0, (int) strrpos($key, '.')) . '.format';
      if ((string) $value === '') {
        $override->clear($key);
        $formatKey === NULL || $override->clear($formatKey);
        $cleared[] = $key;
      }
      else {
        $override->set($key, (string) $value);
        $formatKey === NULL || $override->set($formatKey, $format);
        $set[] = $key;
      }
    }
    try {
      // With nothing left in it the translation is gone, not kept empty.
      self::isEmpty($override->get()) ? $override->delete() : $override->save();
    }
    catch (\Exception $e) {
      $this->auditLogger->logFailure('translate_config', 'config', $name, [
        'language' => $langcode,
        'error' => $e->getMessage(),
      ]);
      return ['success' => FALSE, 'error' => 'The translation was not saved: ' . $e->getMessage()];
    }
    $this->auditLogger->logSuccess('translate_config', 'config', $name, [
      'language' => $langcode,
      'set' => $set,
      'cleared' => $cleared,
    ]);
    $said = [];
    if ($set !== []) {
      $said[] = count($set) . ' set (' . implode(', ', $set) . ')';
    }
    if ($cleared !== []) {
      $said[] = count($cleared) . ' taken back (' . implode(', ', $cleared) . ')';
    }
    return [
      'success' => TRUE,
      'data' => [
        'name' => $name,
        'language' => $langcode,
        'set' => $set,
        'cleared' => $cleared,
        'message' => "The '$langcode' texts of $name: " . implode(', ', $said) . '. The configuration itself is as it was.',
      ],
    ];
  }

  /**
   * Drupal's own gate for these texts: the module, and its permission.
   *
   * @return array|null
   *   A refusal, or NULL to go on.
   */
  private function gate(): ?array {
    if (!$this->moduleHandler->moduleExists('config_translation')) {
      return [
        'success' => FALSE,
        'error' => 'Translating configuration needs the core module Configuration Translation (config_translation), which is not enabled. A person enables it under Extend.',
      ];
    }
    if (!$this->currentUser->hasPermission('translate configuration')) {
      return [
        'success' => FALSE,
        'error' => 'Access denied: the texts of configuration and their translations need the permission "translate configuration".',
        'code' => 'ACCESS_DENIED',
      ];
    }
    return NULL;
  }

  /**
   * The configuration's own text by key, and the language it is written in.
   *
   * @return array
   *   ['langcode' => ..., 'strings' => [key => text], 'formats' => [key =>
   *   text format]], or a refusal. Formats has the keys that have one.
   */
  private function source(string $name): array {
    $config = $this->configFactory->getEditable($name);
    if ($name === '' || $config->isNew()) {
      return [
        'success' => FALSE,
        'error' => "There is no configuration '$name'. mcp_tools_list_config lists the names, by prefix.",
      ];
    }
    if (!$this->typedConfig->hasConfigSchema($name)) {
      return ['success' => FALSE, 'error' => "$name has no schema, so nothing in it is known to be text."];
    }
    // The stored data: without what settings.php or a language lays over it.
    $data = $config->getRawData();
    $formats = [];
    $strings = self::strings($this->typedConfig->createFromNameAndData($name, $data), $formats);
    return [
      'langcode' => (string) ($data['langcode'] ?? $this->languageManager->getDefaultLanguage()->getId()),
      'strings' => $strings,
      'formats' => $formats,
    ];
  }

  /**
   * A refusal when the language cannot hold a translation of this config.
   */
  private function language(string $langcode, string $sourceLangcode, string $name): ?array {
    if (!$this->languageManager instanceof ConfigurableLanguageManagerInterface || $this->languageManager->getLanguage($langcode) === NULL) {
      return [
        'success' => FALSE,
        'error' => "The site has no language '$langcode'. Its languages: " . implode(', ', array_keys($this->languageManager->getLanguages())) . '.',
      ];
    }
    if ($langcode === $sourceLangcode) {
      return [
        'success' => FALSE,
        'error' => "$name is written in '$langcode': that is its own text, not a translation. Change it with the tool that changes that configuration.",
      ];
    }
    return NULL;
  }

  /**
   * The elements the schema calls translatable, by dotted key.
   *
   * @param \Drupal\Core\TypedData\TypedDataInterface $element
   *   The configuration, or a part of it.
   * @param array<string, string> $formats
   *   Gets the text format of each text that has one, by the text's key.
   * @param string $prefix
   *   The key of the part.
   *
   * @return array<string, string>
   *   Text by key.
   */
  private static function strings(TypedDataInterface $element, array &$formats, string $prefix = ''): array {
    $found = [];
    if ($element instanceof TraversableTypedDataInterface) {
      foreach ($element as $key => $property) {
        $found += self::strings($property, $formats, $prefix === '' ? (string) $key : "$prefix.$key");
      }
      // A text with its text format: the schema calls the two translatable
      // together.
      $values = $element->getValue();
      if (!empty($element->getDataDefinition()['translatable']) && is_array($values) && is_string($values['format'] ?? NULL) && isset($found["$prefix.value"])) {
        $formats["$prefix.value"] = $values['format'];
      }
      return $found;
    }
    $value = $element->getValue();
    if (!empty($element->getDataDefinition()['translatable']) && is_string($value) && $value !== '') {
      $found[$prefix] = $value;
    }
    return $found;
  }

  /**
   * Whether nothing but empty arrays is left.
   */
  private static function isEmpty(mixed $data): bool {
    if (!is_array($data)) {
      return $data === NULL || $data === '';
    }
    foreach ($data as $value) {
      if (!self::isEmpty($value)) {
        return FALSE;
      }
    }
    return TRUE;
  }

}
