<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The tools that delete content say what the delete leaves behind.
 *
 * Drupal deletes a page that other pages point at and says nothing, and it
 * deletes the page's menu links and aliases with it. The media delete said
 * so since 1.0.0-beta38. The content delete, the batch delete and the
 * JSON:API delete did not: in the answer, and in the question a person is
 * asked before.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class DeletesSayWhatTheyLeaveKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'file', 'link', 'node', 'taxonomy', 'menu_link_content', 'path', 'path_alias',
    'serialization', 'jsonapi', 'dblog', 'update', 'tool',
    'mcp_tools', 'mcp_tools_content', 'mcp_tools_batch', 'mcp_tools_jsonapi',
  ];

  /**
   * The page that is deleted.
   */
  private Node $target;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term', 'menu_link_content', 'path_alias'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools', 'mcp_tools_jsonapi']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'node']])->save();
    FieldConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Related'])->save();
    $this->createUser();
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);

    $this->target = $this->page('The target');
    $this->page('Points at it', ['field_related' => $this->target->id()]);
    $this->page('A hidden page that points at it', ['field_related' => $this->target->id(), 'status' => 0]);
    MenuLinkContent::create(['title' => 'To it', 'menu_name' => 'main', 'link' => ['uri' => 'entity:node/' . $this->target->id()]])->save();
    PathAlias::create(['path' => '/node/' . $this->target->id(), 'alias' => '/the-target'])->save();
  }

  /**
   * A page with these values.
   */
  private function page(string $title, array $values = []): Node {
    $node = Node::create($values + ['type' => 'page', 'title' => $title, 'status' => 1]);
    $node->save();
    return $node;
  }

  /**
   * What the answer of a delete of the target has to say.
   */
  private function assertSaysWhatItLeaves(array $result, string $tool): void {
    $this->assertTrue($result['success'], "$tool: " . json_encode($result));
    $data = $result['data'];
    $this->assertSame(2, $data['used_by_count'] ?? NULL, "$tool does not count what pointed at the page: " . json_encode($data));
    $titles = array_column($data['used_by'], 'label');
    sort($titles);
    $this->assertSame(['A hidden page that points at it', 'Points at it'], $titles);
    $this->assertSame(['menu_links' => 1, 'path_aliases' => 1], $data['goes_with_it'] ?? NULL, "$tool does not say what went with the page.");
    $message = (string) ($data['message'] ?? $result['message'] ?? '');
    $this->assertStringContainsString('2 pieces of content', $message);
    $this->assertStringContainsString('1 menu link and 1 path alias', $message);
  }

  /**
   * The content delete, and its question.
   */
  public function testTheContentDelete(): void {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_delete_content');
    $reason = $tool->reasonToAsk(['nid' => (int) $this->target->id(), 'confirm_delete_all' => TRUE]);
    $this->assertIsString($reason, 'The question before a delete says nothing of what uses the page.');
    $this->assertStringContainsString('The target', $reason);
    $this->assertStringContainsString('Points at it', $reason);
    $this->assertStringContainsString('1 menu link and 1 path alias', $reason);
    // One language of a page: the page stays, and nothing is left behind.
    $this->assertNull($tool->reasonToAsk(['nid' => (int) $this->target->id(), 'language' => 'de']));
    // A page nothing uses and nothing goes with: the plain question.
    $this->assertNull($tool->reasonToAsk(['nid' => (int) $this->page('Alone')->id(), 'confirm_delete_all' => TRUE]));

    $this->assertSaysWhatItLeaves($this->container->get('mcp_tools_content.content')->deleteContent((int) $this->target->id(), NULL, TRUE), 'mcp_delete_content');
  }

  /**
   * The question tells nothing to a user the delete would refuse.
   */
  public function testTheQuestionIsForWhoMayDelete(): void {
    $this->config('mcp_tools.settings')->set('access.entity_access', TRUE)->save();
    $this->setUpCurrentUser([], ['mcp_tools use content', 'mcp_tools use jsonapi', 'access content']);
    $tools = $this->container->get('plugin.manager.tool');
    $this->assertNull($tools->createInstance('mcp_delete_content')->reasonToAsk(['nid' => (int) $this->target->id(), 'confirm_delete_all' => TRUE]));
    $this->assertNull($tools->createInstance('mcp_jsonapi_delete_entity')->reasonToAsk(['entity_type' => 'node', 'uuid' => $this->target->uuid()]));
    $this->assertNull($tools->createInstance('mcp_batch_delete_content')->reasonToAsk(['ids' => [(int) $this->target->id()], 'force' => TRUE]));

    // One who may delete it, and may not see the hidden page: it is counted
    // and not named.
    $this->setUpCurrentUser([], ['mcp_tools use content', 'access content', 'delete any page content']);
    $reason = (string) $tools->createInstance('mcp_delete_content')->reasonToAsk(['nid' => (int) $this->target->id(), 'confirm_delete_all' => TRUE]);
    $this->assertStringContainsString('2 pieces of content (1 of them you may not see)', $reason);
    $this->assertStringNotContainsString('hidden page', $reason);
  }

  /**
   * The JSON:API question names nothing the JSON:API delete refuses.
   *
   * The delete has rules of its own: writing can be off, a type can be
   * left out, and it asks Drupal whether this user may delete, whatever
   * the site set for the other tools. The question is asked before the
   * delete, and named the content and what uses it all the same.
   */
  public function testTheJsonApiQuestionKeepsTheToolsRules(): void {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_jsonapi_delete_entity');
    $arguments = ['entity_type' => 'node', 'uuid' => $this->target->uuid()];
    $this->assertIsString($tool->reasonToAsk($arguments));

    $settings = $this->config('mcp_tools_jsonapi.settings');
    $settings->set('allow_write_operations', FALSE)->save();
    $this->assertNull($tool->reasonToAsk($arguments), 'With writing off for JSON:API the question still names the page.');
    $settings->set('allow_write_operations', TRUE)->set('allowed_entity_types', ['taxonomy_term'])->save();
    $this->assertNull($tool->reasonToAsk($arguments), 'A type the JSON:API tools do not take is named in the question.');
    $settings->set('allowed_entity_types', [])->save();

    // The tools do not follow entity access on this site. The JSON:API
    // delete asks Drupal all the same, and so does its question.
    $this->config('mcp_tools.settings')->set('access.entity_access', FALSE)->save();
    $this->setUpCurrentUser([], ['mcp_tools use jsonapi', 'access content']);
    $this->assertNull($tool->reasonToAsk($arguments), 'A user who may not delete the page is told what uses it.');
    $account = $this->setUpCurrentUser([], ['mcp_tools use jsonapi', 'access content']);
    $this->assertNull($tool->reasonToAsk(['entity_type' => 'user', 'uuid' => $account->uuid()]), 'The question names a user account.');
  }

  /**
   * The JSON:API delete, and its question.
   */
  public function testTheJsonApiDelete(): void {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_jsonapi_delete_entity');
    $reason = $tool->reasonToAsk(['entity_type' => 'node', 'uuid' => $this->target->uuid()]);
    $this->assertIsString($reason, 'The question before a JSON:API delete says nothing of what uses the page.');
    $this->assertStringContainsString('Points at it', $reason);
    $this->assertNull($tool->reasonToAsk(['entity_type' => 'node', 'uuid' => 'no-such-uuid']));

    $this->assertSaysWhatItLeaves($this->container->get('mcp_tools_jsonapi.service')->deleteEntity('node', $this->target->uuid()), 'mcp_jsonapi_delete_entity');
  }

  /**
   * The batch delete: a count for each page, from what points at it.
   */
  public function testTheBatchDelete(): void {
    $alone = $this->page('Alone');
    $ids = [(int) $this->target->id(), (int) $alone->id()];
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_batch_delete_content');
    $reason = $tool->reasonToAsk(['ids' => $ids, 'force' => TRUE]);
    $this->assertIsString($reason, 'The question before a batch delete says nothing of what points at the pages.');
    $this->assertStringContainsString('1 of these 2', $reason);
    $this->assertStringContainsString('not links in text', $reason);
    $this->assertNull($tool->reasonToAsk(['ids' => [(int) $alone->id()], 'force' => TRUE]));
    // Without force a published page is not deleted, and the question does
    // not say that it would be.
    $this->assertNull($tool->reasonToAsk(['ids' => $ids, 'force' => FALSE]), 'The question names pages the call will not delete.');
    // The same id twice is one page.
    $this->assertStringContainsString('This deletes 2 pages', (string) $tool->reasonToAsk(['ids' => array_merge($ids, $ids), 'force' => TRUE]));

    // A count of none is of reference fields only, and the answer says so.
    $third = $this->page('Third');
    $none = $this->container->get('mcp_tools_batch.batch')->deleteMultipleContent([(int) $third->id()], TRUE);
    $this->assertStringContainsString('links in text are not looked for', $none['data']['message']);

    $result = $this->container->get('mcp_tools_batch.batch')->deleteMultipleContent($ids, TRUE);
    $this->assertTrue($result['success'], json_encode($result));
    $deleted = array_column($result['data']['deleted'], NULL, 'nid');
    $this->assertSame(2, $deleted[$this->target->id()]['used_by_count'] ?? NULL, 'The batch delete does not count what pointed at a page: ' . json_encode($result['data']['deleted']));
    $this->assertSame(0, $deleted[$alone->id()]['used_by_count']);
    $this->assertStringContainsString('1 of the deleted pages', $result['data']['message']);
  }

}
