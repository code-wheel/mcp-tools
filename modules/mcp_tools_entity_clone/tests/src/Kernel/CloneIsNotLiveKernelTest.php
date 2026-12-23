<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_entity_clone\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A clone is not live: in no language, and not by a workflow.
 *
 * The clone is made unpublished, for a person to look at first. That was
 * done for the page's first language only, so the clone of a page with a
 * translation was live in the other language. And where a workflow says
 * what is published, the clone kept the state "published" and went live.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_entity_clone')]
final class CloneIsNotLiveKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'language', 'workflows', 'content_moderation', 'entity_clone',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_entity_clone',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'language', 'content_moderation', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * The clone of a page with a translation is live in no language.
   */
  public function testEveryTranslationOfTheCloneIsUnpublished(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Source', 'status' => 1]);
    $node->addTranslation('fr', ['title' => 'La source', 'status' => 1]);
    $node->save();

    $result = $this->container->get('mcp_tools_entity_clone.entity_clone')->cloneEntity('node', $node->id());
    $this->assertTrue($result['success'], json_encode($result));
    $clone = Node::load($result['data']['clone_id']);
    $this->assertTrue($clone->hasTranslation('fr'), 'The clone no longer has the translation: this test no longer shows what it is for.');
    $this->assertFalse($clone->isPublished());
    $this->assertFalse($clone->getTranslation('fr')->isPublished(), 'The clone is live in French.');
    // And the source is as it was.
    $this->assertTrue(Node::load($node->id())->getTranslation('fr')->isPublished());
  }

  /**
   * Where a workflow says what is published, the clone is a draft.
   */
  public function testTheCloneOfModeratedContentIsADraft(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Source', 'moderation_state' => 'published']);
    $node->save();
    $this->assertTrue($node->isPublished());

    $result = $this->container->get('mcp_tools_entity_clone.entity_clone')->cloneEntity('node', $node->id());
    $this->assertTrue($result['success'], json_encode($result));
    $clone = Node::load($result['data']['clone_id']);
    $this->assertFalse($clone->isPublished(), 'The clone of a published article is live: the workflow published it.');
    $this->assertSame('draft', $clone->get('moderation_state')->value);
    $this->assertSame('unpublished', $result['data']['status']);
  }

}
