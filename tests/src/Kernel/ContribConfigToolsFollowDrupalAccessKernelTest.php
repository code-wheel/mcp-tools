<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\pathauto\Entity\PathautoPattern;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The Pathauto and paragraph tools ask Drupal's own permissions.
 *
 * As the menu, view and field tools (ConfigToolsFollowDrupalAccessKernelTest):
 * the tool permission stood in for "administer pathauto" and "administer
 * paragraphs types". On a site that has both modules.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ContribConfigToolsFollowDrupalAccessKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'field_ui', 'filter', 'text', 'file', 'node', 'path', 'path_alias', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * Without the permissions every write is refused; with them it goes.
   */
  public function testTheWritesAskDrupal(): void {
    foreach (['pathauto', 'paragraphs', 'entity_reference_revisions', 'token'] as $module) {
      if (!$this->container->get('extension.list.module')->exists($module)) {
        $this->markTestSkipped("Needs $module in the codebase (the full test site has it).");
      }
    }
    $this->enableModules(['token', 'pathauto', 'entity_reference_revisions', 'paragraphs', 'mcp_tools_pathauto', 'mcp_tools_paragraphs']);
    foreach (['user', 'node', 'path_alias', 'paragraph'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'pathauto', 'mcp_tools']);
    $this->createUser();
    ParagraphsType::create(['id' => 'text', 'label' => 'Text'])->save();
    FieldStorageConfig::create(['field_name' => 'field_caption', 'entity_type' => 'paragraph', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_caption', 'entity_type' => 'paragraph', 'bundle' => 'text', 'label' => 'Caption'])->save();
    PathautoPattern::create(['id' => 'pages', 'label' => 'Pages', 'type' => 'canonical_entities:node', 'pattern' => '[node:title]'])->save();
    $c = $this->container;
    $calls = [
      'create a pattern' => fn() => $c->get('mcp_tools_pathauto.pathauto')->createPattern('taken', 'Taken', '[node:title]', 'node'),
      'change a pattern' => fn() => $c->get('mcp_tools_pathauto.pathauto')->updatePattern('pages', ['label' => 'Taken']),
      'delete a pattern' => fn() => $c->get('mcp_tools_pathauto.pathauto')->deletePattern('pages'),
      'create a paragraph type' => fn() => $c->get('mcp_tools_paragraphs.paragraphs')->createParagraphType('taken', 'Taken'),
      'add a paragraph field' => fn() => $c->get('mcp_tools_paragraphs.paragraphs')->addField('text', 'body', 'string'),
      'delete a paragraph field' => fn() => $c->get('mcp_tools_paragraphs.paragraphs')->deleteField('text', 'caption'),
      'generate aliases in bulk' => fn() => $c->get('mcp_tools_pathauto.pathauto')->generateAliases('node'),
      'delete a paragraph type' => fn() => $c->get('mcp_tools_paragraphs.paragraphs')->deleteParagraphType('text'),
    ];

    $this->setCurrentUser($this->createUser(['access content']));
    $c->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    foreach ($calls as $what => $call) {
      $result = $call();
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "A user without Drupal's permission could $what: " . json_encode($result));
    }
    $this->assertNotNull(PathautoPattern::load('pages'));
    $this->assertSame('Pages', PathautoPattern::load('pages')->label());
    $this->assertNotNull(ParagraphsType::load('text'));
    $this->assertNull(PathautoPattern::load('taken'));
    $this->assertNull(ParagraphsType::load('taken'), 'A refused call made a paragraph type.');
    $this->assertNull(FieldConfig::loadByName('paragraph', 'text', 'field_body'), 'A refused call made a paragraph field.');
    $this->assertNotNull(FieldConfig::loadByName('paragraph', 'text', 'field_caption'), 'A refused call deleted a paragraph field.');

    $this->setCurrentUser($this->createUser(['access content', 'administer pathauto', 'administer paragraphs types', 'administer paragraph fields', 'bulk update aliases']));
    $c->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    foreach ($calls as $what => $call) {
      $result = $call();
      $this->assertTrue($result['success'] ?? FALSE, "A user with Drupal's permission could not $what: " . json_encode($result));
    }
  }

}
