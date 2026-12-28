<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_content\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;

/**
 * A part of a text is changed without sending the whole text back.
 *
 * To fix one sentence a model sent the whole body again, and a long one
 * came back cut short or changed elsewhere (editor lead 3). The tool finds
 * the words, replaces them, or adds text at the start or the end, and the
 * save goes the way of mcp_update_content.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_content')]
final class EditTextKernelTest extends KernelTestBase {

  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'node', 'field', 'text', 'filter', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content'];

  /**
   * The node the tests change.
   */
  private int $nid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Text'])->save();
    FilterFormat::create(['format' => 'basic_html', 'name' => 'Basic', 'filters' => []])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $node = Node::create([
      'type' => 'page',
      'title' => 'Hours',
      'field_text' => ['value' => '<p>We open at 9. We close at 5. Call us at 5.</p>', 'format' => 'basic_html'],
    ]);
    $node->save();
    $this->nid = (int) $node->id();
  }

  /**
   * Calls the tool: whether it worked, what it said, and its data.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function edit(array $input): array {
    $tool = $this->runTool('mcp_content_edit_text', $input + ['nid' => $this->nid, 'field' => 'text']);
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * The text as stored now, and its format.
   *
   * @return array{0: string, 1: string}
   *   The value and the format.
   */
  private function stored(): array {
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $item = Node::load($this->nid)->get('field_text')->first();
    return [(string) $item->value, (string) $item->format];
  }

  /**
   * One place is replaced; the rest of the text and its format stay.
   */
  public function testAPartIsReplaced(): void {
    [$ok, $message, $data] = $this->edit(['find' => 'open at 9', 'replace_with' => 'open at 8']);
    $this->assertTrue($ok, $message);
    $this->assertSame(['<p>We open at 8. We close at 5. Call us at 5.</p>', 'basic_html'], $this->stored());
    $this->assertSame(1, $data['replaced'] ?? NULL);

    // Not there: nothing is saved, and the answer says so.
    [$ok, $message] = $this->edit(['find' => 'open at 10', 'replace_with' => 'x']);
    $this->assertFalse($ok);
    $this->assertStringContainsString('not in', $message);

    // Twice: refused unless all are meant.
    [$ok, $message] = $this->edit(['find' => 'at 5', 'replace_with' => 'at 6']);
    $this->assertFalse($ok, 'Two places were there and one was changed by chance.');
    $this->assertStringContainsString('2 times', $message);
    [$ok, $message, $data] = $this->edit(['find' => 'at 5', 'replace_with' => 'at 6', 'all' => TRUE]);
    $this->assertTrue($ok, $message);
    $this->assertSame(2, $data['replaced'] ?? NULL);
    $this->assertSame('<p>We open at 8. We close at 6. Call us at 6.</p>', $this->stored()[0]);
  }

  /**
   * Text is added at the end or the start; one kind of change a call.
   */
  public function testTextIsAdded(): void {
    [$ok, $message] = $this->edit(['append' => '<p>Closed on Sundays.</p>']);
    $this->assertTrue($ok, $message);
    [$ok, $message] = $this->edit(['prepend' => '<h2>Hours</h2>']);
    $this->assertTrue($ok, $message);
    $this->assertSame('<h2>Hours</h2><p>We open at 9. We close at 5. Call us at 5.</p><p>Closed on Sundays.</p>', $this->stored()[0]);

    [$ok, $message] = $this->edit(['append' => 'x', 'find' => 'We', 'replace_with' => 'You']);
    $this->assertFalse($ok, 'Two kinds of change in one call were taken.');

    // A field that is not text is refused, with the text fields there are.
    [$ok, $message] = $this->edit(['field' => 'status', 'append' => '1']);
    $this->assertFalse($ok);
    $this->assertStringContainsString('field_text', $message);
  }

  /**
   * The save goes the way of mcp_update_content: Drupal's access decides.
   */
  public function testAccessDecides(): void {
    $this->setUpCurrentUser([], ['mcp_tools use content', 'access content']);
    [$ok, $message] = $this->edit(['append' => 'x']);
    $this->assertFalse($ok, 'A user who may not edit the content changed it.');
    $this->assertStringNotContainsString("'mcp_tools use", $message, 'The tool itself has to refuse, not its permission.');
    $this->assertSame('<p>We open at 9. We close at 5. Call us at 5.</p>', $this->stored()[0]);
  }

}
