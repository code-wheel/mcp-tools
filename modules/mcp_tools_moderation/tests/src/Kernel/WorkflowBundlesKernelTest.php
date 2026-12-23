<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_moderation\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\workflows\Entity\Workflow;

/**
 * A content type is put under a workflow, or taken out (editor lead 8).
 *
 * The tools listed workflows but could not put a content type under one,
 * the step of "add the editorial workflow to articles". A type in another
 * workflow is refused, and so is taking a type out while its content
 * waits in a draft (it would be left in a state no workflow knows).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_moderation')]
final class WorkflowBundlesKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'workflows', 'content_moderation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_moderation',
  ];

  /**
   * Calls the tool: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function call(array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_moderation_set_workflow_types');
    foreach ($input + ['workflow' => 'editorial'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * Whether the editorial workflow covers a content type, as stored now.
   */
  private function covers(string $bundle): bool {
    $this->container->get('entity_type.manager')->getStorage('workflow')->resetCache();
    return Workflow::load('editorial')->getTypePlugin()->appliesToEntityTypeAndBundle('node', $bundle);
  }

  /**
   * Put in, refused when in another workflow, taken out when nothing waits.
   */
  public function testATypeGoesInAndOut(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools']);
    foreach (['article', 'page', 'event'] as $type) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
    }
    $this->createEditorialWorkflow();
    $other = Workflow::create(['id' => 'other', 'label' => 'Other', 'type' => 'content_moderation']);
    $other->getTypePlugin()->addEntityTypeAndBundle('node', 'event');
    $other->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);

    [$ok, $message] = $this->call(['add' => ['article', 'page']]);
    $this->assertTrue($ok, $message);
    $this->assertTrue($this->covers('article') && $this->covers('page'));

    [$ok, $message] = $this->call(['add' => ['event']]);
    $this->assertFalse($ok, 'A type in another workflow was put in this one too.');
    $this->assertStringContainsString("'other'", $message);

    [$ok, $message] = $this->call(['add' => ['nope']]);
    $this->assertFalse($ok);
    $this->assertStringContainsString('article', $message, 'The content types there are were not named.');

    // A draft waits on page: taking page out would leave it stranded.
    Node::create(['type' => 'page', 'title' => 'Waiting', 'moderation_state' => 'draft'])->save();
    [$ok, $message] = $this->call(['remove' => ['page']]);
    $this->assertFalse($ok, 'A type was taken out while its content waits in a draft.');
    $this->assertTrue($this->covers('page'));

    [$ok, $message] = $this->call(['remove' => ['article']]);
    $this->assertTrue($ok, $message);
    $this->assertFalse($this->covers('article'));
  }

  /**
   * Which types a workflow covers is for "administer workflows", as the
   * workflow's edit page: a moderation-tool user took a type out of review
   * (audit of 1.0.0-beta43).
   */
  public function testChangingTheTypesNeedsAdministerWorkflows(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $workflow = $this->createEditorialWorkflow();
    $workflow->getTypePlugin()->addEntityTypeAndBundle('node', 'article');
    $workflow->save();
    $this->createUser();
    $this->setUpCurrentUser([], ['access content', 'mcp_tools use moderation']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $result = $this->container->get('mcp_tools_moderation.moderation')->setWorkflowTypes('editorial', [], ['article']);
    $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, 'A type was taken out of review without "administer workflows": ' . json_encode($result));
    $this->assertTrue($this->covers('article'));
  }

}
