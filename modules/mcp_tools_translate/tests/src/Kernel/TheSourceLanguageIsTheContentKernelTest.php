<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_translate\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * An update in the source language asks what an update of the content asks.
 *
 * mcp_update_content with a language goes to the translation update,
 * which asked translation access only, the source language too: a
 * translator who may not edit the content rewrote or unpublished the
 * original (audit of 1.0.0-beta43).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_translate')]
final class TheSourceLanguageIsTheContentKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language', 'content_translation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_translate',
  ];

  /**
   * A translator changes the French version and not the original.
   */
  public function testATranslatorDoesNotRewriteTheOriginal(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $this->createUser();
    $node = Node::create(['type' => 'article', 'title' => 'Original', 'status' => 1, 'langcode' => 'en']);
    $node->addTranslation('fr', ['title' => 'Originale', 'status' => 1]);
    $node->save();
    $this->setCurrentUser($this->createUser(['access content', 'translate article node', 'create content translations', 'update content translations']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_translate.translation');

    $source = $service->updateTranslation((int) $node->id(), 'en', ['title' => 'Rewritten']);
    $this->assertSame('ACCESS_DENIED', $source['code'] ?? NULL, 'A translator rewrote the source language: ' . json_encode($source));
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame('Original', Node::load($node->id())->getTitle());
    $french = $service->updateTranslation((int) $node->id(), 'fr', ['title' => 'Réécrite']);
    $this->assertTrue($french['success'], json_encode($french));
  }

  /**
   * A field given by its short name asks the access of the field it is.
   *
   * "notes" is field_notes; field access was asked of "notes", which is
   * no field, and the locked field was written (review of the audit
   * fixes).
   */
  public function testAShortNameAsksTheFieldItIs(): void {
    $this->enableModules(['field_lock_test']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create(['field_name' => 'field_notes', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_notes', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Notes', 'translatable' => TRUE])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'article', TRUE);
    $this->createUser();
    $node = Node::create(['type' => 'article', 'title' => 'Original', 'status' => 1, 'langcode' => 'en', 'field_notes' => 'Kept']);
    $node->addTranslation('fr', ['title' => 'Originale', 'status' => 1, 'field_notes' => 'Gardée']);
    $node->save();
    $this->container->get('state')->set('field_lock_test.locked', ['field_notes']);
    $this->setCurrentUser($this->createUser(['access content', 'translate article node', 'create content translations', 'update content translations']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $result = $this->container->get('mcp_tools_translate.translation')->updateTranslation((int) $node->id(), 'fr', ['notes' => 'Changée']);
    $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, 'A locked field was written by its short name: ' . json_encode($result));
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame('Gardée', Node::load($node->id())->getTranslation('fr')->get('field_notes')->value);
  }

}
