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

  /**
   * A page that is live goes off the site when its publication is scheduled.
   *
   * Scheduler unpublishes content that has a date to be published on, at
   * the save. The tool said "scheduled for publication" of a live page,
   * and the page was gone from the site with no word.
   */
  public function testALivePageGoesOffAndItSaysSo(): void {
    $this->withScheduler();
    $node = Node::create(['type' => 'page', 'title' => 'Live page', 'status' => 1]);
    $node->save();
    $draft = Node::create(['type' => 'page', 'title' => 'Not out yet', 'status' => 0]);
    $draft->save();
    $when = time() + 86400;

    // The person who is asked sees it first; for a page that is not out
    // there is nothing to ask.
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_scheduler_publish');
    $reason = (string) $tool->reasonToAsk(['entity_type' => 'node', 'entity_id' => (int) $node->id(), 'timestamp' => $when]);
    $this->assertStringContainsString('Live page', $reason, 'Nobody is asked before a live page is taken off the site.');
    $this->assertNull($tool->reasonToAsk(['entity_type' => 'node', 'entity_id' => (int) $draft->id(), 'timestamp' => $when]));
    // A call that is refused anyway says why itself: a date in the past.
    $this->assertNull($tool->reasonToAsk(['entity_type' => 'node', 'entity_id' => (int) $node->id(), 'timestamp' => time() - 60]));

    $result = $this->container->get('mcp_tools_scheduler.scheduler')->schedulePublish('node', (int) $node->id(), $when);
    $this->assertTrue($result['success'], json_encode($result));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertFalse($storage->load($node->id())->isPublished(), 'Scheduler no longer unpublishes a page that gets a date: this test no longer shows what it is for.');
    $this->assertTrue($result['data']['unpublished_now'] ?? NULL, 'The live page went off the site, and the answer does not say so: ' . json_encode($result));
    $this->assertStringContainsString('unpublished now', $result['data']['message']);

    $result = $this->container->get('mcp_tools_scheduler.scheduler')->schedulePublish('node', (int) $draft->id(), $when);
    $this->assertFalse($result['data']['unpublished_now']);
  }

  /**
   * A date to unpublish on that is not after the date to publish on: no.
   *
   * Scheduler's own form refuses it. The tool saved it.
   */
  public function testUnpublishBeforePublishIsRefused(): void {
    $this->withScheduler();
    $node = Node::create(['type' => 'page', 'title' => 'Page', 'status' => 0, 'publish_on' => time() + 7 * 86400]);
    $node->save();
    $service = $this->container->get('mcp_tools_scheduler.scheduler');
    $result = $service->scheduleUnpublish('node', (int) $node->id(), time() + 86400);
    $this->assertFalse($result['success'], 'A page is to be unpublished before it is published: ' . json_encode($result));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertEmpty($storage->load($node->id())->get('unpublish_on')->value);

    // The other way round too: published after it is unpublished.
    $node = Node::create(['type' => 'page', 'title' => 'Other', 'status' => 1, 'unpublish_on' => time() + 86400]);
    $node->save();
    $result = $service->schedulePublish('node', (int) $node->id(), time() + 7 * 86400);
    $this->assertFalse($result['success'], 'A page is to be published after it is unpublished: ' . json_encode($result));
    $storage->resetCache();
    $this->assertTrue($storage->load($node->id())->isPublished());

    // After it: yes.
    $third = Node::create(['type' => 'page', 'title' => 'Third', 'status' => 0, 'publish_on' => time() + 86400]);
    $third->save();
    $result = $service->scheduleUnpublish('node', (int) $third->id(), time() + 7 * 86400);
    $this->assertTrue($result['success'], json_encode($result));
  }

}
