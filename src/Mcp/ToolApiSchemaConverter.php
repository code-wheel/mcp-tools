<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Mcp;

use CodeWheel\McpSchemaBuilder\TypeMapper;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinitionInterface;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\MapInputDefinition;

/**
 * Converts Tool API definitions into MCP-compatible JSON Schemas and hints.
 */
class ToolApiSchemaConverter {

  /**
   * Persistent cache prefix for converted schemas.
   */
  private const CACHE_PREFIX = 'mcp_tools:schema:';

  /**
   * In-memory caches keyed by caller-provided IDs.
   *
   * @var array<string, array<string, mixed>>
   */
  private array $inputSchemaCache = [];

  /**
   * {@inheritdoc}
   *
   * @var array<string, array<string, mixed>>
   */
  private array $annotationCache = [];

  /**
   * Type mapper for converting data types to JSON Schema types.
   */
  private TypeMapper $typeMapper;

  /**
   * Constructs a new ToolApiSchemaConverter.
   *
   * @param \Drupal\Core\Cache\CacheBackendInterface|null $cache
   *   Optional persistent cache. When provided, converted schemas and
   *   annotations survive across requests keyed by plugin ID — the
   *   stateless HTTP transport otherwise reconverts every tool on every
   *   call. Entries live in a bin cleared by `drush cr`, which is when
   *   tool plugin definitions can change.
   */
  public function __construct(private readonly ?CacheBackendInterface $cache = NULL) {
    $this->typeMapper = new TypeMapper();
  }

  /**
   * Reads a converted value from the persistent cache, if available.
   *
   * @param string $kind
   *   The conversion kind ('input', 'output', or 'annotations').
   * @param string|null $cacheKey
   *   The per-tool cache key (plugin ID), or NULL to skip caching.
   *
   * @return array<string, mixed>|null
   *   The cached value, or NULL on miss.
   */
  private function cacheGet(string $kind, ?string $cacheKey): ?array {
    if ($this->cache === NULL || $cacheKey === NULL) {
      return NULL;
    }
    $item = $this->cache->get(self::CACHE_PREFIX . $kind . ':' . $cacheKey);
    return $item ? $item->data : NULL;
  }

  /**
   * Writes a converted value to the persistent cache, if available.
   *
   * @param string $kind
   *   The conversion kind ('input', 'output', or 'annotations').
   * @param string|null $cacheKey
   *   The per-tool cache key (plugin ID), or NULL to skip caching.
   * @param array<string, mixed> $data
   *   The value to cache.
   */
  private function cacheSet(string $kind, ?string $cacheKey, array $data): void {
    if ($this->cache === NULL || $cacheKey === NULL) {
      return;
    }
    $this->cache->set(self::CACHE_PREFIX . $kind . ':' . $cacheKey, $data, CacheBackendInterface::CACHE_PERMANENT, ['mcp_tools_schemas']);
  }

  /**
   * Builds an MCP inputSchema JSON Schema from a Tool API ToolDefinition.
   *
   * @param \Drupal\tool\Tool\ToolDefinition $definition
   *   The tool definition.
   * @param string|null $cacheKey
   *   Optional cache key (for example, a plugin ID).
   *
   * @return array<string, mixed>
   *   MCP-compatible JSON Schema.
   */
  public function toolDefinitionToInputSchema(ToolDefinition $definition, ?string $cacheKey = NULL): array {
    if ($cacheKey !== NULL && isset($this->inputSchemaCache[$cacheKey])) {
      return $this->inputSchemaCache[$cacheKey];
    }
    $cached = $this->cacheGet('input', $cacheKey);
    if ($cached !== NULL) {
      // stdClass properties survive the cache round-trip; the empty-object
      // placeholder must be restored for correct JSON encoding.
      if (($cached['properties'] ?? NULL) === []) {
        $cached['properties'] = new \stdClass();
      }
      return $this->inputSchemaCache[$cacheKey] = $cached;
    }

    $schema = $this->inputDefinitionsToSchema($definition->getInputDefinitions());

    if ($cacheKey !== NULL) {
      $this->inputSchemaCache[$cacheKey] = $schema;
      $this->cacheSet('input', $cacheKey, $schema);
    }

    return $schema;
  }

