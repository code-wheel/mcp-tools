<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Tool;

use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\Tests\UnitTestCase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\Tool\ToolOperation;
use PHPUnit\Framework\Attributes\Group;

/**
 * Each read tool names Drupal's permission for what it shows, or says why not.
 *
 * The reads asked the tool's own permission alone: a user with "mcp_tools
 * use site_health" read the log without "access site reports" (audit before
 * 1.0.0). A new read tool fails here until someone has decided.
 */
#[Group('mcp_tools')]
final class ReadToolsNameTheirPermissionTest extends UnitTestCase {

  /**
   * It asks Drupal's access to each entity or field it shows.
   */
  private const ASKS_EACH = 'asks the access to each thing it shows';

  /**
   * It tells what the code offers, not how the site is set up.
   */
  private const CODE = 'tells what the installed code offers';

  /**
   * Who makes content sees it on the site: the types, fields and states.
   */
  private const TO_WRITE = 'shows what the forms for content show';

  /**
   * It asks in its own code, by what the call asks for.
   */
  private const BY_VALUE = 'asks by what the call asks for';

  /**
   * The read tools that name no permission, and why.
   */
  private const WITHOUT = [
    'mcp_analysis_accessibility' => self::ASKS_EACH,
    'mcp_analysis_broken_links' => self::ASKS_EACH,
    'mcp_analysis_content_audit' => self::ASKS_EACH,
    'mcp_analysis_duplicates' => self::ASKS_EACH,
    'mcp_analysis_seo' => self::ASKS_EACH,
    'mcp_config_preview' => self::BY_VALUE,
    'mcp_content_compare_revisions' => self::ASKS_EACH,
    'mcp_content_embed_markup' => self::ASKS_EACH,
    'mcp_content_list_revisions' => self::ASKS_EACH,
    'mcp_entity_clone_settings' => self::TO_WRITE,
    'mcp_entity_clone_types' => self::TO_WRITE,
    'mcp_field_group_list' => self::ASKS_EACH,
    'mcp_gateway_describe' => self::CODE,
    'mcp_gateway_find' => self::CODE,
    'mcp_get_text_format' => self::BY_VALUE,
    'mcp_get_translatable_content' => self::ASKS_EACH,
    'mcp_get_translation_status' => self::ASKS_EACH,
    'mcp_get_webform' => self::ASKS_EACH,
    'mcp_get_webform_submissions' => self::ASKS_EACH,
    'mcp_image_styles_list_effects' => self::CODE,
    'mcp_jsonapi_discover_types' => self::TO_WRITE,
    'mcp_jsonapi_get_entity' => self::ASKS_EACH,
    'mcp_jsonapi_list_entities' => self::ASKS_EACH,
    'mcp_layout_list_plugins' => self::CODE,
    'mcp_list_media_types' => self::TO_WRITE,
    'mcp_list_text_formats' => self::ASKS_EACH,
    'mcp_list_webforms' => self::ASKS_EACH,
    'mcp_metatag_get_entity' => self::ASKS_EACH,
    'mcp_metatag_list_groups' => self::CODE,
    'mcp_metatag_list_tags' => self::CODE,
    'mcp_migration_field_mapping' => self::TO_WRITE,
    'mcp_migration_import_status' => 'no page of Drupal shows the imports of these tools',
    'mcp_migration_validate' => self::TO_WRITE,
    'mcp_moderation_get_content_by_state' => self::ASKS_EACH,
    'mcp_moderation_get_history' => self::ASKS_EACH,
    'mcp_moderation_get_state' => self::ASKS_EACH,
    'mcp_moderation_get_workflow' => self::TO_WRITE,
    'mcp_moderation_get_workflows' => self::TO_WRITE,
    'mcp_moderation_review_queue' => self::ASKS_EACH,
    'mcp_paragraphs_get_type' => self::TO_WRITE,
    'mcp_paragraphs_list_types' => self::TO_WRITE,
    'mcp_scheduler_get_schedule' => self::ASKS_EACH,
    'mcp_scheduler_get_scheduled' => self::ASKS_EACH,
    'mcp_search_api_list_indexes' => self::BY_VALUE,
    'mcp_search_api_search' => self::ASKS_EACH,
    'mcp_structure_get_content_type' => self::TO_WRITE,
    'mcp_structure_get_vocabulary' => self::ASKS_EACH,
    'mcp_structure_list_content_types' => self::TO_WRITE,
    'mcp_structure_list_field_types' => self::CODE,
    'mcp_structure_list_vocabularies' => self::TO_WRITE,
    'mcp_templates_get' => self::CODE,
    'mcp_templates_list' => self::CODE,
    'mcp_templates_preview' => self::CODE,
    'mcp_tools_find_orphaned_files' => self::ASKS_EACH,
    'mcp_tools_get_files' => self::ASKS_EACH,
    'mcp_tools_get_menu_tree' => self::ASKS_EACH,
    'mcp_tools_get_menus' => self::ASKS_EACH,
    'mcp_tools_get_recent_content' => self::ASKS_EACH,
    'mcp_tools_get_terms' => self::ASKS_EACH,
    'mcp_tools_get_users' => self::ASKS_EACH,
    'mcp_tools_get_vocabularies' => self::TO_WRITE,
    'mcp_tools_list_available' => self::CODE,
    'mcp_tools_list_content_types' => self::TO_WRITE,
    'mcp_tools_search_content' => self::ASKS_EACH,
    'mcp_translate_get_config' => self::ASKS_EACH,
    'mcp_translate_get_entity' => self::ASKS_EACH,
    'mcp_undo_recent' => self::ASKS_EACH,
  ];

