<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_translate\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * On a site with languages and no moderation, every edit is live.
 *
 * The newest revision of one language is older than what is live as soon
 * as another language was edited after it. Taken as the version to edit,
 * the edit was saved as a revision that waits, on a site where nothing
 * publishes it (047d92d, found 2026-11-28 before any release). Drupal's
 * own getActive() takes what is live in that case.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_translate')]
final class MultilingualLiveEditsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language', 'content_translation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_translate',
  ];

  /**
   * The node of the test.
   */
  private int $nid;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'report', 'name' => 'Report'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'report', TRUE);
    FieldStorageConfig::create(['field_name' => 'field_summary', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_summary', 'entity_type' => 'node', 'bundle' => 'report', 'translatable' => TRUE])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $node = Node::create(['type' => 'report', 'title' => 'Winter plan', 'field_summary' => 'First.', 'status' => 1]);
    $node->save();
    $node->addTranslation('fr', ['title' => 'Plan d\'hiver', 'field_summary' => 'Premier.', 'status' => 1])->save();
    $this->nid = (int) $node->id();
  }

  /**
   * Calls a tool: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function call(string $id, array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach ($input + ['nid' => $this->nid] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * What is live, in one language.
   */
  private function live(string $langcode): Node {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return $storage->load($this->nid)->getTranslation($langcode);
  }

  /**
   * Edits of one language and then the other are both live.
   */
  public function testEditsOfEachLanguageAreLive(): void {
    [$ok, $said] = $this->call('mcp_update_content', ['language' => 'fr', 'updates' => ['field_summary' => 'Deuxième.']]);
    $this->assertTrue($ok, $said);
    $this->assertSame('Deuxième.', $this->live('fr')->get('field_summary')->value);

    // English was last changed before the French edit.
    [$ok, $said] = $this->call('mcp_update_content', ['updates' => ['field_summary' => 'Second.']]);
    $this->assertTrue($ok, $said);
    $this->assertSame('Second.', $this->live('en')->get('field_summary')->value, 'The English edit is not live: ' . $said);
    $this->assertStringNotContainsString('draft', $said, 'A site with no moderation was told of a draft.');
    $this->assertSame('Deuxième.', $this->live('fr')->get('field_summary')->value, 'The French edit was undone.');

    // And French again, last changed before the English edit.
    [$ok, $said] = $this->call('mcp_update_content', ['language' => 'fr', 'updates' => ['field_summary' => 'Troisième.']]);
    $this->assertTrue($ok, $said);
    $this->assertSame('Troisième.', $this->live('fr')->get('field_summary')->value, 'The French edit is not live: ' . $said);
    $this->assertSame('Second.', $this->live('en')->get('field_summary')->value, 'The English edit was undone.');

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertSame((int) $storage->getLatestRevisionId($this->nid), (int) $this->live('en')->getRevisionId(), 'A revision waits on a site with no moderation.');
  }

  /**
   * One language is unpublished after the other was edited.
   */
  public function testALanguageIsUnpublishedAfterTheOtherWasEdited(): void {
    [$ok, $said] = $this->call('mcp_update_content', ['language' => 'fr', 'updates' => ['field_summary' => 'Deuxième.']]);
    $this->assertTrue($ok, $said);

    [$ok, $said] = $this->call('mcp_publish_content', ['publish' => FALSE]);
    $this->assertTrue($ok, $said);
    $this->assertFalse($this->live('en')->isPublished(), 'English is still public: ' . $said);
    $this->assertTrue($this->live('fr')->isPublished());
    $this->assertSame('Deuxième.', $this->live('fr')->get('field_summary')->value, 'The French edit was undone.');

    [$ok, $said] = $this->call('mcp_publish_content', ['publish' => FALSE, 'language' => 'fr']);
    $this->assertTrue($ok, $said);
    $this->assertFalse($this->live('fr')->isPublished(), 'French is still public: ' . $said);
  }

}
