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
 * A part of a text is changed in one language version.
 *
 * mcp_content_edit_text read and wrote the source language only: to fix a
 * word in the French text a model had to send the whole French text back
 * through the update (lead 2 of the second look, 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_translate')]
final class EditTextInALanguageKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language', 'content_translation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_translate',
  ];

  /**
   * Calls the tool: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function edit(array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_content_edit_text');
    foreach ($input as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * The French text is changed; the English text is not.
   */
  public function testAWordIsChangedInOneLanguage(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string_long'])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'page', 'translatable' => TRUE])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $node = Node::create(['type' => 'page', 'title' => 'Fox', 'field_note' => 'The quick fox.', 'status' => 1]);
    $node->save();
    $node->addTranslation('fr', ['title' => 'Renard', 'field_note' => 'Le renard rapide.', 'status' => 1])->save();
    $nid = (int) $node->id();

    [$ok, $said] = $this->edit(['nid' => $nid, 'field' => 'field_note', 'find' => 'rapide', 'replace_with' => 'malin', 'language' => 'fr']);
    $this->assertTrue($ok, $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertSame('Le renard malin.', $storage->load($nid)->getTranslation('fr')->get('field_note')->value);
    $this->assertSame('The quick fox.', $storage->load($nid)->get('field_note')->value, 'The English text changed.');

    // The title, and a word that is in the English text only.
    [$ok, $said] = $this->edit(['nid' => $nid, 'field' => 'title', 'append' => ' roux', 'language' => 'fr']);
    $this->assertTrue($ok, $said);
    $storage->resetCache();
    $this->assertSame('Renard roux', $storage->load($nid)->getTranslation('fr')->getTitle());
    $this->assertSame('Fox', $storage->load($nid)->getTitle());
    [$ok, $said] = $this->edit(['nid' => $nid, 'field' => 'field_note', 'find' => 'quick', 'replace_with' => 'sly', 'language' => 'fr']);
    $this->assertFalse($ok, 'A word of the English text was found in the French one.');

    [$ok, $said] = $this->edit(['nid' => $nid, 'field' => 'field_note', 'append' => '!', 'language' => 'de']);
    $this->assertFalse($ok, 'A language the content does not have was edited.');
    $this->assertStringContainsString('fr', $said, 'The languages it has were not named.');
  }

  /**
   * Another language's text needs what the translate tools need.
   *
   * The edit went through the translate service under the content tools'
   * permission alone; the translate tools ask for their own (local security
   * review, 2026-11-28). Drupal's translation rules were asked either way.
   */
  public function testAnotherLanguageNeedsTheTranslatePermission(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    // uid 1 first; this one edits content and may not use the translate tools.
    $this->createUser();
    $this->setUpCurrentUser([], [
      'access content', 'edit any page content', 'translate page node', 'create content translations',
      'update content translations', 'mcp_tools use content',
    ]);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $node = Node::create(['type' => 'page', 'title' => 'Fox', 'status' => 1]);
    $node->save();
    $node->addTranslation('fr', ['title' => 'Renard', 'status' => 1])->save();

    [$ok, $said] = $this->edit(['nid' => (int) $node->id(), 'field' => 'title', 'append' => ' roux', 'language' => 'fr']);
    $this->assertFalse($ok, 'Another language was changed without the translate tools\' permission: ' . $said);
    $this->assertStringContainsString('mcp_tools use translation', $said);
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $this->assertSame('Renard', $storage->load($node->id())->getTranslation('fr')->getTitle());
  }

}
