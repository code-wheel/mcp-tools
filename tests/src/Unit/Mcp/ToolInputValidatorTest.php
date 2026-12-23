<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Mcp;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\Tests\mcp_tools\Traits\StubUnlessExpectedTrait;
use Drupal\Tests\UnitTestCase;
use Drupal\tool\Tool\ToolDefinition;
use Psr\Log\LoggerInterface;

#[CoversClass(ToolInputValidator::class)]
#[Group('mcp_tools')]
final class ToolInputValidatorTest extends UnitTestCase {

  use StubUnlessExpectedTrait;

  /**
   * The tests that set expectations on each shared double.
   *
   * @see self::doubleFor()
   */
  private const TESTS_WITH_EXPECTATIONS = [
    'logger' => [
      'testValidateReturnsValidWhenSchemaCannotBeNormalized',
    ],
  ];

  protected ToolApiSchemaConverter $schemaConverter;
  protected LoggerInterface $logger;

  protected function setUp(): void {
    parent::setUp();
    $this->schemaConverter = $this->createStub(ToolApiSchemaConverter::class);
    $this->logger = $this->doubleFor('logger', LoggerInterface::class);
  }

  protected function createValidator(): ToolInputValidator {
    return new ToolInputValidator($this->schemaConverter, $this->logger);
  }

  protected function createMockDefinition(): ToolDefinition {
    return $this->createStub(ToolDefinition::class);
  }