  /**
   * Whether a tool reaches outside the site, as far as we can say.
   *
   * MCP Tools' own tools work on the site alone, but for the ones that say
   * they reach out (MCP_OPEN_WORLD: fetching a remote file). Every tool was
   * called closed, also that one, and also the tools of other modules, of
   * which nothing is known: those get no hint, which a client reads as
   * "may reach out" (the default of the spec).
   */
  private static function openWorld(ToolDefinition $definition): ?bool {
    if (!str_starts_with((string) $definition->getProvider(), 'mcp_tools')) {
      return NULL;
    }
    // The constant is the tool's own (protected): read past its visibility.
    // Asked for first: PHP 8.5 deprecates getConstant() of a constant the
    // class does not have, and most tools do not have this one.
    $class = $definition->getClass();
    if (!is_string($class) || !class_exists($class)) {
      return FALSE;
    }
    $reflection = new \ReflectionClass($class);
    return $reflection->hasConstant('MCP_OPEN_WORLD') && $reflection->getConstant('MCP_OPEN_WORLD') === TRUE;
  }

  /**
   * Derives MCP ToolAnnotations hint values from a ToolDefinition.
   *
   * @return array<string, mixed>
   *   Keys correspond to Mcp\Schema\ToolAnnotations fields.
   */
  public function toolDefinitionToAnnotations(ToolDefinition $definition, ?string $cacheKey = NULL): array {
    if ($cacheKey !== NULL && isset($this->annotationCache[$cacheKey])) {
      return $this->annotationCache[$cacheKey];
    }
    $cached = $this->cacheGet('annotations', $cacheKey);
    if ($cached !== NULL) {
      return $this->annotationCache[$cacheKey] = $cached;
    }

    $operation = $definition->getOperation() ?? ToolOperation::Transform;
    // Read, explain and transform change nothing: that is what Tool API
    // means by them (ToolOperation::isModifying()). A tool that says of
    // itself that it is destructive is not called read-only, whatever
    // operation it names.
    $readOnly = !$operation->isModifying() && $definition->get('destructive') !== TRUE;

    // Idempotent hint: a tool that changes nothing can be repeated.
    // Write/Trigger operations are conservatively marked as not idempotent
    // since creates/triggers may have different effects on repeated calls.
    // This could be refined per-tool in the future.
    $idempotent = $readOnly ? TRUE : NULL;

    $annotations = [
      'title' => (string) $definition->getLabel(),
      'readOnlyHint' => $readOnly,
      // For a tool that modifies, say yes or no. Without the hint a client
      // takes it for destructive, also when the tool said it is not.
      'destructiveHint' => $readOnly ? NULL : $definition->isDestructive(),
      'idempotentHint' => $idempotent,
      'openWorldHint' => self::openWorld($definition),
    ];

    if ($cacheKey !== NULL) {
      $this->annotationCache[$cacheKey] = $annotations;
      $this->cacheSet('annotations', $cacheKey, $annotations);
    }

    return $annotations;
  }

  /**
   * Converts Tool API input definitions to an MCP JSON schema object.
   *
   * @param array<string, \Drupal\tool\TypedData\InputDefinitionInterface> $input_definitions
   *   Input definitions keyed by name.
   *
   * @return array<string, mixed>
   *   JSON schema.
   */
  private function inputDefinitionsToSchema(array $input_definitions): array {
    $properties = [];
    $required = [];

    foreach ($input_definitions as $name => $input_definition) {
      $properties[$name] = $this->inputDefinitionToSchema($input_definition);
      if ($input_definition->isRequired()) {
        $required[] = $name;
      }
    }

    $schema = [
      'type' => 'object',
      // MCP clients expect JSON Schema "properties" to be an object. In PHP,
      // an empty array would JSON-encode to `[]`, so use an empty object.
      'properties' => !empty($properties) ? $properties : new \stdClass(),
      // Unknown parameters must fail loudly. Without this, an unrecognized
      // key passes validation, is dropped before reaching the plugin, and a
      // call like delete {nid, language} silently falls through to the
      // destructive full-node default.
      'additionalProperties' => FALSE,
    ];

    if (!empty($required)) {
      $schema['required'] = $required;
    }

    return $schema;
  }

