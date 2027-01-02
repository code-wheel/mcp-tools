<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_batch\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;

/**
 * An item of the wrong shape is that item's error; translations are named.
 *
 * "fields": "x" threw a TypeError that ended the call after the items before
 * it were saved, and the caller heard of a failure only. A batch delete took
 * every language version without saying so.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_batch')]
final class BatchWrongShapeKernelTest extends KernelTestBase {

  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'taxonomy', 'language', 'content_translation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_batch',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * The good items are done and reported, the bad ones are errors.
   */
  public function testAWrongShapeIsAnErrorOfThatItem(): void {
    $service = $this->container->get('mcp_tools_batch.batch');
    $made = $service->createMultipleContent('page', [
      ['title' => 'Good'],
      ['title' => 'Bad', 'fields' => 'x'],
      'not an item',
      ['title' => 'Also good'],
    ]);
    $this->assertTrue($made['success'], json_encode($made));
    $this->assertSame([2, 2], [$made['data']['created_count'], $made['data']['error_count']], json_encode($made));

    $nid = $made['data']['created'][0]['nid'];
    $updated = $service->updateMultipleContent([
      ['id' => $nid, 'fields' => ['title' => 'Better']],
      ['id' => $nid, 'fields' => 'x'],
      ['id' => [$nid], 'fields' => ['title' => 'Other']],
      'not an update',
    ]);
    $this->assertTrue($updated['success'], json_encode($updated));
    $this->assertSame([1, 3], [$updated['data']['updated_count'], $updated['data']['error_count']], json_encode($updated));
    $this->assertSame('Better', Node::load($nid)->getTitle());

    $terms = $service->createMultipleTerms('tags', [['name' => 'One'], ['name' => ['x']], ['name' => 'Two']]);
    $this->assertTrue($terms['success'], json_encode($terms));
    $this->assertSame([2, 1], [$terms['data']['created_count'], $terms['data']['error_count']], json_encode($terms));
  }

  /**
   * The question and the description say that every language goes.
   */
  public function testADeleteOfTranslatedPagesSaysSo(): void {
    $plain = Node::create(['type' => 'page', 'title' => 'Plain', 'status' => 0]);
    $plain->save();
    $two = Node::create(['type' => 'page', 'title' => 'Two languages', 'status' => 0]);
    $two->save();
    $two->addTranslation('fr', ['title' => 'Deux langues', 'status' => 0])->save();
    $live = Node::create(['type' => 'page', 'title' => 'Live in French', 'status' => 0]);
    $live->addTranslation('fr', ['title' => 'En ligne', 'status' => 1]);
    $live->save();

    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_batch_delete_content');
    $this->assertNull($tool->reasonToAsk(['ids' => [(int) $plain->id()]]));
    $why = (string) $tool->reasonToAsk(['ids' => [(int) $plain->id(), (int) $two->id()]]);
    $this->assertStringContainsString('every language version', $why);
    $this->assertStringContainsString('Two languages', $why);
    $why = (string) $tool->reasonToAsk(['ids' => [(int) $live->id()], 'force' => TRUE]);
    $this->assertStringContainsString('every language version', $why);
    $this->assertStringContainsString('Live in French', $why);
    $this->assertStringContainsString('every language version', (string) $this->container->get('plugin.manager.tool')->getDefinition('mcp_batch_delete_content')->getDescription());
  }

  /**
   * Without force, a page with a published language is not deleted either.
   */
  public function testAPublishedTranslationIsNotDeletedWithoutForce(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Draft in English', 'status' => 0]);
    $node->addTranslation('fr', ['title' => 'En ligne', 'status' => 1]);
    $node->save();
    $service = $this->container->get('mcp_tools_batch.batch');
    $result = $service->deleteMultipleContent([(int) $node->id()]);
    $this->assertNotNull(Node::load($node->id()), 'The published French version was deleted without force: ' . json_encode($result));
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_batch_delete_content');
    $this->assertNull($tool->reasonToAsk(['ids' => [(int) $node->id()]]), 'Asked about a page that is skipped.');
    $this->assertTrue($service->deleteMultipleContent([(int) $node->id()], TRUE)['success']);
    $this->assertNull(Node::load($node->id()));
  }

}
