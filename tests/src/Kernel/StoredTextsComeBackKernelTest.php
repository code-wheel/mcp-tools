<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\file\Entity\File;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * What the site had comes back, whatever format it is in.
 *
 * A user without full_html may not write a text in it (see
 * TextFormatsAreAskedKernelTest). An undo, an older revision and a field's
 * default value bring a text that is not theirs, and Drupal's own forms
 * save it (review of the audit's fixes, 2026-12-29).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class StoredTextsComeBackKernelTest extends KernelTestBase {

  use RunsToolsTrait;
  use UserCreationTrait;

  private const OLD = ['value' => '<p>Ours</p>', 'format' => 'full_html'];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'file', 'filter', 'text', 'node', 'taxonomy', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_structure', 'mcp_tools_undo',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    mkdir($this->siteDirectory . '/private', 0775, TRUE);
    $this->container->get('kernel')->rebuildContainer();
    foreach (['user', 'node', 'taxonomy_term', 'file', 'mcp_tool_call'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'mcp_tools', 'mcp_tools_undo']);
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full HTML'])->save();
    FilterFormat::create(['format' => 'basic_html', 'name' => 'Basic HTML'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Body'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->createUser([], 'owner');
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.entity_access', TRUE)
      ->save();
    $this->setUpCurrentUser([], [
      'access content', 'administer nodes', 'edit any page content', 'delete any page content', 'create page content',
      'view page revisions', 'revert page revisions', 'edit terms in tags', 'delete terms in tags', 'create terms in tags',
      'use text format basic_html', 'mcp_tools use content', 'mcp_tools use structure', 'mcp_tools use undo',
    ]);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * Runs a change, or an undo, as one tool call.
   *
   * @return array{0: string, 1: mixed}
   *   The call's id and what the change gave.
   */
  private function call(callable $change): array {
    $context = $this->container->get('mcp_tools.tool_call_context');
    $context->enter();
    try {
      return [(string) $context->getCorrelationId(), $change()];
    }
    finally {
      $context->leave();
    }
  }

  /**
   * Undoes a call, as the undo tool does.
   */
  private function assertUndone(string $callId): void {
    [, $undone] = $this->call(fn() => $this->container->get('mcp_tools_undo.undo')->undo($callId));
    $this->assertTrue($undone['success'], json_encode($undone));
    foreach (['node', 'taxonomy_term'] as $type) {
      $this->container->get('entity_type.manager')->getStorage($type)->resetCache();
    }
  }

  /**
   * An administrator's page.
   */
  private function page(array $more = []): Node {
    $node = Node::create($more + ['type' => 'page', 'title' => 'Page', 'uid' => 1, 'status' => 1, 'body' => self::OLD]);
    $node->save();
    return $node;
  }

  /**
   * A deleted page comes back with its text.
   */
  public function testADeletedPage(): void {
    $nid = (int) $this->page()->id();
    [$callId] = $this->call(fn() => Node::load($nid)->delete());
    $this->assertNull(Node::load($nid));
    $this->assertUndone($callId);
    $this->assertSame(self::OLD, Node::load($nid)->get('body')->first()->getValue());
  }

  /**
   * A text that was replaced comes back, by an undo and by its revision.
   */
  public function testAReplacedText(): void {
    $node = $this->page();
    $nid = (int) $node->id();
    $first = (int) $node->getRevisionId();
    $replace = function () use ($nid): void {
      $node = Node::load($nid);
      $node->set('body', ['value' => '<p>Mine</p>', 'format' => 'basic_html']);
      $node->setNewRevision();
      $node->save();
    };
    [$callId] = $this->call($replace);
    $this->assertUndone($callId);
    $this->assertSame(self::OLD, Node::load($nid)->get('body')->first()->getValue());

    $this->call($replace);
    $result = $this->runTool('mcp_content_restore_revision', ['nid' => $nid, 'revision_id' => $first])->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame(self::OLD, Node::load($nid)->get('body')->first()->getValue());
  }

  /**
   * A term has no revision to go back to: its values are put back.
   */
  public function testATermsDescription(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Tag', 'description' => self::OLD]);
    $term->save();
    $tid = (int) $term->id();
    [$callId] = $this->call(function () use ($tid): void {
      $term = Term::load($tid);
      $term->set('description', ['value' => 'Mine', 'format' => 'basic_html']);
      $term->save();
    });
    $this->assertUndone($callId);
    $this->assertSame('full_html', Term::load($tid)->get('description')->format);
  }

  /**
   * A private file the page had comes back with the revision.
   */
  public function testAPrivateFileOfAnOlderRevision(): void {
    FieldStorageConfig::create(['field_name' => 'field_doc', 'entity_type' => 'node', 'type' => 'file'])->save();
    FieldConfig::create(['field_name' => 'field_doc', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Doc'])->save();
    file_put_contents('private://plan.txt', 'secret');
    $file = File::create(['uri' => 'private://plan.txt', 'uid' => 1, 'status' => 1]);
    $file->save();
    $nid = (int) $this->page(['field_doc' => ['target_id' => $file->id()]])->id();
    [$callId] = $this->call(function () use ($nid): void {
      $node = Node::load($nid);
      $node->set('field_doc', NULL);
      $node->setNewRevision();
      $node->save();
    });
    $this->assertUndone($callId);
    $this->assertSame((string) $file->id(), (string) Node::load($nid)->get('field_doc')->target_id);
  }

  /**
   * A new page has the text its field starts with.
   */
  public function testADefaultValue(): void {
    FieldConfig::loadByName('node', 'page', 'body')->setDefaultValue([self::OLD])->save();
    $result = $this->runTool('mcp_create_content', ['type' => 'page', 'title' => 'New'])->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    $nodes = Node::loadMultiple();
    $this->assertSame(self::OLD, end($nodes)->get('body')->first()->getValue());

    // And no other text in that format.
    $this->call(function (): void {
      $this->expectExceptionMessage('full_html');
      Node::create(['type' => 'page', 'title' => 'New', 'body' => ['value' => '<script>x()</script>', 'format' => 'full_html']])->save();
    });
  }

  /**
   * What is set after the text came back is the caller's own.
   */
  public function testATextChangedOnTheWay(): void {
    $node = $this->page();
    $old = (int) $node->getRevisionId();
    $node->set('body', ['value' => 'Newer', 'format' => 'basic_html']);
    $node->setNewRevision();
    $node->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->call(function () use ($storage, $old): void {
      $back = $storage->createRevision($storage->loadRevision($old));
      $back->set('body', ['value' => '<script>x()</script>', 'format' => 'full_html']);
      $this->expectExceptionMessage('full_html');
      $back->save();
    });
  }

}