  /**
   * Converts an InputDefinition into a JSON schema property.
   *
   * @return array<string, mixed>
   *   JSON schema for the property.
   */
  private function inputDefinitionToSchema(InputDefinitionInterface $definition): array {
    $dataType = $definition->getDataType();

    // Use TypeMapper to convert the data type to JSON Schema type.
    $jsonType = $this->typeMapper->mapType($dataType);
    $format = $this->typeMapper->getFormat($dataType);

    $schema = ['type' => $jsonType];

    // Add format hint if available (e.g., email, uri, date-time).
    if ($format !== NULL) {
      $schema['format'] = $format;
    }

    // An entity is given as the handle a tool that returns one gave for it
    // (ToolApiCallToolHandler turns it back into the entity). It said "an
    // ID or a handle token", and the server took neither.
    if (str_starts_with($dataType, 'entity:') || $dataType === 'entity') {
      $schema['description'] = 'Pass the handle (a text that starts with "handle:") that a tool which returns an entity gave for it.';
    }

    // Add description if available.
    $description = $definition->getDescription();
    if ($description) {
      $existing = $schema['description'] ?? '';
      $schema['description'] = $existing ? $existing . ' ' . (string) $description : (string) $description;
    }

    // Provide best-effort list and map schemas when possible.
    if ($definition instanceof ListInputDefinition || $dataType === 'list' || self::isMultiple($definition)) {
      $schema['type'] = 'array';
      $schema['items'] = new \stdClass();
      if ($definition instanceof ListInputDefinition) {
        // getItemDefinition() is on the list definition itself in every
        // Tool API version we support (1.0.0-beta12 and later).
        $itemDefinition = $definition->getItemDefinition();
        if ($itemDefinition instanceof InputDefinitionInterface) {
          $schema['items'] = $this->inputDefinitionToSchema($itemDefinition);
        }
      }
    }
    elseif ($definition instanceof MapInputDefinition || $dataType === 'map') {
      $schema['type'] = 'object';
    }

    // Add constraints as additional schema properties.
    $constraints = $definition->getConstraints();
    foreach ($constraints as $constraintName => $constraintConfig) {
      match ($constraintName) {
        'Length' => $this->addLengthConstraints($schema, $constraintConfig),
        'Range' => $this->addRangeConstraints($schema, $constraintConfig),
        'Regex' => $this->addRegexConstraint($schema, $constraintConfig),
        'AllowedValues' => $this->addEnumConstraint($schema, $constraintConfig),
        default => NULL,
      };
    }

    return $schema;
  }

  /**
   * Adds length constraints to schema.
   *
   * @param array<string, mixed> $schema
   *   The schema array to modify.
   * @param array|object $constraint
   *   The constraint configuration.
   */
  private function addLengthConstraints(array &$schema, array|object $constraint): void {
    $min = is_array($constraint) ? ($constraint['min'] ?? NULL) : ($constraint->min ?? NULL);
    $max = is_array($constraint) ? ($constraint['max'] ?? NULL) : ($constraint->max ?? NULL);

    if ($min !== NULL) {
      $schema['minLength'] = $min;
    }
    if ($max !== NULL) {
      $schema['maxLength'] = $max;
    }
  }

  /**
   * Adds range constraints to schema.
   *
   * @param array<string, mixed> $schema
   *   The schema array to modify.
   * @param array|object $constraint
   *   The constraint configuration.
   */
  private function addRangeConstraints(array &$schema, array|object $constraint): void {
    $min = is_array($constraint) ? ($constraint['min'] ?? NULL) : ($constraint->min ?? NULL);
    $max = is_array($constraint) ? ($constraint['max'] ?? NULL) : ($constraint->max ?? NULL);

    if ($min !== NULL) {
      $schema['minimum'] = $min;
    }
    if ($max !== NULL) {
      $schema['maximum'] = $max;
    }
  }

