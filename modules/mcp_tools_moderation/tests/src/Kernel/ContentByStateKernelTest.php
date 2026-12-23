<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_moderation\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_moderation\Service\ModerationService;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Listing content by moderation state, on a real workflow.
 *
 * The tool filtered a node query on "moderation_state". That is a computed
 * field no query can filter on, so the tool failed with "'moderation_state'
 * not found" on every site that has a workflow. The unit test stopped at the
 * refusals.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_moderation')]
final class ContentByStateKernelTest extends KernelTestBase {

  use ContentModerationTestTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'language',
    'content_translation',
    'workflows',
    'content_moderation',
    'dblog',
    'update',
    'tool',
    'mcp_tools',
    'mcp_tools_moderation',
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
    $this->installConfig(['system', 'filter', 'node', 'content_moderation', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $workflow = $this->createEditorialWorkflow();
    $this->addEntityTypeAndBundleToWorkflow($workflow, 'node', 'article');
    $this->setUpCurrentUser([], [], TRUE);
  }

  /**
   * Content is listed under the state of its newest revision.
   */
  public function testContentIsListedUnderTheStateOfItsNewestRevision(): void {
    $draft = Node::create(['type' => 'article', 'title' => 'Draft', 'moderation_state' => 'draft']);
    $draft->save();
    $published = Node::create(['type' => 'article', 'title' => 'Published', 'moderation_state' => 'published']);
    $published->save();
    // Published, with a newer draft waiting.
    $pending = Node::create(['type' => 'article', 'title' => 'Pending', 'moderation_state' => 'published']);
    $pending->save();
    $pending->set('moderation_state', 'draft');
    $pending->setTitle('Pending, as drafted');
    $pending->setNewRevision(TRUE);
    $pending->save();
    // Not moderated: in no state.
    Node::create(['type' => 'page', 'title' => 'Plain'])->save();

    $service = $this->container->get('mcp_tools_moderation.moderation');

    $result = $service->getContentByState('editorial', 'draft');
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $this->assertSame(2, $result['data']['total']);
    $ids = array_map('intval', array_column($result['data']['content'], 'entity_id'));
    sort($ids);
    $this->assertSame([(int) $draft->id(), (int) $pending->id()], $ids);
    // The entry shows the draft that is waiting, not the published text.
    $labels = array_column($result['data']['content'], 'label', 'entity_id');
    $this->assertSame('Pending, as drafted', $labels[$pending->id()]);

    $result = $service->getContentByState('editorial', 'published');
    $this->assertTrue($result['success'], (string) ($result['error'] ?? ''));
    $this->assertSame(1, $result['data']['total']);
    $this->assertSame((int) $published->id(), (int) $result['data']['content'][0]['entity_id']);

    $result = $service->getContentByState('editorial', 'archived');
    $this->assertSame(0, $result['data']['total']);
    $this->assertSame([], $result['data']['content']);
  }

  /**
   * More items than one query takes are counted whole and listed in order.
   *
   * All ids went into one IN list, past the database's limit on a big site
   * (SQLite about 32,000): they go in parts of ID_CHUNK now. This crosses
   * one part; the old code passes it too, as the limit needs far more.
   */
  public function testMoreThanOnePartIsCountedWhole(): void {
    $over = ModerationService::ID_CHUNK + 3;
    for ($i = 0; $i < $over; $i++) {
      Node::create(['type' => 'article', 'title' => "Draft $i", 'moderation_state' => 'draft'])->save();
    }
    $service = $this->container->get('mcp_tools_moderation.moderation');

    $result = $service->getContentByState('editorial', 'draft', 5);
    $this->assertSame($over, $result['data']['total']);
    $ids = array_map('intval', array_column($result['data']['content'], 'entity_id'));
    $this->assertSame([1, 2, 3, 4, 5], $ids);

    $result = $service->getContentByState('editorial', 'draft', $over + 10);
    $this->assertCount($over, $result['data']['content']);
  }

  /**
   * A translation is listed under its own state, and says its language.
   *
   * Content Moderation keeps a state per language. An item with a French
   * draft under an English page that is live was listed as a draft, with
   * the English title, and nothing said which language waits.
   */
  public function testATranslationIsListedUnderItsOwnState(): void {
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $node = Node::create(['type' => 'article', 'title' => 'EN live', 'langcode' => 'en', 'moderation_state' => 'published']);
    $node->save();
    $node->addTranslation('fr', ['title' => 'FR brouillon', 'moderation_state' => 'draft'])->save();
    $service = $this->container->get('mcp_tools_moderation.moderation');
    $draft = $service->getContentByState('editorial', 'draft');
    $this->assertSame(1, $draft['data']['total']);
    $this->assertSame(['fr'], $draft['data']['content'][0]['languages']);
    $this->assertSame('FR brouillon', $draft['data']['content'][0]['label']);

    $published = $service->getContentByState('editorial', 'published');
    $this->assertSame(1, $published['data']['total']);
    $this->assertSame(['en'], $published['data']['content'][0]['languages']);
    $this->assertSame('EN live', $published['data']['content'][0]['label']);
  }

}
