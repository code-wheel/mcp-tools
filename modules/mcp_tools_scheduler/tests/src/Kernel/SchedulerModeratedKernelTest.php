<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_scheduler\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A date from Scheduler is refused on moderated content.
 *
 * There the workflow's state decides the status, so Scheduler's date does
 * nothing by itself. And the tool saved what is live: with a draft
 * waiting, that made a new live revision over the draft, as the batch
 * update did (found 2026-11-28). Content with no workflow is scheduled as
 * before.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools_scheduler')]
final class SchedulerModeratedKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * Sets the site up, or skips where Scheduler is not in the codebase.
   *
   * CI builds a site without it; the contrib check of the harness runs
   * this on a site that has it.
   */
  private function withScheduler(): void {
    if (!$this->container->get('extension.list.module')->exists('scheduler')) {
      $this->markTestSkipped('Needs scheduler in the codebase (the full test site has it).');
    }
    // Scheduler adds its dates to the node before the node's tables are made.
    $this->enableModules(['datetime', 'views', 'workflows', 'content_moderation', 'scheduler', 'mcp_tools_scheduler']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'scheduler', 'mcp_tools']);
    foreach (['article', 'page'] as $type) {
      $nodeType = NodeType::create(['type' => $type, 'name' => ucfirst($type)]);
      $nodeType->setThirdPartySetting('scheduler', 'publish_enable', TRUE);
      $nodeType->setThirdPartySetting('scheduler', 'unpublish_enable', TRUE);
      $nodeType->save();
    }
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls a tool: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function call(string $id, int $nid): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach (['entity_type' => 'node', 'entity_id' => $nid, 'timestamp' => time() + 86400] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * Refused with the way on, and the draft that waits is still the newest.
   */
  public function testModeratedContentIsNotScheduled(): void {
    $this->withScheduler();
    $node = Node::create(['type' => 'article', 'title' => 'Live title', 'moderation_state' => 'published']);
    $node->save();
    $nid = (int) $node->id();
    $node->setTitle('Draft title');
    $node->set('moderation_state', 'draft');
    $node->setNewRevision(TRUE);
    $node->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $newest = (int) $storage->getLatestRevisionId($nid);

    foreach (['mcp_scheduler_publish', 'mcp_scheduler_unpublish'] as $tool) {
      [$ok, $said] = $this->call($tool, $nid);
      $this->assertFalse($ok, "$tool took moderated content: $said");
      $this->assertStringContainsString('mcp_moderation_set_state', $said, $tool);
    }
    $storage->resetCache();
    $this->assertSame($newest, (int) $storage->getLatestRevisionId($nid), 'A revision was saved over the draft that waits.');
    $this->assertSame('Live title', $storage->load($nid)->getTitle());
  }

  /**
   * Content with no workflow is scheduled as before.
   */
  public function testOtherContentIsScheduled(): void {
    $this->withScheduler();
    $node = Node::create(['type' => 'page', 'title' => 'Page', 'status' => 0]);
    $node->save();
    [$ok, $said] = $this->call('mcp_scheduler_publish', (int) $node->id());
    $this->assertTrue($ok, $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertGreaterThan(time(), (int) $storage->load($node->id())->get('publish_on')->value);
  }

}