  /**
   * Adds regex pattern constraint to schema.
   *
   * @param array<string, mixed> $schema
   *   The schema array to modify.
   * @param array|object $constraint
   *   The constraint configuration.
   */
  private function addRegexConstraint(array &$schema, array|object $constraint): void {
    $pattern = is_array($constraint) ? ($constraint['pattern'] ?? NULL) : ($constraint->pattern ?? NULL);
    // With match FALSE the value must not match: JSON Schema's pattern says
    // the opposite, so the constraint alone checks it.
    $match = is_array($constraint) ? ($constraint['match'] ?? TRUE) : ($constraint->match ?? TRUE);
    if ($pattern === NULL || !$match) {
      return;
    }
    // A Symfony pattern has delimiters, a JSON Schema pattern has none: with
    // them, every value was refused. A flag or another delimiter is left
    // out of the schema, and the constraint alone checks the value.
    $open = substr((string) $pattern, 0, 1);
    $close = strtr($open, '([{<', ')]}>');
    if (preg_match('/^[^a-z0-9\\\\\s]$/i', $open) && preg_match('/' . preg_quote($close, '/') . '[a-z]*$/i', substr((string) $pattern, 1), $end)) {
      if ($open !== '/' || $end[0] !== '/') {
        return;
      }
      $pattern = substr((string) $pattern, 1, -1);
    }
    $schema['pattern'] = $pattern;
  }

  /**
   * Adds enum constraint to schema.
   *
   * @param array<string, mixed> $schema
   *   The schema array to modify.
   * @param array|object $constraint
   *   The constraint configuration.
   */
  private function addEnumConstraint(array &$schema, array|object $constraint): void {
    $choices = is_array($constraint) ? ($constraint['choices'] ?? NULL) : ($constraint->choices ?? NULL);
    if (is_array($choices) && !empty($choices)) {
      $schema['enum'] = array_values($choices);
    }
  }

  /**
   * Converts a tool's output definitions to an MCP outputSchema.
   *
   * Describes what the handler actually returns: the structured envelope
   * {success, message, data}, with the tool's typed outputs nested under
   * "data". Every data property is nullable — conditional outputs are
   * backfilled with NULL when a result does not populate them.
   *
   * @param \Drupal\tool\Tool\ToolDefinition $definition
   *   The tool definition.
   * @param string|null $cacheKey
   *   Optional per-tool cache key (plugin ID) for persistent caching.
   *
   * @return array|null
   *   A JSON Schema array, or NULL when the tool declares no outputs.
   */
  public function toolDefinitionToOutputSchema(ToolDefinition $definition, ?string $cacheKey = NULL): ?array {
    $cached = $this->cacheGet('output', $cacheKey);
    if ($cached !== NULL) {
      return $cached['schema'] ?? NULL;
    }

    $outputDefinitions = $definition->getOutputDefinitions();
    if (empty($outputDefinitions)) {
      // Cache the "no output schema" verdict too — it is a per-tool constant.
      $this->cacheSet('output', $cacheKey, ['schema' => NULL]);
      return NULL;
    }

    $typeMap = [
      'string' => 'string',
      'integer' => 'integer',
      'float' => 'number',
      'boolean' => 'boolean',
      'timestamp' => 'integer',
      'email' => 'string',
      'uri' => 'string',
      'list' => 'array',
      'map' => 'object',
    ];

    $properties = [];
    foreach ($outputDefinitions as $name => $outputDefinition) {
      $property = [];
      $dataType = method_exists($outputDefinition, 'getDataType')
        ? (string) $outputDefinition->getDataType()
        : '';
      if (isset($typeMap[$dataType])) {
        $property['type'] = [$typeMap[$dataType], 'null'];
      }

      $label = method_exists($outputDefinition, 'getLabel') ? $outputDefinition->getLabel() : NULL;
      $description = method_exists($outputDefinition, 'getDescription') ? $outputDefinition->getDescription() : NULL;
      $text = (string) ($description ?? $label ?? '');
      if ($text !== '') {
        $property['description'] = $text;
      }

      $properties[$name] = $property === [] ? new \stdClass() : $property;
    }

    $schema = [
      'type' => 'object',
      'properties' => [
        'success' => ['type' => 'boolean'],
        'message' => ['type' => 'string'],
        'data' => [
          // Successful results carry an object; failures serialize an empty
          // data array.
          'type' => ['object', 'array'],
          'properties' => $properties,
        ],
      ],
      'required' => ['success', 'message'],
    ];
    $this->cacheSet('output', $cacheKey, ['schema' => $schema]);
    return $schema;
  }

  /**
   * Whether an input definition says it takes several values.
   *
   * Tool API 1.0.0-beta12 has isMultiple() on its input definitions; its
   * 1.0.x branch took it away (2026-12, lists are list definitions there),
   * and calling it there is a fatal error.
   */
  public static function isMultiple(object $definition): bool {
    return method_exists($definition, 'isMultiple') && $definition->isMultiple();
  }

}
