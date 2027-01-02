<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_scheduler\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_scheduler\Service\SchedulerService;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;

/**
 * A date from Scheduler is refused on moderated content.
 *
 * There the workflow's state decides the status, so Scheduler's date does
 * nothing by itself. And the tool saved what is live: with a draft
 * waiting, that made a new live revision over the draft, as the batch
 * update did (found 2026-11-28). Content with no workflow is scheduled as
 * before.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_scheduler')]
final class SchedulerModeratedKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;
  use RunsToolsTrait;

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
    $tool = $this->runTool($id, ['entity_type' => 'node', 'entity_id' => $nid, 'timestamp' => time() + 86400]);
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

  /**
   * The dates are Scheduler's, and what waits is what the user may see.
   *
   * Scheduler keeps its dates for "schedule publishing of nodes": edit
   * access alone set them. And the list of what waits named unpublished
   * pages to anyone (audit of 1.0.0-beta43).
   */
  public function testTheDatesAndTheListFollowDrupal(): void {
    $this->withScheduler();
    $owner = $this->createUser();
    $when = $this->container->get('datetime.time')->getRequestTime() + 86400;
    $waiting = Node::create(['type' => 'page', 'title' => 'Launch announcement', 'status' => 0, 'uid' => $owner->id(), 'publish_on' => $when]);
    $waiting->save();
    $live = Node::create(['type' => 'page', 'title' => 'Opening hours', 'status' => 1, 'uid' => $owner->id()]);
    $live->save();
    $service = $this->container->get('mcp_tools_scheduler.scheduler');

    $this->setUpCurrentUser([], ['access content', 'edit any page content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $refused = $service->scheduleUnpublish('node', (int) $live->id(), $when);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'A date was set without Scheduler\'s permission: ' . json_encode($refused));
    $this->assertSame('ACCESS_DENIED', $service->cancelSchedule('node', (int) $waiting->id())['code'] ?? NULL);
    $listed = $service->getScheduledContent('all');
    $this->assertStringNotContainsString('Launch announcement', json_encode($listed), 'An unpublished page was listed: ' . json_encode($listed));

    $this->setUpCurrentUser([], ['access content', 'edit any page content', 'schedule publishing of nodes']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $done = $service->scheduleUnpublish('node', (int) $live->id(), $when);
    $this->assertTrue($done['success'], json_encode($done));
  }

  /**
   * A type that only publishes is cancelled, and Scheduler's own list is
   * for "view scheduled content".
   *
   * Scheduler's access refuses a date of a kind the type does not
   * schedule, to everyone: cancelling "all" was refused even to an admin.
   * And holders of Scheduler's view permission, who see every scheduled
   * item on its own list, lost the drafts here (review of the audit
   * fixes).
   */
  public function testAPublishOnlyTypeAndSchedulersOwnList(): void {
    $this->withScheduler();
    $type = NodeType::create(['type' => 'notice', 'name' => 'Notice']);
    $type->setThirdPartySetting('scheduler', 'publish_enable', TRUE);
    $type->setThirdPartySetting('scheduler', 'unpublish_enable', FALSE);
    $type->save();
    $owner = $this->createUser();
    $when = $this->container->get('datetime.time')->getRequestTime() + 86400;
    $notice = Node::create(['type' => 'notice', 'title' => 'Launch notice', 'status' => 0, 'uid' => $owner->id(), 'publish_on' => $when]);
    $notice->save();
    $service = $this->container->get('mcp_tools_scheduler.scheduler');

    $this->setUpCurrentUser([], ['access content', 'view scheduled content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->assertStringContainsString('Launch notice', json_encode($service->getScheduledContent('all')), 'Scheduler\'s own list shows this to the user; here it was hidden.');

    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $cancelled = $service->cancelSchedule('node', (int) $notice->id());
    $this->assertTrue($cancelled['success'] ?? FALSE, 'Cancelling a type that only publishes was refused: ' . json_encode($cancelled));
  }

  /**
   * The question comes for a date given as text as for a number.
   *
   * "2027-06-01" was read as the number 2027 by the question alone, so the
   * page went off the site with nobody asked (audit before 1.0.0).
   */
  public function testADateAsTextIsAskedAboutToo(): void {
    $this->withScheduler();
    $node = Node::create(['type' => 'page', 'title' => 'Live page', 'status' => 1]);
    $node->save();
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_scheduler_publish');
    $later = time() + 86400 * 30;
    foreach ([(string) $later, date('Y-m-d H:i:s', $later)] as $given) {
      $why = $tool->reasonToAsk(['entity_type' => 'node', 'entity_id' => (int) $node->id(), 'timestamp' => $given]);
      $this->assertNotNull($why, "Nobody is asked for '$given'.");
    }
  }

  /**
   * The dates are shown to who Scheduler shows them to.
   *
   * Its list of what waits asks "view scheduled content", and a user's own
   * tab "schedule publishing of nodes" too: anyone who may view a page
   * was told when it is published and taken down.
   */
  public function testTheDatesAreShownAsSchedulerShowsThem(): void {
    $this->withScheduler();
    $when = $this->container->get('datetime.time')->getRequestTime() + 86400;
    $node = Node::create(['type' => 'page', 'title' => 'Sale ends', 'status' => 1, 'unpublish_on' => $when]);
    $node->save();
    $service = $this->container->get('mcp_tools_scheduler.scheduler');

    $this->setUpCurrentUser([], ['access content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    foreach (['get' => $service->getSchedule('node', (int) $node->id()), 'list' => $service->getScheduledContent('all')] as $what => $result) {
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "$what: " . json_encode($result));
      $this->assertStringNotContainsString((string) $when, json_encode($result));
    }

    // Who schedules their own content sees their own dates, no others'.
    $author = $this->createUser(['access content', 'schedule publishing of nodes']);
    $own = Node::create(['type' => 'page', 'title' => 'My offer', 'status' => 1, 'uid' => $author->id(), 'unpublish_on' => $when]);
    $own->save();
    $this->setCurrentUser($author);
    $listed = json_encode($service->getScheduledContent('all'));
    $this->assertStringContainsString('My offer', $listed);
    $this->assertStringNotContainsString('Sale ends', $listed);
    $this->assertTrue($service->getSchedule('node', (int) $own->id())['success']);
    $this->assertSame('ACCESS_DENIED', $service->getSchedule('node', (int) $node->id())['code'] ?? NULL);

    $this->setUpCurrentUser([], ['access content', 'view scheduled content']);
    $this->assertSame($when, $service->getSchedule('node', (int) $node->id())['data']['unpublish_on']['timestamp']);
    $this->assertStringContainsString('Sale ends', json_encode($service->getScheduledContent('all')));
  }

  /**
   * A short list has the user's own dates, and says when there are more.
   *
   * Others' pages that are published earlier filled the list, and were then
   * taken out of it: it was empty, and said there was no more.
   */
  public function testAShortListHasTheUsersOwnDates(): void {
    $this->withScheduler();
    $when = $this->container->get('datetime.time')->getRequestTime() + 86400;
    foreach (range(1, 60) as $n) {
      Node::create(['type' => 'page', 'title' => "Other $n", 'status' => 1, 'unpublish_on' => $when + $n])->save();
    }
    $author = $this->createUser(['access content', 'schedule publishing of nodes']);
    foreach ([1, 2, 3] as $n) {
      Node::create(['type' => 'page', 'title' => "Mine $n", 'status' => 1, 'uid' => $author->id(), 'unpublish_on' => $when + 100 + $n])->save();
    }
    $service = $this->container->get('mcp_tools_scheduler.scheduler');
    $admin = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($author);
    foreach (['unpublish', 'all'] as $type) {
      $first = $service->getScheduledContent($type, 2)['data'];
      $this->assertSame(['Mine 1', 'Mine 2'], array_column($first['items'], 'title'), $type);
      $this->assertTrue($first['pagination']['has_more'], "$type: a third one waits.");
      $rest = $service->getScheduledContent($type, 2, 2)['data'];
      $this->assertSame(['Mine 3'], array_column($rest['items'], 'title'), $type);
      $this->assertFalse($rest['pagination']['has_more'], $type);
    }
    // One kind alone never said there was more, to anyone.
    $this->setCurrentUser($admin);
    $this->assertTrue($service->getScheduledContent('unpublish', 2)['data']['pagination']['has_more']);
    $this->assertFalse($service->getScheduledContent('unpublish', 63)['data']['pagination']['has_more']);
  }

  /**
   * The search for one's own dates ends, and says so only where it must.
   *
   * With as many dates as it looks through and not one more, it said that
   * there are more.
   */
  public function testTheSearchForOwnDatesEnds(): void {
    $this->withScheduler();
    $when = $this->container->get('datetime.time')->getRequestTime() + 86400;
    foreach (range(1, 4) as $n) {
      Node::create(['type' => 'page', 'title' => "Other $n", 'status' => 1, 'unpublish_on' => $when + $n])->save();
    }
    $author = $this->createUser(['access content', 'schedule publishing of nodes']);
    $this->setCurrentUser($author);
    $arguments = array_map($this->container->get(...), ['entity_type.manager', 'mcp_tools.access_manager', 'mcp_tools.audit_logger', 'datetime.time', 'config.factory', 'content_moderation.moderation_information', 'current_user']);
    $service = new class(...$arguments) extends SchedulerService {

      protected const SCANNED = 4;

    };
    $none = $service->getScheduledContent('unpublish', 2);
    $this->assertSame([[], FALSE], [$none['data']['items'] ?? NULL, $none['data']['pagination']['has_more'] ?? NULL], json_encode($none));

    Node::create(['type' => 'page', 'title' => 'Mine', 'status' => 1, 'uid' => $author->id(), 'unpublish_on' => $when + 100])->save();
    $this->assertSame('TOO_MANY', $service->getScheduledContent('unpublish', 2)['code'] ?? NULL);
  }

}
