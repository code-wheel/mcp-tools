<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_entity_clone\Kernel;

use Drupal\filter\Entity\FilterFormat;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Drupal\menu_link_content\Entity\MenuLinkContent;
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

  /**
   * A menu link has "enabled" for its status: its clone is not in the menu.
   */
  public function testTheCloneOfAMenuLinkIsNotInTheMenu(): void {
    $this->enableModules(['link', 'menu_link_content']);
    $this->installEntitySchema('menu_link_content');
    $link = MenuLinkContent::create(['title' => 'About', 'menu_name' => 'main', 'link' => ['uri' => 'internal:/'], 'enabled' => 1]);
    $link->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $result = $this->container->get('mcp_tools_entity_clone.entity_clone')->cloneEntity('menu_link_content', $link->id());
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertTrue(MenuLinkContent::load($link->id())->isEnabled());
    $this->assertFalse(MenuLinkContent::load((int) $link->id() + 1)->isEnabled(), 'The clone of a menu link was live at once.');
    $this->assertSame('unpublished', $result['data']['status']);
  }

  /**
   * A copy has the text as it was, also in a format its maker may not use.
   */
  public function testATextInAFormatOfAnAdministrator(): void {
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full HTML'])->save();
    FieldStorageConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'type' => 'text_long'])->save();
    FieldConfig::create(['field_name' => 'body', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Body'])->save();
    FieldStorageConfig::create(['field_name' => 'field_more', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'node']])->save();
    FieldConfig::create(['field_name' => 'field_more', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'More'])->save();
    $text = ['value' => '<p>Ours</p>', 'format' => 'full_html'];
    $more = Node::create(['type' => 'page', 'title' => 'More', 'uid' => 1, 'status' => 1, 'body' => $text]);
    $more->save();
    $node = Node::create(['type' => 'page', 'title' => 'Source', 'uid' => 1, 'status' => 1, 'body' => $text, 'field_more' => $more]);
    $node->save();
    // Drupal lets no other user refer to an unpublished page, as the copy is.
    $this->setUpCurrentUser([], ['access content', 'bypass node access']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_entity_clone.entity_clone');
    $context = $this->container->get('mcp_tools.tool_call_context');
    foreach ([fn() => $service->cloneEntity('node', $node->id()), fn() => $service->cloneWithReferences('node', $node->id(), ['field_more'])] as $copy) {
      $context->enter();
      try {
        $result = $copy();
      }
      finally {
        $context->leave();
      }
      $this->assertTrue($result['success'], json_encode($result));
      $this->assertSame($text, Node::load($result['data']['clone_id'])->get('body')->first()->getValue());
    }
    $this->assertCount(5, Node::loadMultiple());
  }

}
