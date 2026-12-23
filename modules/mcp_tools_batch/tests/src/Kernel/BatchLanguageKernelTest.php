<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_batch\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Batch publish can publish one language version of many items.
 *
 * Each language version is published on its own. Single publish takes a
 * language; batch publish changed the source only (seen 2026-11-21), so
 * twelve French versions took twelve calls.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_batch')]
final class BatchLanguageKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language', 'content_translation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_batch',
  ];

  /**
   * The French versions go live; the sources and the others stay.
   */
  public function testTheFrenchVersionsArePublished(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $ids = [];
    foreach (['Hours', 'Prices'] as $title) {
      $node = Node::create(['type' => 'page', 'title' => $title, 'status' => 0]);
      $node->save();
      $node->addTranslation('fr', ['title' => "$title (fr)", 'status' => 0])->save();
      $ids[] = (int) $node->id();
    }
    $english = Node::create(['type' => 'page', 'title' => 'English only', 'status' => 0]);
    $english->save();

    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_batch_publish');
    foreach (['ids' => [...$ids, (int) $english->id()], 'publish' => TRUE, 'language' => 'fr'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $out = $tool->getResult()->getContextValues();
    $this->assertSame(2, $out['processed_count'] ?? NULL, json_encode($out));
    $this->assertSame(1, $out['error_count']);
    $this->assertStringContainsString('en', $out['errors'][0]['error'], 'The languages it has were not named.');

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    foreach ($ids as $nid) {
      $node = $storage->load($nid);
      $this->assertTrue($node->getTranslation('fr')->isPublished(), 'The French version was not published.');
      $this->assertFalse($node->isPublished(), 'The source was published too.');
    }
    $this->assertFalse($storage->load($english->id())->isPublished());
  }

}
