<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_jsonapi\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The JSON:API list shows the items the user may see, as core's does.
 *
 * It asked each item's field access and not the item's own: its query is
 * access checked, which leaves drafts in on a site without node grants,
 * and a reader got the whole text of every draft (audit of 1.0.0-beta43).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_jsonapi')]
final class ListOnlyWhatMayBeSeenKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'serialization', 'jsonapi',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_jsonapi',
  ];

  /**
   * A reader lists published content, and drafts are counted, not shown.
   */
  public function testAReaderSeesNoDrafts(): void {
    $this->readerSeesNoDrafts(TRUE);
  }

  /**
   * A reader lists, with access.entity_access as given.
   */
  private function readerSeesNoDrafts(bool $entityAccess): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('file');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools', 'mcp_tools_jsonapi']);
    $this->config('mcp_tools.settings')->set('access.entity_access', $entityAccess)->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->createUser();
    $author = $this->createUser(['access content']);
    Node::create(['type' => 'article', 'title' => 'Secret draft', 'status' => 0, 'uid' => $author->id()])->save();
    Node::create(['type' => 'article', 'title' => 'Out now', 'status' => 1, 'uid' => $author->id()])->save();
    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $service = $this->container->get('mcp_tools_jsonapi.service');

    $all = $service->listEntities('node');
    $this->assertTrue($all['success'], json_encode($all));
    $this->assertStringNotContainsString('Secret draft', json_encode($all['data']), 'A draft of another was listed: ' . json_encode($all['data']));
    $this->assertSame(1, $all['data']['not_shown']);
    $drafts = $service->listEntities('node', NULL, ['status' => 0]);
    $this->assertSame([], $drafts['data']['items']);
  }

  /**
   * The list asks each item's access as the get does, whatever the setting.
   *
   * The get of one item asks view access always; the list asked it only
   * where access.entity_access is on, and on an updated site that left it
   * off, every draft went out in full (review of the audit fixes).
   */
  public function testTheListAsksAsTheGetDoes(): void {
    $this->readerSeesNoDrafts(FALSE);
  }

  /**
   * A filter does not tell whether a draft with that title exists.
   */
  public function testAFilterDoesNotTellOfDrafts(): void {
    $this->readerSeesNoDrafts(TRUE);
    $service = $this->container->get('mcp_tools_jsonapi.service');
    $counts = static fn(array $filters): array => array_intersect_key($service->listEntities('node', NULL, $filters)['data'], ['total' => 1, 'not_shown' => 1]);
    $this->assertSame($counts(['title' => 'No such page']), $counts(['title' => 'Secret draft']), 'The count told of a draft.');
    $this->assertSame(1, $counts(['title' => 'Out now'])['total']);
    $this->setCurrentUser($this->createUser(['access content', 'bypass node access']));
    $this->assertSame(1, $counts(['title' => 'Secret draft'])['total']);
  }

}
