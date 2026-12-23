<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_workspaces\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Service\LatestRevision;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\workspaces\Entity\Workspace;

/**
 * In Live, what another workspace stages is not the version to edit.
 *
 * Core's latest-revision lookups are not limited to a workspace in Live,
 * so the newest revision of a page staged in workspace B is B's. The tools
 * took it as the version to edit there; with a workflow the edit made B's
 * staged content live without B being published (local security review,
 * 2026-11-28). Core's own entity repository gives the live revision in
 * Live when Workspaces is on, and refuses an edit in Live of what a
 * workspace changes.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_workspaces')]
final class LiveBesideAWorkspaceKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'workspaces', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_workspaces',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('workspace');
    $this->installSchema('node', ['node_access']);
    $this->container->get('module_handler')->loadInclude('workspaces', 'install');
    $this->installSchema('workspaces', array_keys(workspaces_schema()));
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools', 'mcp_tools_workspaces']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    Workspace::create(['id' => 'b', 'label' => 'B'])->save();
  }

  /**
   * The lookup gives what is live, and an edit in Live leaves B's page.
   */
  public function testLiveIsLive(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Live', 'status' => 1]);
    $node->save();
    $nid = (int) $node->id();
    $manager = $this->container->get('workspaces.manager');
    $manager->executeInWorkspace('b', function () use ($nid): void {
      $storage = $this->container->get('entity_type.manager')->getStorage('node');
      $storage->resetCache();
      $staged = $storage->load($nid);
      $staged->setTitle('Staged in B');
      $staged->save();
    });
    $this->assertFalse($manager->hasActiveWorkspace());

    $found = LatestRevision::load($this->container->get('entity_type.manager'), 'node', $nid);
    $this->assertSame('Live', $found->label(), 'In Live the version found is what workspace B stages.');

    $result = $this->container->get('mcp_tools_content.content')->updateContent($nid, ['title' => 'Edited in Live']);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertNotSame('Staged in B', $storage->load($nid)->label(), "B's staged page went live: " . json_encode($result));
    $inB = $manager->executeInWorkspace('b', function () use ($storage, $nid): string {
      $storage->resetCache();
      return (string) $storage->load($nid)->label();
    });
    $this->assertSame('Staged in B', $inB, "An edit in Live changed what B stages.");
  }

}
