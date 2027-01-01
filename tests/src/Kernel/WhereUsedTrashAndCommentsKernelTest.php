<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Group;
use Drupal\comment\Entity\Comment;
use Drupal\comment\Tests\CommentTestTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * What goes with a delete where the trash keeps it, and comments.
 *
 * Two things the first version of WhereUsed said wrong. With the Trash
 * module a delete moves the page to the trash, and Drupal's hooks that
 * delete its menu links and comments are not run: the answer said that
 * they went. And a comment on another page that links to this page stays,
 * with a link to nowhere: no field of a comment was asked.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class WhereUsedTrashAndCommentsKernelTest extends KernelTestBase {

  use CommentTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'link', 'node', 'comment', 'menu_link_content', 'path', 'path_alias',
    'dblog', 'update', 'tool', 'mcp_tools', 'trash',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'comment', 'menu_link_content', 'path_alias'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('comment', ['comment_entity_statistics']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'comment', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->addDefaultCommentField('node', 'page');
    $this->createUser();
    $this->setUpCurrentUser([], [], TRUE);
  }

  /**
   * A comment on the page with this body.
   */
  private function comment(Node $on, string $subject, string $body): Comment {
    $comment = Comment::create([
      'entity_type' => 'node',
      'entity_id' => $on->id(),
      'field_name' => 'comment',
      'comment_type' => 'comment',
      'subject' => $subject,
      'comment_body' => ['value' => $body, 'format' => 'plain_text'],
      'status' => 1,
    ]);
    $comment->save();
    return $comment;
  }

  /**
   * Comments on the page go with it; a comment elsewhere that links stays.
   */
  public function testCommentsOnItAndCommentsThatLinkToIt(): void {
    $target = Node::create(['type' => 'page', 'title' => 'The target', 'status' => 1]);
    $target->save();
    $other = Node::create(['type' => 'page', 'title' => 'Another page', 'status' => 1]);
    $other->save();
    $this->comment($target, 'On the target', 'First.');
    $reply = $this->comment($target, 'A reply on the target', 'Second.');
    $this->comment($other, 'Elsewhere, with a link', '<a href="/node/' . $target->id() . '">the target</a>');

    $service = $this->container->get('mcp_tools.where_used');
    $this->assertSame(['comments' => 2], $service->goesWithIt($target));
    $usage = $service->of($target);
    $this->assertSame(['Elsewhere, with a link'], array_column($usage['items'], 'label'), 'A comment on another page that links to this one is not found, or a comment on this page is taken for a use: ' . json_encode($usage));
    $this->assertSame('comment', $usage['items'][0]['entity_type']);

    // And Drupal does delete the two.
    $target->delete();
    $this->container->get('entity_type.manager')->getStorage('comment')->resetCache();
    $this->assertCount(1, Comment::loadMultiple());
    $this->assertNull(Comment::load($reply->id()));
  }

  /**
   * Where the trash keeps the page, nothing goes with it.
   */
  #[IgnoreDeprecations]
  public function testNothingGoesWhereTheTrashKeepsIt(): void {
    $target = Node::create(['type' => 'page', 'title' => 'The target', 'status' => 1]);
    $target->save();
    $this->comment($target, 'On the target', 'First.');
    MenuLinkContent::create(['title' => 'To it', 'menu_name' => 'main', 'link' => ['uri' => 'entity:node/' . $target->id()]])->save();
    $service = $this->container->get('mcp_tools.where_used');
    $this->assertSame(['menu_links' => 1, 'comments' => 1], $service->goesWithIt($target));

    $this->config('trash.settings')->set('enabled_entity_types', ['node' => []])->save();
    $this->container->get('kernel')->rebuildContainer();
    $service = $this->container->get('mcp_tools.where_used');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $target = $storage->load($target->id());
    $this->assertSame([], $service->goesWithIt($target), 'With the trash on, the answer says that things went with the page.');
    $this->assertSame('', $service->left($target)['sentence']);

    // And they do stay: the page is in the trash, its link and comment are
    // where they were.
    $target->delete();
    $this->assertCount(1, MenuLinkContent::loadMultiple(), 'The Trash module deletes the menu links of a trashed page after all: goesWithIt() says nothing went.');
    $this->assertCount(1, Comment::loadMultiple());
  }

}
