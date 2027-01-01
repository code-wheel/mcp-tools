<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Database\Database;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use Drupal\tool\Tool\Invoker;
use Drupal\user\RoleInterface;

/**
 * Content in a group of the Group module stays the group's, through MCP too.
 *
 * Group (drupal/group) decides who sees and changes content by membership:
 * a node in a group is forbidden to someone outside it, whatever site-wide
 * permissions they hold. A tool that reads or changes content must hold to
 * that, or a client of someone outside the group reads it through MCP.
 * Each tool here is called as such a person, with every site-wide
 * permission for content; a member of the group is the control.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class GroupModuleAccessKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'options', 'file', 'serialization', 'jsonapi',
    'entity', 'flexible_permissions', 'group', 'gnode',
    'update', 'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_jsonapi',
  ];

  /**
   * The node in the group, and the one that is not.
   */
  private Node $secret;

  /**
   * The open node.
   */
  private Node $open;

  /**
   * Someone outside the group, and a member.
   */
  private User $outsider;

  /**
   * A member of the group.
   */
  private User $member;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    if (!class_exists('Drupal\group\Entity\Group')) {
      $this->markTestSkipped('Needs the Group module (drupal/group) on the site.');
    }
    parent::setUp();
    // Drupal's PostgreSQL driver wraps a select in a savepoint of one name,
    // and Group 3.3 runs a query inside another's access alter when it saves
    // a membership: "A transaction named mimic_implicit_commit is already in
    // use". Between core and Group, on any PostgreSQL site with Group; the
    // other databases run this.
    if (Database::getConnection()->driver() === 'pgsql') {
      $this->markTestSkipped('Group 3.3 cannot add a member on PostgreSQL (mimic_implicit_commit, core and Group).');
    }
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('group');
    $this->installEntitySchema('group_relationship');
    $this->installEntitySchema('group_config_wrapper');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'filter', 'node', 'group', 'mcp_tools']);
    // A delete that is refused is refused for Group's access, not for want
    // of a person's yes.
    $this->config('mcp_tools.settings')->set('access.confirm_destructive_tools', FALSE)->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    $etm = $this->container->get('entity_type.manager');
    $etm->getStorage('group_type')->create(['id' => 'club', 'label' => 'Club', 'creator_membership' => FALSE, 'creator_wizard' => FALSE])->save();
    $relationships = $etm->getStorage('group_relationship_type');
    $relationships->save($relationships->createFromPlugin($etm->getStorage('group_type')->load('club'), 'group_node:article'));
    // Members see and change the club's articles.
    $etm->getStorage('group_role')->create([
      'id' => 'club-member',
      'label' => 'Member',
      'group_type' => 'club',
      'scope' => 'insider',
      'global_role' => RoleInterface::AUTHENTICATED_ID,
      'permissions' => ['view group_node:article entity', 'update any group_node:article entity', 'delete any group_node:article entity', 'view group'],
    ])->save();

    // User 1 first: neither of the two is it.
    User::create(['uid' => 1, 'name' => 'first', 'status' => 1])->save();
    $site = ['access content', 'edit any article content', 'delete any article content', 'view all revisions', 'mcp_tools use content', 'mcp_tools use jsonapi'];
    $etm->getStorage('user_role')->create(['id' => 'editor', 'label' => 'Editor', 'permissions' => $site])->save();
    $this->outsider = User::create(['name' => 'outsider', 'status' => 1, 'roles' => ['editor']]);
    $this->outsider->save();
    $this->member = User::create(['name' => 'member', 'status' => 1, 'roles' => ['editor']]);
    $this->member->save();

    $this->secret = Node::create(['type' => 'article', 'title' => 'Secret plan', 'uid' => 1, 'status' => 1]);
    $this->secret->save();
    $this->open = Node::create(['type' => 'article', 'title' => 'Open notes', 'uid' => 1, 'status' => 1]);
    $this->open->save();
    $club = $etm->getStorage('group')->create(['type' => 'club', 'label' => 'The club']);
    $club->save();
    $club->addRelationship($this->secret, 'group_node:article');
    $club->addMember($this->member);
    $this->container->get('current_user')->setAccount($this->outsider);
  }

  /**
   * Runs a tool as the current user, through the site's rules.
   *
   * @return array{0: bool, 1: string}
   *   Whether it succeeded, and its message and data as text.
   */
  private function call(string $tool, array $input): array {
    $definition = $this->container->get('plugin.manager.tool')->getDefinition($tool);
    $outcome = $this->container->get('mcp_tools.tool_policy')->run($definition, $input, new Invoker('php'));
    if ($outcome instanceof ToolRefusal) {
      return [FALSE, $outcome->message];
    }
    $result = $outcome->getResult();
    return [$result->isSuccess(), (string) $result->getMessage() . ' ' . json_encode($result->getContextValues())];
  }

  /**
   * Search and the recent list leave out what the group keeps.
   */
  #[IgnoreDeprecations]
  public function testListsLeaveTheGroupsContentOut(): void {
    [, $search] = $this->call('mcp_tools_search_content', ['query' => 'plan']);
    $this->assertStringNotContainsString('Secret plan', $search);
    [, $search] = $this->call('mcp_tools_search_content', ['query' => 'notes']);
    $this->assertStringContainsString('Open notes', $search, 'The search found nothing at all.');

    [, $recent] = $this->call('mcp_tools_get_recent_content', ['limit' => 10]);
    $this->assertStringContainsString('Open notes', $recent);
    $this->assertStringNotContainsString('Secret plan', $recent);

    [, $list] = $this->call('mcp_jsonapi_list_entities', ['entity_type' => 'node', 'bundle' => 'article']);
    $this->assertStringNotContainsString('Secret plan', $list);

    // A member finds it.
    $this->container->get('current_user')->setAccount($this->member);
    [, $search] = $this->call('mcp_tools_search_content', ['query' => 'plan']);
    $this->assertStringContainsString('Secret plan', $search, 'Group did not let a member see it: the test proves nothing.');
  }

  /**
   * One item: read, revisions, change and delete are refused.
   */
  #[IgnoreDeprecations]
  public function testTheGroupsContentIsNotReadOrChanged(): void {
    [$read, $said] = $this->call('mcp_jsonapi_get_entity', ['entity_type' => 'node', 'uuid' => $this->secret->uuid()]);
    $this->assertFalse($read, $said);
    $this->assertStringNotContainsString('Secret plan', $said);

    // The history gives what Drupal's own history page gives with Group:
    // Drupal grants "view all revisions" on the permission alone, and Group
    // does not check it. Dates and authors, no titles.
    [, $said] = $this->call('mcp_content_list_revisions', ['nid' => (int) $this->secret->id()]);
    $this->assertStringNotContainsString('Secret plan', $said);
    [$compared, $said] = $this->call('mcp_content_compare_revisions', ['nid' => (int) $this->secret->id(), 'from' => (int) $this->secret->getRevisionId(), 'to' => (int) $this->secret->getRevisionId()]);
    $this->assertFalse($compared, $said);
    $this->assertStringNotContainsString('Secret plan', $said);

    [$updated, $said] = $this->call('mcp_update_content', ['nid' => (int) $this->secret->id(), 'updates' => ['title' => 'Taken']]);
    $this->assertFalse($updated, $said);
    $this->assertStringContainsString('may not', $said);
    [$deleted, $said] = $this->call('mcp_delete_content', ['nid' => (int) $this->secret->id(), 'confirm_delete_all' => TRUE]);
    $this->assertFalse($deleted, $said);
    $this->assertStringContainsString('may not', $said);
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame('Secret plan', Node::load($this->secret->id())?->label());

    // A member may.
    $this->container->get('current_user')->setAccount($this->member);
    [$updated, $said] = $this->call('mcp_update_content', ['nid' => (int) $this->secret->id(), 'updates' => ['title' => 'Revised plan']]);
    $this->assertTrue($updated, $said);
  }

}
