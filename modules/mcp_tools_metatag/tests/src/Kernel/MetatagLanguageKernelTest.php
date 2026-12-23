<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_metatag\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The metatags of one language version are read and set.
 *
 * The tools knew the source language only: the French description of a
 * page could not be read or set (lead 2 of the second look, 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_metatag')]
final class MetatagLanguageKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'node', 'language', 'content_translation', 'token', 'metatag',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_metatag',
  ];

  /**
   * French tags are set and read; English ones stay.
   */
  public function testTheTagsOfOneLanguage(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'node', 'language', 'metatag', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    FieldStorageConfig::create(['field_name' => 'field_seo', 'entity_type' => 'node', 'type' => 'metatag'])->save();
    foreach (['page' => TRUE, 'plain' => FALSE] as $type => $translatable) {
      NodeType::create(['type' => $type, 'name' => ucfirst($type)])->save();
      $this->container->get('content_translation.manager')->setEnabled('node', $type, TRUE);
      FieldConfig::create(['field_name' => 'field_seo', 'entity_type' => 'node', 'bundle' => $type, 'translatable' => $translatable])->save();
    }
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_metatag.metatag');

    $node = Node::create(['type' => 'page', 'title' => 'Page', 'field_seo' => ['value' => metatag_data_encode(['description' => 'English description'])]]);
    $node->save();
    $node->addTranslation('fr', ['title' => 'Page fr', 'field_seo' => ['value' => metatag_data_encode(['description' => 'Description française'])]])->save();
    $nid = (int) $node->id();

    $read = $service->getEntityMetatags('node', $nid, 'fr');
    $this->assertTrue($read['success'], (string) ($read['error'] ?? ''));
    $this->assertSame('Description française', $read['data']['stored_tags']['description'] ?? NULL);
    $this->assertSame('fr', $read['data']['language'] ?? NULL);

    $set = $service->setEntityMetatags('node', $nid, ['description' => 'Nouvelle description'], 'fr');
    $this->assertTrue($set['success'], (string) ($set['error'] ?? ''));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $live = $storage->load($nid);
    $this->assertSame('Nouvelle description', metatag_data_decode($live->getTranslation('fr')->get('field_seo')->value)['description'] ?? NULL);
    $this->assertSame('English description', metatag_data_decode($live->get('field_seo')->value)['description'] ?? NULL, 'The English tags changed.');

    $none = $service->setEntityMetatags('node', $nid, ['description' => 'x'], 'de');
    $this->assertFalse($none['success'], 'A language the content does not have was taken.');
    $this->assertStringContainsString('fr', (string) $none['error']);

    // A metatag field that is the same in every language says so.
    $plain = Node::create(['type' => 'plain', 'title' => 'Plain']);
    $plain->save();
    $plain->addTranslation('fr', ['title' => 'Plain fr'])->save();
    $shared = $service->setEntityMetatags('node', (int) $plain->id(), ['description' => 'x'], 'fr');
    $this->assertFalse($shared['success'], 'Tags that all languages share were set "in French".');
    $this->assertStringContainsString('every language', (string) $shared['error']);
  }

}
