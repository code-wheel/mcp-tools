<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_undo\Kernel;

use Drupal\Core\Config\ConfigEvents;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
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
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_undo')]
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
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Note'])->save();
    $this->setCurrentUser($this->createUser(['access content', 'administer node fields']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $callId = $this->call(fn() => FieldConfig::loadByName('node', 'page', 'field_note')->delete());
    $undo = $this->container->get('mcp_tools_undo.undo');

    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->assertSame('ACCESS_DENIED', $undo->undo($callId)['code'] ?? NULL);

    $this->setCurrentUser($this->createUser(['access content', 'administer node fields']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $done = $undo->undo($callId);
    $this->assertTrue($done['success'], 'A deleted field could not be put back by one who may manage fields: ' . json_encode($done));
    $this->assertNotNull(FieldConfig::loadByName('node', 'page', 'field_note'));
  }

  /**
   * A role's permissions come back only as the role tools give them.
   *
   * The structure tools never give "administer users" and do not raise a
   * connection's own role; an undo of a revoke gave either back to anyone
   * who may edit roles (audit of 1.0.0-beta43).
   */
  public function testPermissionsComeBackOnlyAsTheyAreGiven(): void {
    $role = Role::create(['id' => 'editor', 'label' => 'Editor']);
    $role->grantPermission('administer users')->grantPermission('access content')->save();
    $callId = $this->call(fn() => Role::load('editor')->revokePermission('administer users')->revokePermission('access content')->save());
    $this->setCurrentUser($this->createUser(['access content', 'administer permissions']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $undo = $this->container->get('mcp_tools_undo.undo');

    // Without the structure tools, no permission comes back by a tool.
    $refused = $undo->undo($callId);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'An undo gave a role back "administer users": ' . json_encode($refused));
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    $this->assertFalse(Role::load('editor')->hasPermission('administer users'));

    // With them, by their rules: "administer users" is never given.
    $this->enableModules(['mcp_tools_structure']);
    // The container is new: so are the scopes.
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $refused = $this->container->get('mcp_tools_undo.undo')->undo($callId);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, json_encode($refused));
    $this->assertStringContainsString('administer users', $refused['error']);
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    $this->assertFalse(Role::load('editor')->hasPermission('administer users'));

    // A role whose permissions the tools give comes back.
    Role::create(['id' => 'writer', 'label' => 'Writer'])->grantPermission('access content')->save();
    $callId = $this->call(fn() => Role::load('writer')->revokePermission('access content')->save());
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $done = $this->container->get('mcp_tools_undo.undo')->undo($callId);
    $this->assertTrue($done['success'], json_encode($done));
  }

  /**
   * A user's roles come back only as the user tools give them.
   *
   * The connection's own account does not get back a role with more than
   * it has: a call took a role off it, and an undo raised it again (audit
   * of 1.0.0-beta43).
   */
  public function testTheOwnAccountGetsNoRoleBackAboveItself(): void {
    Role::create(['id' => 'boss', 'label' => 'Boss'])->grantPermission('administer site configuration')->save();
    $me = $this->createUser(['access content', 'administer users', 'administer permissions']);
    $me->addRole('boss');
    $me->save();
    $callId = $this->call(function () use ($me): void {
      $me->removeRole('boss');
      $me->save();
    });
    $me = User::load($me->id());
    $this->setCurrentUser($me);
    $this->assertFalse($me->hasPermission('administer site configuration'));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $refused = $this->container->get('mcp_tools_undo.undo')->undo($callId);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'An undo gave the connection\'s own account a role above it: ' . json_encode($refused));
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $this->assertNotContains('boss', User::load($me->id())->getRoles());
  }

  /**
   * A person who undoes on the site is held to Drupal's own access.
   *
   * The role tools' rules were put on the undo of the tool calls page too:
   * a person who may administer permissions was refused putting back a
   * permission a call took away (review of the audit fixes).
   */
  public function testAPersonOnTheSiteIsHeldToDrupal(): void {
    $role = Role::create(['id' => 'editor', 'label' => 'Editor']);
    $role->grantPermission('administer menu')->save();
    $callId = $this->call(fn() => Role::load('editor')->revokePermission('administer menu')->save());
    $this->setCurrentUser($this->createUser(['access content', 'administer permissions']));
    $done = $this->container->get('mcp_tools_undo.undo')->undo($callId, TRUE);
    $this->assertTrue($done['success'], 'A person was refused the undo of a revoke: ' . json_encode($done));
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    $this->assertTrue(Role::load('editor')->hasPermission('administer menu'));
  }

  /**
   * An administrator role does not come back by an undo.
   *
   * It lists no permission of its own, so it looked like one that adds
   * nothing; the user tools never give one (audit before 1.0.0).
   */
  public function testAnAdministratorRoleDoesNotComeBack(): void {
    Role::create(['id' => 'chief', 'label' => 'Chief', 'is_admin' => TRUE])->save();
    $me = $this->createUser(['access content', 'administer users']);
    $other = $this->createUser(['access content']);
    foreach ([$me, $other] as $account) {
      $account->addRole('chief');
      $account->save();
      $callId = $this->call(function () use ($account): void {
        $account->removeRole('chief');
        $account->save();
      });
      $actor = $account === $me ? User::load($me->id()) : $this->createUser(['access content', 'administer users', 'administer permissions']);
      $this->setCurrentUser($actor);
      $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
      $refused = $this->container->get('mcp_tools_undo.undo')->undo($callId);
      $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
      $this->assertNotContains('chief', User::load($account->id())->getRoles(), 'An undo gave an administrator role back: ' . json_encode($refused));
      $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL);
    }
  }

  /**
   * An undo that breaks halfway says what it put back, and is logged.
   */
  public function testAnUndoThatBreaksHalfwaySaysSo(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Before']);
    $node->save();
    $callId = $this->call(function () use ($node): void {
      $this->config('system.site')->set('name', 'Changed by the call')->save();
      $node->setTitle('Changed by the call')->save();
    });
    $this->setCurrentUser($this->createUser(['access content', 'bypass node access', 'administer site configuration']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->container->get('event_dispatcher')->addListener(ConfigEvents::SAVE, static function (): void {
      throw new \RuntimeException('The disk is full.');
    });
    $result = $this->container->get('mcp_tools_undo.undo')->undo($callId);
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('The disk is full.', $result['error']);
    $this->assertSame(1, $result['undone_count'] ?? NULL, json_encode($result));
    $lines = $this->container->get('database')->select('watchdog', 'w')->fields('w', ['variables'])->condition('type', 'mcp_tools')->execute()->fetchCol();
    $this->assertStringContainsString('undo_call', implode("\n", $lines), 'An undo that broke left no line in the audit log.');
  }

  /**
   * Which settings another account changed is for "view mcp tool calls".
   */
  public function testTheListNamesAnothersSettingsOnlyToWhoMayViewTheCalls(): void {
    $maker = $this->createUser(['access content']);
    $this->setCurrentUser($maker);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->call(fn() => $this->config('system.site')->set('name', 'Changed by the call')->save());
    $changes = fn(): string => json_encode($this->container->get('mcp_tools_undo.undo')->recent(5)['data']['calls']);
    $this->assertStringContainsString('system.site', $changes(), 'Its own.');
    $this->setCurrentUser($this->createUser(['access content']));
    $this->assertStringNotContainsString('system.site', $changes());
    $this->assertStringContainsString('not shown', $changes());
    $this->setCurrentUser($this->createUser(['access content', 'view mcp tool calls']));
    $this->assertStringContainsString('system.site', $changes());
  }

  /**
   * The question before an undo names a powerful role it gives back.
   */
  public function testTheQuestionNamesARoleThatComesBack(): void {
    Role::create(['id' => 'power', 'label' => 'Power', 'permissions' => ['administer users']])->save();
    Role::create(['id' => 'plain', 'label' => 'Plain', 'permissions' => ['access content']])->save();
    $ann = $this->createUser([], 'ann');
    $ann->addRole('power')->addRole('plain')->save();
    $this->setCurrentUser($this->createUser(['administer users', 'administer permissions', 'access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $take = fn(string $role): string => $this->call(function () use ($ann, $role): void {
      User::load($ann->id())->removeRole($role)->save();
    });
    $question = fn(string $id): string => (string) $this->container->get('plugin.manager.tool')->createInstance('mcp_undo_call')->reasonToAsk(['call_id' => $id]);
    $this->assertStringNotContainsString('would get', $question($take('plain')));
    $asked = $question($take('power'));
    $this->assertStringContainsString('"power" (administer users)', $asked);
    $this->assertStringContainsString('ID ' . $ann->id(), $asked);
    $this->assertStringContainsString('This undoes every change', $question('no such call'));
  }

}
