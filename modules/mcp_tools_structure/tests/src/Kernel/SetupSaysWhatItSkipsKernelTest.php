<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The two setup tools do what they are given, or say what they cannot.
 *
 * setup_taxonomy left a parent it did not know out, and scaffold dropped
 * a field key it did not take (settings, default_value, a typo). Both
 * said success, so a model went on as if all of it was there.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class SetupSaysWhatItSkipsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'taxonomy', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_structure',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * Calls a tool as a model does: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function call(string $id, array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach ($input as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * A parent that is not among the terms stops it before anything is made.
   */
  public function testAnUnknownParentIsRefused(): void {
    [$ok, $message] = $this->call('mcp_structure_setup_taxonomy', [
      'id' => 'topics',
      'label' => 'Topics',
      'terms' => [['name' => 'News'], ['name' => 'Local', 'parent' => 'Newz']],
    ]);
    $this->assertFalse($ok, 'A parent that is not there was left out: ' . $message);
    $this->assertStringContainsString('Newz', $message);
    $this->assertNull(Vocabulary::load('topics'), 'The vocabulary was made before the refusal.');

    [$ok, $message] = $this->call('mcp_structure_setup_taxonomy', [
      'id' => 'topics',
      'label' => 'Topics',
      'terms' => [['name' => 'News'], ['name' => 'Local', 'parent' => 'News']],
    ]);
    $this->assertTrue($ok, $message);
    $terms = $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->loadByProperties(['name' => 'Local']);
    $this->assertSame('News', reset($terms)->get('parent')->entity?->label());
  }

  /**
   * A field key scaffold does not take stops it before anything is made.
   */
  public function testAnUnknownFieldKeyIsRefused(): void {
    [$ok, $message] = $this->call('mcp_structure_scaffold_content_type', [
      'id' => 'event',
      'label' => 'Event',
      'fields' => [['name' => 'venue', 'type' => 'string', 'default_value' => 'Hall']],
    ]);
    $this->assertFalse($ok, 'A field key was dropped without a word: ' . $message);
    $this->assertStringContainsString('default_value', $message);
    $this->assertNull(NodeType::load('event'), 'The type was made before the refusal.');
  }

}
