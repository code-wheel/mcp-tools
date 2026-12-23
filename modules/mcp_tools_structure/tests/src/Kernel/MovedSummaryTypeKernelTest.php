<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The body of a new content type, where the summary type has moved.
 *
 * Drupal 11.5 moved text_with_summary to a module of its own name and
 * left a deprecated copy in the text module. A site without the new
 * module still "has" the type: a body built on the copy has no schema for
 * its settings (this test's site refuses it) and no type on Drupal 12.
 * There the body is a long formatted text, and the answer of add field
 * says so; with the module on, and on older cores, it is the summary type.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class MovedSummaryTypeKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_structure',
  ];

  /**
   * The type a body and a field asked for with a summary get.
   */
  public function testTheBodyFollowsWhatTheSiteHas(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    // From 11.5 the type is not the text module's to give: a core module of
    // its own on 11.5, a contrib module (drupal/text_with_summary) on 12.
    $moved = version_compare(\Drupal::VERSION, '11.5', '>=');
    // Drupal 10's node module ships the body storage, with a summary.
    $shipped = FieldStorageConfig::loadByName('node', 'body')?->getType();

    $made = $this->container->get('mcp_tools_structure.content_type')->createContentType('plain', 'Plain', ['create_body' => TRUE]);
    $this->assertTrue($made['success'], (string) ($made['error'] ?? ''));
    $this->assertSame($shipped ?? ($moved ? 'text_long' : 'text_with_summary'), FieldStorageConfig::loadByName('node', 'body')->getType());

    $fields = $this->container->get('mcp_tools_structure.field');
    $asked = $fields->addField('node', 'plain', 'story', 'text_with_summary', 'Story');
    $this->assertTrue($asked['success'], (string) ($asked['error'] ?? ''));
    $this->assertSame($moved ? 'text_long' : 'text_with_summary', FieldStorageConfig::loadByName('node', 'field_story')->getType());
    if (!$moved) {
      return;
    }
    $this->assertStringContainsString('text_with_summary', $asked['data']['message'], 'The answer does not say the type is another.');

    // With the module on, as on a site that has such fields, the type is
    // the one asked for. On Drupal 12 that is a contrib module: a site
    // without it in its codebase has nothing more to show here.
    if (!$this->container->get('extension.list.module')->exists('text_with_summary')) {
      return;
    }
    $this->enableModules(['text_with_summary']);
    // Enabling a module builds the services anew: the session's scopes too.
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $again = $this->container->get('mcp_tools_structure.field')->addField('node', 'plain', 'essay', 'text_with_summary', 'Essay');
    $this->assertTrue($again['success'], (string) ($again['error'] ?? ''));
    $this->assertSame('text_with_summary', FieldStorageConfig::loadByName('node', 'field_essay')->getType());
  }

}
