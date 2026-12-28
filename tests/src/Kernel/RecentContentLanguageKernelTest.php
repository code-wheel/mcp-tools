<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;

/**
 * On a site with more than one language, recent content says each item's.
 *
 * It showed no language (seen 2026-11-21): a French page and an English
 * page with French version looked the same, so a model could not tell
 * what still needs translating. A site with one language is not told.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class RecentContentLanguageKernelTest extends KernelTestBase {

  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language', 'content_translation',
    'dblog', 'update', 'tool', 'mcp_tools',
  ];

  /**
   * The recent content items, as the tool gives them.
   */
  private function items(): array {
    $tool = $this->runTool('mcp_tools_get_recent_content');
    $this->assertTrue($tool->getResult()->isSuccess());
    $items = [];
    foreach ($this->outputsOf($tool)['content'] as $item) {
      $items[$item['title']] = $item;
    }
    return $items;
  }

  /**
   * Each item's language and its translations, only when there are others.
   */
  public function testEachItemSaysItsLanguage(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);

    Node::create(['type' => 'page', 'title' => 'Hours'])->save();
    $this->assertArrayNotHasKey('language', $this->items()['Hours'], 'A site with one language was told the language.');

    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->container->get('language_manager')->reset();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $hours = Node::load(1);
    $hours->addTranslation('fr', ['title' => 'Heures'])->save();
    Node::create(['type' => 'page', 'title' => 'Contact', 'langcode' => 'fr'])->save();

    $items = $this->items();
    $this->assertSame('en', $items['Hours']['language'] ?? NULL);
    $this->assertSame(['fr'], $items['Hours']['translations'] ?? NULL);
    $this->assertSame('fr', $items['Contact']['language'] ?? NULL);
    $this->assertSame([], $items['Contact']['translations'] ?? NULL);
  }

}
