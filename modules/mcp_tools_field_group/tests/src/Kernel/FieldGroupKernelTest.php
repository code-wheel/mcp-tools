<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_field_group\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\mcp_tools_field_group\Plugin\tool\Tool\SetFieldGroup;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;
use Drupal\user\Entity\User;

/**
 * Field groups on a form and a display: details, fieldsets and tabs.
 *
 * The content types of Drupal CMS group their fields (a details for the
 * SEO fields, tabs on the long forms); through MCP nothing could. The tools
 * write field_group's own settings on the display, as its Manage form
 * display does.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_field_group')]
final class FieldGroupKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'field_group', 'update', 'tool', 'mcp_tools', 'mcp_tools_field_group'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // Field Group is a contrib module: where it is not on the site, there
    // is nothing to test.
    if (!class_exists('Drupal\field_group\FieldGroupFormatterPluginManager')) {
      $this->markTestSkipped('Needs Field Group (drupal/field_group) on the site.');
    }
    parent::setUp();
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    $this->actAsSiteAdmin();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $form = EntityFormDisplay::create(['targetEntityType' => 'node', 'bundle' => 'article', 'mode' => 'default', 'status' => TRUE]);
    foreach (['field_summary', 'field_seo_title', 'field_seo_text'] as $weight => $name) {
      FieldStorageConfig::create(['field_name' => $name, 'entity_type' => 'node', 'type' => 'string'])->save();
      FieldConfig::create(['field_name' => $name, 'entity_type' => 'node', 'bundle' => 'article', 'label' => $name])->save();
      $form->setComponent($name, ['type' => 'string_textfield', 'weight' => $weight]);
    }
    $form->save();
  }

  /**
   * The service.
   */
  private function set(string $name, array $settings, string $context = 'form', string $mode = 'default'): array {
    return $this->container->get('mcp_tools_field_group.field_group')->setGroup('node', 'article', $context, $mode, $name, $settings);
  }

  /**
   * The groups on the form as field_group stores them.
   */
  private function stored(): array {
    $this->container->get('entity_type.manager')->getStorage('entity_form_display')->resetCache();
    return EntityFormDisplay::load('node.article.default')->getThirdPartySettings('field_group');
  }

  /**
   * A details group holds fields, and the list shows it and what is left.
   */
  public function testADetailsGroupHoldsFields(): void {
    $result = $this->set('seo', ['label' => 'SEO', 'children' => ['field_seo_title', 'seo_text']]);
    $this->assertTrue($result['success'] ?? FALSE, json_encode($result));
    $this->assertSame('group_seo', $result['data']['group']);
    $stored = $this->stored()['group_seo'] ?? [];
    $this->assertSame(['field_seo_title', 'field_seo_text'], $stored['children']);
    $this->assertSame('details', $stored['format_type']);
    $this->assertSame('SEO', $stored['label']);
    $this->assertSame('content', $stored['region']);

    $list = $this->container->get('mcp_tools_field_group.field_group')->listGroups('node', 'article', 'form', 'default');
    $this->assertTrue($list['success'], json_encode($list));
    $this->assertSame('group_seo', $list['data']['groups'][0]['name']);
    $this->assertContains('field_summary', $list['data']['ungrouped']);
    $this->assertNotContains('field_seo_title', $list['data']['ungrouped']);
  }

  /**
   * A field moves to the group it is put in; one group holds it.
   */
  public function testAFieldMovesBetweenGroups(): void {
    $this->set('seo', ['label' => 'SEO', 'children' => ['field_seo_title', 'field_seo_text']]);
    $result = $this->set('main', ['label' => 'Main', 'format_type' => 'fieldset', 'children' => ['field_summary', 'field_seo_text']]);
    $this->assertTrue($result['success'] ?? FALSE, json_encode($result));
    $this->assertStringContainsString('group_seo', $result['data']['message']);
    $stored = $this->stored();
    $this->assertSame(['field_seo_title'], $stored['group_seo']['children']);
    $this->assertSame(['field_summary', 'field_seo_text'], $stored['group_main']['children']);
  }

  /**
   * Tabs hold tab groups; a tab goes in tabs.
   */
  public function testTabs(): void {
    $this->assertTrue($this->set('tabs', ['label' => 'Tabs', 'format_type' => 'tabs'])['success'] ?? FALSE);
    $first = $this->set('content_tab', ['label' => 'Content', 'format_type' => 'tab', 'parent' => 'group_tabs', 'children' => ['field_summary']]);
    $this->assertTrue($first['success'] ?? FALSE, json_encode($first));
    $this->assertTrue($this->set('seo_tab', ['label' => 'SEO', 'format_type' => 'tab', 'parent' => 'tabs', 'children' => ['field_seo_title']])['success'] ?? FALSE);
    $stored = $this->stored();
    $this->assertSame(['group_content_tab', 'group_seo_tab'], $stored['group_tabs']['children']);
    $this->assertSame('group_tabs', $stored['group_seo_tab']['parent_name']);

    // A tab outside tabs, and a field straight in tabs, are refused.
    $loose = $this->set('loose_tab', ['label' => 'Loose', 'format_type' => 'tab', 'children' => ['field_seo_text']]);
    $this->assertFalse($loose['success']);
    $this->assertStringContainsString('tabs', $loose['error']);
    $field = $this->set('tabs', ['children' => ['field_seo_text']]);
    $this->assertFalse($field['success']);
    $this->assertStringContainsString('tab', $field['error']);
  }

  /**
   * What is not there is refused with what is.
   */
  public function testWhatIsNotThereIsNamed(): void {
    $noField = $this->set('seo', ['label' => 'SEO', 'children' => ['field_nope']]);
    $this->assertFalse($noField['success']);
    $this->assertStringContainsString('field_seo_title', $noField['error']);

    $noType = $this->set('seo', ['label' => 'SEO', 'format_type' => 'accordion']);
    $this->assertFalse($noType['success']);
    $this->assertStringContainsString('details', $noType['error']);

    $noSetting = $this->set('seo', ['label' => 'SEO', 'format_settings' => ['colour' => 'red']]);
    $this->assertFalse($noSetting['success']);
    $this->assertStringContainsString('open', $noSetting['error']);

    // A view mode with no settings of its own.
    $teaser = $this->set('seo', ['label' => 'SEO'], 'view', 'teaser');
    $this->assertFalse($teaser['success']);
    $this->assertStringContainsString('teaser', $teaser['error']);
    $this->assertSame([], $this->stored());
  }

  /**
   * The write scope, and Drupal's own permission for the form display.
   */
  public function testWriteScopeAndDrupalsPermission(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $this->assertFalse($this->set('seo', ['label' => 'SEO'])['success']);

    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $builder = User::create(['name' => 'builder', 'status' => 1]);
    $builder->save();
    $this->container->get('current_user')->setAccount($builder);
    $denied = $this->set('seo', ['label' => 'SEO']);
    $this->assertFalse($denied['success']);
    $this->assertStringContainsString('may not update entity_form_display', $denied['error']);
    $this->assertSame([], $this->stored());
  }

  /**
   * Groups in groups, kept right on both sides, and never in themselves.
   *
   * A group in itself, at any depth, hides its fields from the form, and
   * Field UI's table never finishes laying the groups out.
   */
  public function testGroupsInGroupsWithoutCycles(): void {
    $this->set('a', ['children' => ['field_summary']]);
    $this->set('b', ['children' => ['group_a']]);
    $this->set('c', []);
    $stored = $this->stored();
    $this->assertSame('group_b', $stored['group_a']['parent_name']);

    // Moved by its own parent: the old parent lets it go.
    $this->assertTrue($this->set('a', ['parent' => 'group_c'])['success'] ?? FALSE);
    $stored = $this->stored();
    $this->assertSame([], $stored['group_b']['children']);
    $this->assertSame(['group_a'], $stored['group_c']['children']);
    $this->assertSame('group_c', $stored['group_a']['parent_name']);

    // In one call: hold a group and go in it.
    $one = $this->set('n', ['children' => ['group_c'], 'parent' => 'group_c']);
    $this->assertFalse($one['success']);
    $this->assertStringContainsString('inside itself', $one['error']);
    // Deeper: c holds a; a cannot hold c.
    $deep = $this->set('a', ['children' => ['group_c']]);
    $this->assertFalse($deep['success']);

    // A group that leaves a list is in no group: a later edit of it does
    // not put it back (and so make a cycle).
    $this->assertTrue($this->set('c', ['children' => []])['success'] ?? FALSE);
    $this->assertSame('', $this->stored()['group_a']['parent_name']);
    $this->assertTrue($this->set('c', ['parent' => 'group_a'])['success'] ?? FALSE);
    $this->assertTrue($this->set('a', ['label' => 'A again'])['success'] ?? FALSE);
    $stored = $this->stored();
    $this->assertSame('group_a', $stored['group_c']['parent_name']);
    $this->assertSame('', $stored['group_a']['parent_name']);
  }

  /**
   * Settings: the ones Field Group's form has, in their types, kept.
   */
  public function testFormatSettings(): void {
    // A description on details, the default format, and "false" read as
    // false.
    $made = $this->set('seo', ['format_settings' => ['description' => 'For search engines.', 'open' => 'false', 'classes' => 'seo wide']]);
    $this->assertTrue($made['success'] ?? FALSE, json_encode($made));
    $settings = $this->stored()['group_seo']['format_settings'];
    $this->assertSame('For search engines.', $settings['description']);
    $this->assertFalse($settings['open']);
    $this->assertSame('seo wide', $settings['classes']);

    // A label is changed; the settings stay.
    $this->set('seo', ['label' => 'Search']);
    $this->assertSame('For search engines.', $this->stored()['group_seo']['format_settings']['description']);

    // Another format: what both have stays, what details alone has goes.
    $this->assertTrue($this->set('seo', ['format_type' => 'fieldset'])['success'] ?? FALSE);
    $settings = $this->stored()['group_seo']['format_settings'];
    $this->assertSame('seo wide', $settings['classes']);
    $this->assertSame('For search engines.', $settings['description']);
    $this->assertArrayNotHasKey('open', $settings);

    // Values that do not fit.
    $this->assertFalse($this->set('seo', ['format_settings' => ['classes' => 'not a class!']])['success']);
    $this->assertFalse($this->set('seo', ['format_settings' => ['required_fields' => 'maybe']])['success']);
  }

  /**
   * A display's settings are config: config-only mode allows them.
   */
  public function testConfigOnlyModeAllowsIt(): void {
    $this->config('mcp_tools.settings')->set('access.config_only_mode', TRUE)->save();
    $this->assertTrue($this->set('seo', ['children' => ['field_seo_title']])['success'] ?? FALSE);
    $tool = $this->container->get('plugin.manager.tool')->getDefinition('mcp_field_group_set');
    $this->assertTrue(SetFieldGroup::accessFor($tool->getOperation(), $this->container->get('current_user'), $this->container->get('mcp_tools.access_manager'))->isAllowed());
  }

  /**
   * The view display, where a field is shown.
   */
  public function testTheViewDisplay(): void {
    $view = EntityViewDisplay::create(['targetEntityType' => 'node', 'bundle' => 'article', 'mode' => 'default', 'status' => TRUE]);
    $view->setComponent('field_summary', ['type' => 'string', 'weight' => 0])->save();
    $result = $this->set('top', ['format_type' => 'fieldset', 'children' => ['field_summary']], 'view');
    $this->assertTrue($result['success'] ?? FALSE, json_encode($result));
    $this->container->get('entity_type.manager')->getStorage('entity_view_display')->resetCache();
    $this->assertSame(['field_summary'], EntityViewDisplay::load('node.article.default')->getThirdPartySetting('field_group', 'group_top')['children']);
    $this->assertSame([], $this->stored(), 'The form got the view display\'s group.');
  }

  /**
   * A group made hidden on the site stays hidden, and the list says so.
   */
  public function testAHiddenGroupStaysHidden(): void {
    $form = EntityFormDisplay::load('node.article.default');
    $form->setThirdPartySetting('field_group', 'group_later', ['children' => ['field_summary'], 'label' => 'Later', 'parent_name' => '', 'region' => 'hidden', 'weight' => 5, 'format_type' => 'details', 'format_settings' => []])->save();
    $this->assertTrue($this->set('later', ['label' => 'Later on'])['success'] ?? FALSE);
    $this->assertSame('hidden', $this->stored()['group_later']['region']);
    $list = $this->container->get('mcp_tools_field_group.field_group')->listGroups('node', 'article', 'form', 'default');
    $this->assertSame('hidden', $list['data']['groups'][0]['region']);
    $this->assertStringContainsString('Hidden', $list['data']['message']);
  }

  /**
   * The groups are listed for who may manage the form, as its page asks.
   */
  public function testTheListAsksDrupal(): void {
    $list = fn(): array => $this->container->get('mcp_tools_field_group.field_group')->listGroups('node', 'article', 'form', 'default');
    $this->assertTrue($list()['success']);
    $someone = User::create(['name' => 'someone', 'status' => 1]);
    $someone->save();
    $this->container->get('current_user')->setAccount($someone);
    $this->assertSame('ACCESS_DENIED', $list()['code'] ?? NULL);
  }

  /**
   * An HTML element group takes plain attributes, not ones that run script.
   */
  public function testAnAttributeThatRunsScriptIsRefused(): void {
    foreach (['onmouseover="alert(1)"', 'class="a" onclick="x"', 'x/onfocus="x"', 'style="color:red"', 'data-a=""onclick="x"', 'autofocus', 'data-hx-get="/x"'] as $given) {
      $result = $this->set('box', ['format_type' => 'html_element', 'format_settings' => ['attributes' => $given]]);
      $this->assertFalse($result['success'], "$given: " . json_encode($result));
    }
    foreach (['script', 'style', 'IFRAME', 'div onclick'] as $element) {
      $result = $this->set('box', ['format_type' => 'html_element', 'format_settings' => ['element' => $element]]);
      $this->assertFalse($result['success'], "$element: " . json_encode($result));
    }
    $result = $this->set('box', ['format_type' => 'html_element', 'format_settings' => ['element' => 'section', 'attributes' => 'class="a b" role="note" aria-label="Notes" data-x="1" lang="en" title="T" dir="ltr" id="n"']]);
    $this->assertTrue($result['success'], json_encode($result));
  }

}