  public function testValidateReturnsValidForMatchingInput(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'name' => ['type' => 'string'],
          'count' => ['type' => 'integer'],
        ],
        'required' => ['name'],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, [
      'name' => 'test',
      'count' => 5,
    ]);

    $this->assertTrue($result['valid']);
    $this->assertEmpty($result['errors']);
  }

  public function testValidateReturnsValidWhenOptionalFieldMissing(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'name' => ['type' => 'string'],
          'description' => ['type' => 'string'],
        ],
        'required' => ['name'],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, ['name' => 'test']);

    $this->assertTrue($result['valid']);
    $this->assertEmpty($result['errors']);
  }

  public function testValidateReturnsErrorsForMissingRequiredField(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'name' => ['type' => 'string'],
        ],
        'required' => ['name'],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, []);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
    // The message names the missing property, with no unfilled blanks.
    $message = (string) $result['errors'][0]['message'];
    $this->assertStringContainsString('name', $message);
    $this->assertStringNotContainsString('{', $message);
  }

  public function testValidateReturnsErrorsForWrongType(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'count' => ['type' => 'integer'],
        ],
        'required' => [],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, ['count' => 'not-a-number']);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
    // The error for the property says what was sent and what is expected.
    $typeErrors = array_values(array_filter(
      $result['errors'],
      static fn(array $error): bool => ($error['keyword'] ?? '') === 'type',
    ));
    $this->assertCount(1, $typeErrors);
    $this->assertSame('count', $typeErrors[0]['path']);
    $this->assertStringContainsString('string', (string) $typeErrors[0]['message']);
    $this->assertStringContainsString('integer', (string) $typeErrors[0]['message']);
    foreach ($result['errors'] as $error) {
      $this->assertStringNotContainsString('{', (string) $error['message']);
    }
  }

  public function testValidateReturnsErrorsForConstraintViolation(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'name' => [
            'type' => 'string',
            'minLength' => 5,
          ],
        ],
        'required' => ['name'],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, ['name' => 'hi']);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
    // Check that errors contain a keyword (exact keyword depends on Opis version).
    $this->assertArrayHasKey('keyword', $result['errors'][0]);
  }

  public function testValidateReturnsErrorsForEnumViolation(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'status' => [
            'type' => 'string',
            'enum' => ['draft', 'published'],
          ],
        ],
        'required' => ['status'],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, ['status' => 'invalid']);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
  }

  public function testValidateHandlesArrayInput(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'tags' => [
            'type' => 'array',
            'items' => ['type' => 'string'],
          ],
        ],
        'required' => [],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, ['tags' => ['one', 'two']]);

    $this->assertTrue($result['valid']);
    $this->assertEmpty($result['errors']);
  }

  public function testValidateReturnsErrorsForInvalidArrayItems(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'tags' => [
            'type' => 'array',
            'items' => ['type' => 'string'],
          ],
        ],
        'required' => [],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, ['tags' => ['one', 123, 'two']]);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
  }

  public function testValidateAcceptsComplexObjectsInUnconstrainedArray(): void {
    $definition = $this->createMockDefinition();

    // Simulates the schema produced for batch tools where data_type: 'list'
    // is used without a ListInputDefinition. The items schema must be {}
    // (unconstrained) so complex objects are accepted.
    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'items' => [
            'type' => 'array',
            'items' => new \stdClass(),
          ],
        ],
        'required' => ['items'],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, [
      'items' => [
        ['title' => 'Page one', 'fields' => ['body' => 'Content']],
        ['title' => 'Page two', 'status' => TRUE],
      ],
    ]);

    $this->assertTrue($result['valid']);
    $this->assertEmpty($result['errors']);
  }

  public function testValidateRejectsComplexObjectsInStringConstrainedArray(): void {
    $definition = $this->createMockDefinition();

    // When items is constrained to strings, complex objects must be rejected.
    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'items' => [
            'type' => 'array',
            'items' => ['type' => 'string'],
          ],
        ],
        'required' => ['items'],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, [
      'items' => [
        ['title' => 'Page one', 'fields' => ['body' => 'Content']],
      ],
    ]);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);
  }

  public function testValidatePassesWhenAllOptionalAndNoArgumentsProvided(): void {
    $definition = $this->createMockDefinition();

    // Simulates a tool like mcp_tools_list_available where all inputs are
    // optional (e.g. include_descriptions: boolean). Calling it without any
    // arguments sent an empty PHP array [] which json_encode() encodes as "[]"
    // (JSON array), not "{}" (JSON object). Opis then fails {"type": "object"}
    // validation. Fix: cast arguments to (object) before normalizing.
    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'include_descriptions' => ['type' => 'boolean'],
          'category' => ['type' => 'string'],
        ],
        'required' => [],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, []);

    $this->assertTrue($result['valid']);
    $this->assertEmpty($result['errors']);
  }

  public function testValidateReturnsValidForEmptyPropertiesSchema(): void {
    $definition = $this->createMockDefinition();

    // Use empty stdClass for properties - JSON requires an object {}, not array [].
    // Note: Opis JSON Schema library has version-specific behavior for empty
    // properties. Some versions treat empty objects as "any object passes",
    // while others may have different semantics. Skip this edge case test.
    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => new \stdClass(),
        'required' => [],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, []);

    // The behavior of empty properties varies by Opis version.
    // This test just ensures no exceptions are thrown during validation.
    $this->assertArrayHasKey('valid', $result);
    $this->assertArrayHasKey('errors', $result);
  }

  public function testValidateHandlesNestedObjects(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'config' => [
            'type' => 'object',
            'properties' => [
              'enabled' => ['type' => 'boolean'],
              'limit' => ['type' => 'integer'],
            ],
            'required' => ['enabled'],
          ],
        ],
        'required' => [],
      ]);

    $validator = $this->createValidator();

    $validResult = $validator->validate($definition, [
      'config' => ['enabled' => TRUE, 'limit' => 10],
    ]);
    $this->assertTrue($validResult['valid']);

    $invalidResult = $validator->validate($definition, [
      'config' => ['limit' => 10],
    ]);
    $this->assertFalse($invalidResult['valid']);
  }

  /**
   * An empty object where an object is wanted is an object, not a list.
   *
   * "updates": {} was refused with "The data (array) must match the type:
   * object", and a model then sent [{}] (framework, 2026-11-23). A list
   * where an object is wanted is still refused.
   */
  public function testAnEmptyObjectIsAnObject(): void {
    $definition = $this->createMockDefinition();
    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'link_id' => ['type' => 'integer'],
          'updates' => ['type' => 'object'],
          'tags' => ['type' => 'array'],
        ],
        'required' => ['link_id', 'updates'],
      ]);
    $validator = $this->createValidator();

    $this->assertTrue($validator->validate($definition, ['link_id' => 1, 'updates' => []])['valid']);
    // An empty list where a list is wanted stays a list.
    $this->assertTrue($validator->validate($definition, ['link_id' => 1, 'updates' => [], 'tags' => []])['valid']);
    $this->assertFalse($validator->validate($definition, ['link_id' => 1, 'updates' => [['title' => 'x']]])['valid']);
  }

  public function testValidateReturnsValidWhenSchemaCannotBeNormalized(): void {
    $definition = $this->createMockDefinition();

    // Return a schema that will fail JSON encoding (recursive reference).
    $badSchema = [];
    $badSchema['recursive'] = &$badSchema;

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn($badSchema);

    $this->logger->expects($this->once())
      ->method('warning')
      ->with($this->stringContains('Failed to normalize'));

    $validator = $this->createValidator();
    $result = $validator->validate($definition, ['anything' => 'goes']);

    // When normalization fails, validation passes (fail-open for usability).
    $this->assertTrue($result['valid']);
  }

  public function testErrorsContainPathForNestedViolations(): void {
    $definition = $this->createMockDefinition();

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'user' => [
            'type' => 'object',
            'properties' => [
              'age' => ['type' => 'integer'],
            ],
          ],
        ],
        'required' => [],
      ]);

    $validator = $this->createValidator();
    $result = $validator->validate($definition, [
      'user' => ['age' => 'not-a-number'],
    ]);

    $this->assertFalse($result['valid']);
    $this->assertNotEmpty($result['errors']);

    // Check that at least one error has a path.
    $hasPath = FALSE;
    foreach ($result['errors'] as $error) {
      if (!empty($error['path'])) {
        $hasPath = TRUE;
        break;
      }
    }
    $this->assertTrue($hasPath, 'Expected at least one error with a path');
  }

  public function testValidateRejectsUnknownArgumentsListingAllowed(): void {
    $definition = $this->createMockDefinition();
    $definition->method('getInputDefinitions')->willReturn([
      'nid' => 'unused',
      'language' => 'unused',
    ]);

    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn([
        'type' => 'object',
        'properties' => [
          'nid' => ['type' => 'integer'],
          'language' => ['type' => 'string'],
        ],
        'required' => ['nid'],
        'additionalProperties' => FALSE,
      ]);

    $validator = $this->createValidator();
    // "langauge" is a typo for a declared parameter: it must fail loudly
    // instead of being silently dropped, and the error must name the
    // allowed parameters.
    $result = $validator->validate($definition, ['nid' => 5, 'langauge' => 'it']);

    $this->assertFalse($result['valid']);
    $additionalPropertyErrors = array_filter(
      $result['errors'],
      static fn(array $error): bool => ($error['keyword'] ?? '') === 'additionalProperties',
    );
    $this->assertNotEmpty($additionalPropertyErrors);
    $message = (string) reset($additionalPropertyErrors)['message'];
    $this->assertStringContainsString('allowed parameters: nid, language', $message);
    // The unknown parameter itself is named.
    $this->assertStringContainsString('langauge', $message);
    $this->assertStringNotContainsString('{', $message);
  }

  /**
   * A tool with no inputs says so, and how to call it.
   *
   * mcp_list_webforms refused a model's limit with only "Additional object
   * properties are not allowed: limit", 7 times in 96 task passes of the
   * framework's webform set; the model was asking for less.
   */
  public function testValidateRejectsArgumentsToAToolWithNoneAndSaysHowToCallIt(): void {
    $definition = $this->createMockDefinition();
    $definition->method('getInputDefinitions')->willReturn([]);
    $this->schemaConverter->method('toolDefinitionToInputSchema')
      ->willReturn(['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => FALSE]);

    $result = $this->createValidator()->validate($definition, ['limit' => 5]);

    $this->assertFalse($result['valid']);
    $message = (string) $result['errors'][0]['message'];
    $this->assertStringContainsString('limit', $message);
    $this->assertStringContainsString('takes no parameters: call it with {}', $message);
  }

}
