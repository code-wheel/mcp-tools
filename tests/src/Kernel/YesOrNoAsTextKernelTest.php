<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A yes or no given as text means what it says, or is refused.
 *
 * Inside a map of updates nothing says that status is a boolean, so "false"
 * came through as text, was taken as yes, and published the page.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class YesOrNoAsTextKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'link', 'menu_link_content', 'language', 'content_translation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_batch', 'mcp_tools_translate', 'mcp_tools_menus',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'menu_link_content'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * The ways to change a page's status by a map of updates.
   *
   * @return array<string, \Closure>
   *   By name: takes the node ID and the status, gives the result.
   */
  private function ways(): array {
    return [
      'content' => fn(int $nid, mixed $status): array => $this->container->get('mcp_tools_content.content')->updateContent($nid, ['status' => $status]),
      'batch' => fn(int $nid, mixed $status): array => $this->container->get('mcp_tools_batch.batch')->updateMultipleContent([['id' => $nid, 'fields' => ['status' => $status]]]),
      'translation' => fn(int $nid, mixed $status): array => $this->container->get('mcp_tools_translate.translation')->updateTranslation($nid, 'fr', ['status' => $status]),
    ];
  }

  /**
   * Text that says no does not publish; text that says neither is refused.
   */
  public function testTextDoesNotPublish(): void {
    foreach ($this->ways() as $way => $update) {
      $node = Node::create(['type' => 'page', 'title' => 'Draft', 'status' => 0]);
      $node->addTranslation('fr', ['title' => 'Brouillon', 'status' => 0]);
      $node->save();
      $nid = (int) $node->id();
      $published = static fn(): bool => Node::load($nid)->getTranslation($way === 'translation' ? 'fr' : 'en')->isPublished();

      foreach (['false', '0', 'no', FALSE, 0] as $no) {
        $result = $update($nid, $no);
        $this->assertTrue($result['success'], "$way: " . json_encode($result));
        $this->assertFalse($published(), "$way published a page for " . json_encode($no));
      }
      $refused = function (bool $was) use ($way, $update, $nid, $published): void {
        foreach (['unpublished', 'draft', ['value' => FALSE], NULL, '', ' '] as $neither) {
          $result = $update($nid, $neither);
          $this->assertSame($was, $published(), "$way changed the status of a page for " . json_encode($neither));
          $this->assertFalse($result['success'], "$way took " . json_encode($neither));
          $this->assertStringContainsString('true or false', json_encode($result));
        }
      };
      $refused(FALSE);
      $this->assertTrue($update($nid, 'true')['success']);
      $this->assertTrue($published(), "$way did not publish a page for \"true\".");
      // Nothing is not no: it took a live page off the site.
      $refused(TRUE);
    }
  }

  /**
   * New content: no status that says no, or nothing, publishes.
   */
  public function testTextDoesNotPublishNewContent(): void {
    foreach (['false', 'unpublished'] as $status) {
      $this->container->get('mcp_tools_content.content')->createContent('page', "Single $status", ['status' => $status]);
      $this->container->get('mcp_tools_batch.batch')->createMultipleContent('page', [
        ['title' => "Item $status", 'status' => $status],
        ['title' => "Field $status", 'fields' => ['status' => $status]],
      ]);
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    foreach ($storage->loadMultiple() as $node) {
      $this->assertFalse($node->isPublished(), $node->label() . ' was published.');
    }
    $this->assertSame([], $storage->getQuery()->accessCheck(FALSE)->condition('status', 1)->execute());

    // In a batch as in a single call: "true" is yes, and what is neither is
    // that item's error.
    $result = $this->container->get('mcp_tools_batch.batch')->createMultipleContent('page', [
      ['title' => 'Wanted', 'status' => 'true'],
      ['title' => 'Unclear', 'status' => 'unpublished'],
    ]);
    $made = $storage->loadByProperties(['title' => 'Wanted']);
    $this->assertTrue(reset($made)->isPublished(), 'A page made with "true" was not published, and the call said nothing.');
    $this->assertStringContainsString('true or false', json_encode($result));
    $this->assertSame([], $storage->loadByProperties(['title' => 'Unclear']));
  }

  /**
   * A menu link is switched off by "false", and not on by other text.
   */
  public function testTextDoesNotShowAMenuLink(): void {
    $link = MenuLinkContent::create(['title' => 'Home', 'menu_name' => 'main', 'link' => ['uri' => 'internal:/'], 'enabled' => TRUE, 'expanded' => TRUE]);
    $link->save();
    $service = $this->container->get('mcp_tools_menus.menu');
    foreach (['enabled', 'expanded'] as $key) {
      $result = $service->updateMenuLink((int) $link->id(), [$key => 'false']);
      $this->assertTrue($result['success'], json_encode($result));
      $this->assertFalse((bool) MenuLinkContent::load($link->id())->get($key)->value, "\"false\" left $key on.");
      $result = $service->updateMenuLink((int) $link->id(), [$key => 'hidden']);
      $this->assertFalse($result['success'], json_encode($result));
      $this->assertFalse((bool) MenuLinkContent::load($link->id())->get($key)->value, "Other text switched $key on.");
    }
  }

}
