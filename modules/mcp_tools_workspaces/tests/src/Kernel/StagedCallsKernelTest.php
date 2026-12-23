<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_workspaces\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tool\Tool\Invoker;
use Drupal\workspaces\Entity\Workspace;

/**
 * Tool calls write into the workspace the site names, not live.
 *
 * Plan E's second half: an AI session's content changes wait in a core
 * Workspace for a person to publish or discard. Config cannot be staged,
 * so our config tools are refused while staging; a workspace that is
 * named and gone stops the call.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_workspaces')]
final class StagedCallsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'taxonomy', 'workspaces', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_structure', 'mcp_tools_workspaces',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('workspace');
    $this->installSchema('node', ['node_access']);
    // Drupal 11 has a revision table beside it, Drupal 10 does not.
    $this->container->get('module_handler')->loadInclude('workspaces', 'install');
    $this->installSchema('workspaces', array_keys(workspaces_schema()));
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools', 'mcp_tools_workspaces']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    Workspace::create(['id' => 'stage', 'label' => 'Stage'])->save();
  }

  /**
   * Runs a tool through the policy every way in uses.
   */
  private function call(string $tool, array $values): object {
    $definition = $this->container->get('plugin.manager.tool')->getDefinition($tool);
    return $this->container->get('mcp_tools.tool_policy')->run($definition, $values, new Invoker('test'));
  }

  /**
   * The title of a node, in the live site or in a workspace.
   */
  private function title(int $nid, ?string $workspace = NULL): string {
    $load = function () use ($nid): string {
      $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
      return (string) Node::load($nid)->label();
    };
    return $workspace === NULL ? $load() : $this->container->get('workspaces.manager')->executeInWorkspace($workspace, $load);
  }

  /**
   * A staged write says where it went; a read and a live write do not.
   *
   * The answer was the tool's own ("Content updated"), so a model told its
   * user the change was live while it waited for a person.
   */
  public function testAStagedWriteSaysWhereItWent(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Live', 'status' => 1]);
    $node->save();
    $nid = (int) $node->id();
    $said = fn(object $invocation): string => McpToolsToolBase::plainMessage($invocation->getResult()->getMessage());

    $live = $said($this->call('mcp_update_content', ['nid' => $nid, 'updates' => ['title' => 'Live 2']]));
    $this->assertStringNotContainsString('workspace', $live);

    $this->config('mcp_tools_workspaces.settings')->set('workspace', 'stage')->save();
    $staged = $said($this->call('mcp_update_content', ['nid' => $nid, 'updates' => ['title' => 'Staged']]));
    $this->assertStringContainsString("workspace 'stage'", $staged);
    $this->assertStringContainsString('not on the live site', $staged);
    // In a workspace a load gives the workspace's version: the draft
    // sentence named the staged title as the live one.
    $this->assertStringNotContainsString('live one stays', $staged);

    $read = $said($this->call('mcp_tools_get_recent_content', []));
    $this->assertStringNotContainsString('workspace', $read);
  }

  /**
   * Content waits in the workspace; config is refused; a lost one stops.
   */
  public function testWritesWaitInTheWorkspace(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Live', 'status' => 1]);
    $node->save();
    $nid = (int) $node->id();
    $settings = $this->config('mcp_tools_workspaces.settings');

    // Not set: as without the module, the write goes live.
    $this->assertTrue($this->call('mcp_update_content', ['nid' => $nid, 'updates' => ['title' => 'Live 2']])->getResult()->isSuccess());
    $this->assertSame('Live 2', $this->title($nid));

    $settings->set('workspace', 'stage')->save();
    $result = $this->call('mcp_update_content', ['nid' => $nid, 'updates' => ['title' => 'Staged']])->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    $this->assertSame('Live 2', $this->title($nid), 'A staged change went live.');
    $this->assertSame('Staged', $this->title($nid, 'stage'));

    // Config cannot be staged: refused, nothing made.
    $refusal = $this->call('mcp_structure_create_vocabulary', ['id' => 'topics', 'label' => 'Topics']);
    $this->assertSame('staged', $refusal->reason ?? NULL);
    $this->assertStringContainsString("'stage'", $refusal->message);
    $this->assertNull(Vocabulary::load('topics'));

    // A workspace named and gone: the call stops, nothing goes live.
    $settings->set('workspace', 'gone')->save();
    try {
      $this->call('mcp_update_content', ['nid' => $nid, 'updates' => ['title' => 'Lost']]);
      $this->fail('A call ran with its workspace gone.');
    }
    catch (\RuntimeException $e) {
      $this->assertStringContainsString("'gone'", $e->getMessage());
    }
    $this->assertSame('Live 2', $this->title($nid));
  }

}
