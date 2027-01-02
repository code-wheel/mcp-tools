<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_entity_clone\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A clone has no date of Scheduler's: cron would publish it.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_entity_clone')]
final class CloneKeepsNoScheduleKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'language', 'datetime', 'views',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_entity_clone',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!$this->container->get('extension.list.module')->exists('scheduler')) {
      $this->markTestSkipped('Needs scheduler in the codebase (the full test site has it).');
    }
    $this->enableModules(['scheduler']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'language', 'scheduler', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * No language of a clone, and no cloned reference, keeps a date.
   */
  public function testNoDateIsCopied(): void {
    FieldStorageConfig::create(['field_name' => 'field_more', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'node']])->save();
    FieldConfig::create(['field_name' => 'field_more', 'entity_type' => 'node', 'bundle' => 'page'])->save();
    $when = ['publish_on' => time() + 86400, 'unpublish_on' => time() + 2 * 86400];
    $other = Node::create(['type' => 'page', 'title' => 'Other', 'status' => 0] + $when);
    $other->save();
    $node = Node::create(['type' => 'page', 'title' => 'Source', 'status' => 0, 'field_more' => $other->id()] + $when);
    $node->addTranslation('fr', ['title' => 'La source', 'status' => 0] + $when);
    $node->save();
    $service = $this->container->get('mcp_tools_entity_clone.entity_clone');

    $one = $service->cloneEntity('node', $node->id());
    $this->assertTrue($one['success'], json_encode($one));
    $with = $service->cloneWithReferences('node', $node->id(), ['field_more']);
    $this->assertTrue($with['success'], json_encode($with));
    foreach ([$one['data']['clone_id'], $with['data']['clone_id'], $with['data']['cloned_references'][0]['clone_id']] as $id) {
      $clone = Node::load($id);
      foreach (array_keys($clone->getTranslationLanguages()) as $langcode) {
        foreach (array_keys($when) as $field) {
          $this->assertNull($clone->getTranslation($langcode)->get($field)->value, "Clone $id ($langcode) keeps $field.");
        }
      }
    }
    $this->assertNotNull(Node::load($node->id())->get('publish_on')->value, 'The source keeps its date.');
  }

}