  /**
   * Each read tool is on one side, and no write tool names a permission.
   */
  public function testEachReadToolIsDecided(): void {
    $undecided = $both = $writes = $seen = [];
    foreach (self::tools() as $id => [$class, $reads]) {
      $names = $class::drupalPermissions() !== [];
      if (!$reads) {
        // A write asks in its service, for what it changes.
        if ($names) {
          $writes[] = $id;
        }
        continue;
      }
      $seen[] = $id;
      if (!$names && !isset(self::WITHOUT[$id])) {
        $undecided[] = $id;
      }
      if ($names && isset(self::WITHOUT[$id])) {
        $both[] = $id;
      }
    }
    // The walk itself has to work: there are 118 read tools now.
    $this->assertGreaterThan(110, count($seen));
    $this->assertSame([], $undecided, 'These read tools name no permission of Drupal, and no reason is given here.');
    $this->assertSame([], $both, 'These name a permission, so the reason here is no longer true.');
    $this->assertSame([], $writes, 'A write asks in its service.');
    $this->assertSame([], array_values(array_diff(array_keys(self::WITHOUT), $seen)), 'No such read tool.');
  }

  /**
   * Every tool of the module and its submodules, by ID.
   *
   * Read from the files, so a tool whose contributed module is not here is
   * looked at as well.
   *
   * @return array<string, array{class-string<\Drupal\mcp_tools\Tool\McpToolsToolBase>, bool}>
   *   The class, and whether the tool only reads.
   */
  private static function tools(): array {
    $root = dirname(__DIR__, 4);
    $tools = [];
    foreach (array_merge(glob("$root/src/Plugin/tool/Tool/*.php"), glob("$root/modules/*/src/Plugin/tool/Tool/*.php")) as $file) {
      $module = preg_match('#/modules/([a-z_]+)/src/#', substr($file, strlen($root)), $match) ? $match[1] : 'mcp_tools';
      $class = "Drupal\\$module\\Plugin\\tool\\Tool\\" . basename($file, '.php');
      if (!class_exists($class)) {
        require_once $file;
      }
      $reflection = new \ReflectionClass($class);
      $attribute = $reflection->getAttributes(Tool::class)[0] ?? NULL;
      if ($attribute === NULL || !$reflection->isSubclassOf(McpToolsToolBase::class)) {
        continue;
      }
      $arguments = $attribute->getArguments();
      $tools[$arguments['id']] = [$class, in_array($arguments['operation'], [ToolOperation::Read, ToolOperation::Explain], TRUE)];
    }
    return $tools;
  }

}
