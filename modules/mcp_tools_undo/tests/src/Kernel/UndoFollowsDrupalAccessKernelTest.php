<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_undo\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * An undo asks Drupal for each change it would put back.
 *
 * Undoing one's own call deleted what the call made whoever may delete it,
 * and put a setting back for anyone with the write scope. Each change asks
 * Drupal now (EntityAccess): delete for what was made, update for what was
 * changed, "administer site configuration" for a plain setting.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools_undo')]
final class UndoFollowsDrupalAccessKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'field_ui', 'text', 'filter', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_undo',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('mcp_tool_call');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'mcp_tools', 'mcp_tools_undo']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    // User 1 is neither of the users below.
    $this->createUser();
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write', 'admin'])->save();
  }

  /**
   * Runs a change as one tool call, and gives the call's id.
   */
  private function call(callable $change): string {
    $context = $this->container->get('mcp_tools.tool_call_context');
    $context->enter();
    try {
      $id = (string) $context->getCorrelationId();
      $change();
    }
    finally {
      $context->leave();
    }
    return $id;
  }

  /**
   * What a call made is deleted only by a user who may delete it.
   */
  public function testWhatWasMadeGoesOnlyForOneWhoMayDeleteIt(): void {
    $this->setCurrentUser($this->createUser(['access content', 'create page content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $nid = 0;
    $callId = $this->call(function () use (&$nid): void {
      $node = Node::create(['type' => 'page', 'title' => 'Made by the call']);
      $node->save();
      $nid = (int) $node->id();
    });
    $undo = $this->container->get('mcp_tools_undo.undo');

    $refused = $undo->undo($callId);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'An undo deleted content its user may not delete: ' . json_encode($refused));
    $this->assertStringContainsString('Nothing was undone', $refused['error']);
    $this->assertNotNull(Node::load($nid));

    $this->setCurrentUser($this->createUser(['access content', 'delete any page content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $done = $undo->undo($callId);
    $this->assertTrue($done['success'], json_encode($done));
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertNull(Node::load($nid));
  }

  /**
   * A plain setting is put back only by a user who may change it.
   */
  public function testASettingGoesBackOnlyForOneWhoMayChangeIt(): void {
    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $before = (string) $this->config('system.site')->get('name');
    $callId = $this->call(fn() => $this->config('system.site')->set('name', 'Changed by the call')->save());
    $undo = $this->container->get('mcp_tools_undo.undo');

    $refused = $undo->undo($callId);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'An undo put a setting back for a user who may not change it: ' . json_encode($refused));
    $this->assertSame('Changed by the call', $this->config('system.site')->get('name'));

    $this->setCurrentUser($this->createUser(['access content', 'administer site configuration']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $done = $undo->undo($callId);
    $this->assertTrue($done['success'], json_encode($done));
    $this->assertSame($before, $this->config('system.site')->get('name'));
  }

  /**
   * A change is put back only with the access to make it on the site.
   *
   * An unpublish is undone by setting the status back, which core keeps
   * for "administer nodes", and by going back to a revision, which needs
   * "revert revision". Edit access alone put it back (review of
   * 2026-12-05).
   */
  public function testAChangeIsPutBackOnlyWithTheAccessToMakeIt(): void {
    $this->setCurrentUser($this->createUser(['access content', 'administer nodes', 'bypass node access']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $node = Node::create(['type' => 'page', 'title' => 'Live', 'status' => 1]);
    $node->save();
    $callId = $this->call(function () use ($node): void {
      $node->setUnpublished();
      $node->setNewRevision(TRUE);
      $node->save();
    });
    $undo = $this->container->get('mcp_tools_undo.undo');

    $this->setCurrentUser($this->createUser(['access content', 'edit any page content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $refused = $undo->undo($callId);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'An unpublish was undone with edit access alone: ' . json_encode($refused));
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertFalse(Node::load($node->id())->isPublished());

    $this->setCurrentUser($this->createUser(['access content', 'edit any page content', 'administer nodes', 'revert page revisions']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $done = $undo->undo($callId);
    $this->assertTrue($done['success'], json_encode($done));
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertTrue(Node::load($node->id())->isPublished());
  }

  /**
   * What was deleted comes back, with its owner and dates, only for one
   * who may make it so.
   */
  public function testADeletedItemComesBackOnlyForOneWhoMayMakeItSo(): void {
    $owner = $this->createUser(['access content']);
    $this->setCurrentUser($this->createUser(['access content', 'administer nodes', 'bypass node access']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $node = Node::create(['type' => 'page', 'title' => 'Gone', 'status' => 1, 'uid' => $owner->id()]);
    $node->save();
    $nid = (int) $node->id();
    $callId = $this->call(fn() => $node->delete());
    $undo = $this->container->get('mcp_tools_undo.undo');

    $this->setCurrentUser($this->createUser(['access content', 'create page content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $refused = $undo->undo($callId);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'A deleted page came back with another owner and its dates for a user who may only make pages: ' . json_encode($refused));
    $this->assertNull(Node::load($nid));

    $this->setCurrentUser($this->createUser(['access content', 'create page content', 'administer nodes']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->assertTrue($undo->undo($callId)['success']);
    $this->assertSame((int) $owner->id(), (int) Node::load($nid)->getOwnerId());
  }

  /**
   * A deleted field comes back for one who may manage fields: a field has
   * no create access of its own, and was refused to everyone.
   */
  public function testADeletedFieldComesBackForOneWhoMayManageFields(): void {
    \Drupal\field\Entity\FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string'])->save();
    \Drupal\field\Entity\FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Note'])->save();
    $this->setCurrentUser($this->createUser(['access content', 'administer node fields']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $callId = $this->call(fn() => \Drupal\field\Entity\FieldConfig::loadByName('node', 'page', 'field_note')->delete());
    $undo = $this->container->get('mcp_tools_undo.undo');

    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->assertSame('ACCESS_DENIED', $undo->undo($callId)['code'] ?? NULL);

    $this->setCurrentUser($this->createUser(['access content', 'administer node fields']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $done = $undo->undo($callId);
    $this->assertTrue($done['success'], 'A deleted field could not be put back by one who may manage fields: ' . json_encode($done));
    $this->assertNotNull(\Drupal\field\Entity\FieldConfig::loadByName('node', 'page', 'field_note'));
  }

}
