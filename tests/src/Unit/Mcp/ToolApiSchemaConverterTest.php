<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Mcp;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\mcp_tools_remote_media\Plugin\tool\Tool\FetchRemoteImage;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Plugin\tool\Tool\GetRoles;
use Drupal\Tests\UnitTestCase;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\InputDefinitionInterface;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\OutputDefinition;

#[CoversClass(ToolApiSchemaConverter::class)]
#[Group('mcp_tools')]
final class ToolApiSchemaConverterTest extends UnitTestCase {

  /**
   * A tool of MCP Tools without MCP_OPEN_WORLD is closed, and asking is quiet.
   *
   * PHP 8.5 deprecates ReflectionClass::getConstant() for a constant the
   * class does not have, and Drupal logs each deprecation: one for every
   * such tool, in every tool list (the Drupal 12 trial, 2026-12-13).
   */
  public function testAToolWithoutTheConstantIsClosedWithoutADeprecation(): void {
    $definition = new ToolDefinition([
      'id' => 'mcp_get_roles',
      'provider' => 'mcp_tools',
      'class' => GetRoles::class,
      'label' => $this->markup('Roles'),
      'description' => $this->markup('Roles'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
    ]);
    $deprecations = [];
    set_error_handler(static function (int $level, string $message) use (&$deprecations): bool {
      $deprecations[] = $message;
      return TRUE;
    }, E_DEPRECATED);
    try {
      $open = (new ToolApiSchemaConverter())->toolDefinitionToAnnotations($definition)['openWorldHint'];
    }
    finally {
      restore_error_handler();
    }
    $this->assertFalse($open);
    $this->assertSame([], $deprecations);
  }

  public function testToolDefinitionToAnnotationsReadOnlyHintIsDerived(): void {
    $converter = new ToolApiSchemaConverter();

    $read = new ToolDefinition([
      'id' => 'mcp_tools:test',
      'provider' => 'mcp_tools',
      'label' => $this->markup('Read Tool'),
      'description' => $this->markup('Read tool'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
    ]);

    $readAnnotations = $converter->toolDefinitionToAnnotations($read);
    $this->assertSame('Read Tool', $readAnnotations['title']);
    $this->assertTrue($readAnnotations['readOnlyHint']);
    $this->assertFalse($readAnnotations['openWorldHint']);
    $this->assertNull($readAnnotations['destructiveHint']);

    // A tool that fetches from outside says so; of another module's tool
    // nothing is known, so nothing is claimed.
    $fetch = new ToolDefinition([
      'id' => 'mcp_fetch_remote_image',
      'provider' => 'mcp_tools_remote_media',
      'class' => FetchRemoteImage::class,
      'label' => $this->markup('Fetch'),
      'description' => $this->markup('Fetch'),
      'operation' => ToolOperation::Write,
      'destructive' => FALSE,
    ]);
    $this->assertTrue($converter->toolDefinitionToAnnotations($fetch)['openWorldHint'], 'A tool that fetches a remote file is called closed.');
    $foreign = new ToolDefinition([
      'id' => 'other:tool',
      'provider' => 'other_module',
      'label' => $this->markup('Other'),
      'description' => $this->markup('Other'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
    ]);
    $this->assertNull($converter->toolDefinitionToAnnotations($foreign)['openWorldHint'], 'Another module\'s tool is called closed, which nobody knows.');

    $write = new ToolDefinition([
      'id' => 'mcp_tools:test_write',
      'provider' => 'mcp_tools',
      'label' => $this->markup('Write Tool'),
      'description' => $this->markup('Write tool'),
      'operation' => ToolOperation::Transform,
      'destructive' => TRUE,
    ]);

    $writeAnnotations = $converter->toolDefinitionToAnnotations($write);
    $this->assertFalse($writeAnnotations['readOnlyHint']);
    $this->assertTrue($writeAnnotations['destructiveHint']);
  }

  /**
   * The hints say what a tool changes, for every kind of operation.
   *
   * Only "read" was called read-only. Tool API has two more operations that
   * change nothing, explain and transform, and other modules use them: such
   * a tool was advertised as one that may modify the site. And a write tool
   * that says it destroys nothing was sent without a hint, which a client
   * reads as "destructive".
   */
  public function testHintsFollowWhatTheToolChanges(): void {
    $converter = new ToolApiSchemaConverter();
    $annotations = fn(array $values): array => $converter->toolDefinitionToAnnotations(new ToolDefinition($values + [
      'id' => 'other:tool',
      'provider' => 'other',
      'label' => $this->markup('Tool'),
      'description' => $this->markup('Tool'),
    ]));

    foreach ([ToolOperation::Read, ToolOperation::Explain, ToolOperation::Transform] as $operation) {
      $hints = $annotations(['operation' => $operation]);
      $this->assertTrue($hints['readOnlyHint'], $operation->value);
      $this->assertTrue($hints['idempotentHint'], $operation->value);
      $this->assertNull($hints['destructiveHint'], $operation->value);
    }

    foreach ([ToolOperation::Write, ToolOperation::Trigger] as $operation) {
      // What the tool declares is sent, yes or no.
      $this->assertFalse($annotations(['operation' => $operation, 'destructive' => FALSE])['readOnlyHint']);
      $this->assertSame(FALSE, $annotations(['operation' => $operation, 'destructive' => FALSE])['destructiveHint'], $operation->value);
      $this->assertSame(TRUE, $annotations(['operation' => $operation, 'destructive' => TRUE])['destructiveHint'], $operation->value);
      // A tool that declares nothing counts as destructive, as in Tool API.
      $this->assertSame(TRUE, $annotations(['operation' => $operation])['destructiveHint'], $operation->value);
    }
  }

  public function testToolDefinitionToInputSchemaMapsTypesAndConstraints(): void {
    $converter = new ToolApiSchemaConverter();

    $name = $this->mockInputDefinition(
      dataType: 'string',
      required: TRUE,
      description: 'Name',
      constraints: ['Length' => ['min' => 2, 'max' => 10]],
    );

    $count = $this->mockInputDefinition(
      dataType: 'integer',
      required: FALSE,
      description: 'Count',
      constraints: ['Range' => ['min' => 1, 'max' => 3]],
    );

    $pattern = $this->mockInputDefinition(
      dataType: 'string',
      required: FALSE,
      description: NULL,
      constraints: ['Regex' => ['pattern' => '^[a-z]+$']],
    );

    $choice = $this->mockInputDefinition(
      dataType: 'string',
      required: FALSE,
      description: NULL,
      constraints: ['AllowedValues' => ['choices' => ['a', 'b']]],
    );

    $entityRef = $this->mockInputDefinition(
      dataType: 'entity:node',
      required: FALSE,
      description: NULL,
      constraints: [],
    );

    $tags = $this->mockInputDefinition(
      dataType: 'list',
      required: FALSE,
      description: 'Tags',
      constraints: [],
    );

    $meta = $this->mockInputDefinition(
      dataType: 'map',
      required: FALSE,
      description: NULL,
      constraints: [],
    );

    $definition = new ToolDefinition([
      'id' => 'mcp_tools:test',
      'provider' => 'mcp_tools',
      'label' => $this->markup('Test'),
      'description' => $this->markup('Test tool'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
      'input_definitions' => [
        'name' => $name,
        'count' => $count,
        'pattern' => $pattern,
        'choice' => $choice,
        'ref' => $entityRef,
        'tags' => $tags,
        'meta' => $meta,
      ],
    ]);

    $schema = $converter->toolDefinitionToInputSchema($definition);

    $this->assertSame('object', $schema['type']);
    $this->assertContains('name', $schema['required']);

    $properties = $schema['properties'];
    $this->assertSame('string', $properties['name']['type']);
    $this->assertSame(2, $properties['name']['minLength']);
    $this->assertSame(10, $properties['name']['maxLength']);

    $this->assertSame('integer', $properties['count']['type']);
    $this->assertSame(1, $properties['count']['minimum']);
    $this->assertSame(3, $properties['count']['maximum']);

    $this->assertSame('^[a-z]+$', $properties['pattern']['pattern']);
    $this->assertSame(['a', 'b'], $properties['choice']['enum']);

    $this->assertSame('string', $properties['ref']['type']);
    // An entity is given as a handle. The text said "an ID or a handle
    // token" when the server took neither (EntityHandlesKernelTest).
    $this->assertStringContainsString('Pass the handle', $properties['ref']['description']);
    $this->assertStringNotContainsString('an ID', $properties['ref']['description']);

    $this->assertSame('array', $properties['tags']['type']);
    $this->assertInstanceOf(\stdClass::class, $properties['tags']['items']);

    $this->assertSame('object', $properties['meta']['type']);
  }

  /**
   * A Symfony pattern has delimiters, a JSON Schema pattern has none.
   *
   * Copied with them, "/^[a-z]+$/" refused every value.
   */
  public function testARegexConstraintLosesItsDelimiters(): void {
    $cases = [
      '/^[a-z]+$/' => '^[a-z]+$',
      '/a\/b/' => 'a\/b',
      // No flag or other delimiter means the same in JSON Schema: left out.
      '/^abc$/i' => NULL,
      '#^abc$#' => NULL,
      '~abc~u' => NULL,
      '{abc}' => NULL,
    ];
    $inputs = [];
    foreach (array_keys($cases) as $n => $pattern) {
      $inputs["p$n"] = $this->mockInputDefinition(
        dataType: 'string',
        required: FALSE,
        description: NULL,
        constraints: ['Regex' => ['pattern' => $pattern]],
      );
    }
    $inputs['not'] = $this->mockInputDefinition(
      dataType: 'string',
      required: FALSE,
      description: NULL,
      constraints: ['Regex' => ['pattern' => '/[<>]/', 'match' => FALSE]],
    );
    $definition = new ToolDefinition([
      'id' => 'mcp_tools:test',
      'provider' => 'mcp_tools',
      'label' => $this->markup('Test'),
      'description' => $this->markup('Test tool'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
      'input_definitions' => $inputs,
    ]);

    $properties = (new ToolApiSchemaConverter())->toolDefinitionToInputSchema($definition)['properties'];
    foreach (array_values($cases) as $n => $expected) {
      $this->assertSame($expected, $properties["p$n"]['pattern'] ?? NULL, (string) array_keys($cases)[$n]);
    }
    $this->assertArrayNotHasKey('pattern', $properties['not'], 'A value that must not match was told to match.');
  }

  public function testToolDefinitionToInputSchemaEncodesEmptyPropertiesAsObject(): void {
    $converter = new ToolApiSchemaConverter();

    $definition = new ToolDefinition([
      'id' => 'mcp_tools:test_empty',
      'provider' => 'mcp_tools',
      'label' => $this->markup('Empty'),
      'description' => $this->markup('No inputs'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
      'input_definitions' => [],
    ]);

    $schema = $converter->toolDefinitionToInputSchema($definition);

    $this->assertSame('object', $schema['type']);
    $this->assertInstanceOf(\stdClass::class, $schema['properties']);
    $this->assertSame('{}', json_encode($schema['properties']));
  }

  public function testListWithoutItemDefinitionProducesUnconstrainedItemsSchema(): void {
    $converter = new ToolApiSchemaConverter();

    $items = $this->mockInputDefinition(
      dataType: 'list',
      required: TRUE,
      description: 'Array of content items',
      constraints: [],
    );

    $definition = new ToolDefinition([
      'id' => 'mcp_tools:batch_test',
      'provider' => 'mcp_tools',
      'label' => $this->markup('Batch Test'),
      'description' => $this->markup('Test batch tool'),
      'operation' => ToolOperation::Write,
      'destructive' => FALSE,
      'input_definitions' => [
        'items' => $items,
      ],
    ]);

    $schema = $converter->toolDefinitionToInputSchema($definition);
    $properties = $schema['properties'];

    // items must be typed as array.
    $this->assertSame('array', $properties['items']['type']);

    // Without a ListInputDefinition, items schema must be unconstrained ({})
    // so complex objects like {"title": "...", "fields": {...}} are accepted.
    $this->assertInstanceOf(\stdClass::class, $properties['items']['items']);
    $this->assertSame('{}', json_encode($properties['items']['items']));
  }

  /**
   * A real Tool API list input converts, with its item type.
   *
   * Other modules' tools (Tool Belt, for one) declare lists this way. The
   * converter used to call a method the class does not have, which stopped
   * the whole server from starting with --all-tools.
   */
  public function testListInputDefinitionDescribesItsItems(): void {
    $converter = new ToolApiSchemaConverter();

    $list = new ListInputDefinition(
      label: $this->markup('Bundles'),
      description: $this->markup('Bundle names to list.'),
      required: TRUE,
      constraints: [],
      item_definition: new InputDefinition('string', $this->markup('Bundle'), $this->markup('A bundle name.')),
    );

    $definition = new ToolDefinition([
      'id' => 'other_module:list_test',
      'provider' => 'other_module',
      'label' => $this->markup('List Test'),
      'description' => $this->markup('Takes a list of strings'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
      'input_definitions' => [
        'bundles' => $list,
      ],
    ]);

    $schema = $converter->toolDefinitionToInputSchema($definition);
    $this->assertSame('array', $schema['properties']['bundles']['type']);
    $this->assertSame('string', $schema['properties']['bundles']['items']['type']);
    $this->assertSame(['bundles'], $schema['required']);
  }

  public function testInputSchemaRejectsAdditionalProperties(): void {
    $converter = new ToolApiSchemaConverter();

    $definition = new ToolDefinition([
      'id' => 'mcp_tools:delete_test',
      'provider' => 'mcp_tools',
      'label' => $this->markup('Delete'),
      'description' => $this->markup('Delete tool'),
      'operation' => ToolOperation::Write,
      'destructive' => TRUE,
      'input_definitions' => [
        'nid' => $this->mockInputDefinition(dataType: 'integer', required: TRUE, description: 'Node ID', constraints: []),
        'language' => $this->mockInputDefinition(dataType: 'string', required: FALSE, description: 'Language', constraints: []),
      ],
    ]);

    $schema = $converter->toolDefinitionToInputSchema($definition);

    // An undeclared key (e.g. "language" on a tool without translation
    // support) must fail validation instead of being silently dropped and
    // falling through to a destructive default.
    $this->assertFalse($schema['additionalProperties']);
    $this->assertSame(['nid', 'language'], array_keys($schema['properties']));
    $this->assertSame(['nid'], $schema['required']);
  }

  public function testEmptyInputSchemaRejectsAdditionalProperties(): void {
    $converter = new ToolApiSchemaConverter();

    $definition = new ToolDefinition([
      'id' => 'mcp_tools:test_empty_strict',
      'provider' => 'mcp_tools',
      'label' => $this->markup('Empty'),
      'description' => $this->markup('No inputs'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
      'input_definitions' => [],
    ]);

    $schema = $converter->toolDefinitionToInputSchema($definition);

    $this->assertFalse($schema['additionalProperties']);
    $this->assertInstanceOf(\stdClass::class, $schema['properties']);
  }

  public function testToolDefinitionToOutputSchemaDescribesEnvelope(): void {
    $converter = new ToolApiSchemaConverter();

    $definition = new ToolDefinition([
      'id' => 'mcp_tools:out_test',
      'provider' => 'mcp_tools',
      'label' => $this->markup('Out'),
      'description' => $this->markup('Out tool'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
      'output_definitions' => [
        'nid' => new OutputDefinition(data_type: 'integer', label: 'Node ID', description: 'The node ID.'),
        'language' => new OutputDefinition(data_type: 'string', label: 'Language', description: 'The language code.', required: FALSE),
        'items' => new OutputDefinition(data_type: 'list', label: 'Items', description: 'The items.'),
      ],
    ]);

    $schema = $converter->toolDefinitionToOutputSchema($definition);

    // The schema describes the structured envelope the handler returns;
    // every data property is nullable because conditional outputs are
    // backfilled with NULL.
    $this->assertSame(['success', 'message'], $schema['required']);
    $this->assertSame('boolean', $schema['properties']['success']['type']);
    $data = $schema['properties']['data'];
    $this->assertSame(['integer', 'null'], $data['properties']['nid']['type']);
    $this->assertSame(['string', 'null'], $data['properties']['language']['type']);
    $this->assertSame(['array', 'null'], $data['properties']['items']['type']);
  }

  public function testToolDefinitionToOutputSchemaNullWithoutOutputs(): void {
    $definition = new ToolDefinition([
      'id' => 'mcp_tools:no_out',
      'provider' => 'mcp_tools',
      'label' => $this->markup('None'),
      'description' => $this->markup('No outputs'),
      'operation' => ToolOperation::Read,
      'destructive' => FALSE,
    ]);

    $this->assertNull((new ToolApiSchemaConverter())->toolDefinitionToOutputSchema($definition));
  }

  private function mockInputDefinition(
    string $dataType,
    bool $required,
    ?string $description,
    array $constraints,
    bool $multiple = FALSE,
  ): InputDefinitionInterface {
    $definition = $this->createStub(InputDefinitionInterface::class);
    $definition->method('getDataType')->willReturn($dataType);
    $definition->method('isRequired')->willReturn($required);
    $definition->method('getDescription')->willReturn($description ? $this->markup($description) : NULL);
    $definition->method('getConstraints')->willReturn($constraints);
    // Tool API's 1.0.x branch has no isMultiple() (beta12 has it).
    if (method_exists(InputDefinitionInterface::class, 'isMultiple')) {
      $definition->method('isMultiple')->willReturn($multiple);
    }
    return $definition;
  }

  private function markup(string $string): TranslatableMarkup {
    $translation = new class implements TranslationInterface {

      /**
       * Drupal 12 added this method to the interface.
       */
      public function selectPluralForm(int|float $count, string $string, ?string $langcode = NULL): string {
        return $string;
      }

      public function translate($string, array $args = [], array $options = []): TranslatableMarkup {
        return new TranslatableMarkup((string) $string, $args, $options, $this);
      }

      public function translateString(TranslatableMarkup $translated_string): string {
        return $translated_string->getUntranslatedString();
      }

      public function formatPlural($count, $singular, $plural, array $args = [], array $options = []): TranslatableMarkup {
        $useSingular = (int) $count === 1;
        $string = $useSingular ? (string) $singular : str_replace('@count', (string) $count, (string) $plural);
        return new TranslatableMarkup($string, $args, $options, $this);
      }

    };

    return new TranslatableMarkup($string, [], [], $translation);
  }

}
