<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_content\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A change made by a tool says who made it and when, as a form's does.
 *
 * Drupal's forms put the user and the time on each new revision. Most
 * tools did not: the revision carried the author and the date of the one
 * before, so the history named the wrong person. And Drupal takes the
 * "changed" time from the request, which a long STDIO session kept from
 * its start: an update an hour in was dated an hour back. Each call now
 * starts with the request time of now (found 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_content')]
final class RevisionStampKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content',
  ];

  /**
   * When the test began, by the clock.
   */
  private int $began;

  /**
   * The request time of a session that began an hour ago.
   */
  private int $sessionStart;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->began = time();
    $this->sessionStart = $this->began - 3600;
  }

  /**
   * The request time of a server that began an hour ago, from here on.
   */
  private function anHourIntoTheSession(): void {
    $this->container->get('request_stack')->getCurrentRequest()->server->set('REQUEST_TIME', $this->sessionStart);
    // Drupal 10's kernel tests give the clock no request: it reads this.
    $_SERVER['REQUEST_TIME'] = $this->sessionStart;
  }

  /**
   * Runs a tool through Tool API, as a call does.
   */
  private function call(string $id, array $input): void {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach ($input as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $this->anHourIntoTheSession();
    $tool->execute();
    $this->assertTrue($tool->getResult()->isSuccess(), (string) $tool->getResult()->getMessage());
  }

  /**
   * The revision is the acting user's and of now; so is the changed time.
   */
  public function testAnUpdateSaysWhoAndWhen(): void {
    // The first user is uid 1; the author made the page long ago.
    $this->createUser();
    $author = $this->createUser();
    $node = Node::create(['type' => 'page', 'title' => 'Before', 'uid' => $author->id(), 'created' => 1000, 'changed' => 1000, 'revision_timestamp' => 1000, 'revision_uid' => $author->id()]);
    $node->save();
    $editor = $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $this->call('mcp_update_content', ['nid' => (int) $node->id(), 'updates' => ['title' => 'After']]);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $now = $storage->load($node->id());
    $this->assertSame('After', $now->getTitle());
    $this->assertSame((int) $editor->id(), (int) $now->getRevisionUserId(), 'The revision names the author of the one before.');
    $this->assertGreaterThanOrEqual($this->began, (int) $now->getRevisionCreationTime(), 'The revision has the date of the one before.');
    $this->assertGreaterThanOrEqual($this->began, (int) $now->getChangedTime(), 'The changed time is the session\'s start, not now.');
    $this->assertSame((int) $author->id(), (int) $now->getOwnerId(), 'The owner changed.');
    $this->assertSame(1000, (int) $now->getCreatedTime());
  }

  /**
   * A publish and an unpublish are stamped too.
   */
  public function testAPublishSaysWhoAndWhen(): void {
    $this->createUser();
    $author = $this->createUser();
    $node = Node::create(['type' => 'page', 'title' => 'Page', 'status' => 1, 'uid' => $author->id(), 'changed' => 1000, 'revision_timestamp' => 1000, 'revision_uid' => $author->id()]);
    $node->save();
    $editor = $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $this->call('mcp_publish_content', ['nid' => (int) $node->id(), 'publish' => FALSE]);

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $now = $storage->load($node->id());
    $this->assertFalse($now->isPublished());
    $this->assertSame((int) $editor->id(), (int) $now->getRevisionUserId());
    $this->assertGreaterThanOrEqual($this->began, (int) $now->getRevisionCreationTime());
    $this->assertGreaterThanOrEqual($this->began, (int) $now->getChangedTime());
  }

  /**
   * A save outside a tool call is left as Drupal makes it.
   */
  public function testASaveOutsideAToolCallIsLeftAlone(): void {
    $this->createUser();
    $author = $this->createUser();
    $node = Node::create(['type' => 'page', 'title' => 'Before', 'uid' => $author->id(), 'changed' => 1000, 'revision_timestamp' => 1000, 'revision_uid' => $author->id()]);
    $node->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->anHourIntoTheSession();
    $node->setTitle('After');
    $node->setNewRevision(TRUE);
    $node->save();
    $this->assertSame((int) $author->id(), (int) $node->getRevisionUserId(), 'A save of the site\'s own was stamped.');
    $this->assertSame($this->sessionStart, (int) $node->getChangedTime());
  }

}
