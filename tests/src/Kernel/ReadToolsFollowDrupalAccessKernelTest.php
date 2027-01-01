<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolDefinition;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The read tools show a user what Drupal's own pages would show them.
 *
 * With the tool permission alone a user read the log, the status report,
 * any configuration and every role's permissions (audit before 1.0.0).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ReadToolsFollowDrupalAccessKernelTest extends KernelTestBase {

  use RunsToolsTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'field_ui', 'filter', 'text', 'file', 'image', 'node', 'taxonomy', 'views', 'views_ui', 'block', 'config', 'dblog', 'update',
    'layout_discovery', 'layout_builder', 'link', 'menu_link_content', 'menu_ui', 'tool',
    'mcp_tools', 'mcp_tools_analysis', 'mcp_tools_blocks', 'mcp_tools_cache', 'mcp_tools_config', 'mcp_tools_cron', 'mcp_tools_image_styles',
    'mcp_tools_layout_builder', 'mcp_tools_recipes', 'mcp_tools_structure', 'mcp_tools_templates', 'mcp_tools_theme',
  ];

  /**
   * Inputs for the tools that need some.
   */
  private const INPUTS = [
    'mcp_config_diff' => ['config_name' => 'system.site'],
    'mcp_image_styles_get' => ['style_id' => 'thumbnail'],
    'mcp_layout_get' => ['entity_type' => 'node', 'bundle' => 'page'],
    'mcp_recipes_get' => ['recipe_name' => 'none'],
    'mcp_recipes_validate' => ['recipe_name' => 'none'],
    'mcp_structure_get_role_permissions' => ['id' => 'anonymous'],
    'mcp_theme_get_settings' => ['theme' => 'stark'],
    'mcp_tools_get_config' => ['name' => 'system.site'],
  ];

  /**
   * What a tool asks besides, for the part of the site the call names.
   */
  private const BESIDES = [
    'mcp_layout_get' => ['administer node display'],
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term', 'file', 'menu_link_content'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'image', 'mcp_tools']);
    $this->container->get('theme_installer')->install(['stark']);
    // User 1 has every permission and is none of the users below.
    $this->createUser();
  }

  /**
   * The read tools here that name a permission: [ID => definition].
   *
   * @return array<string, \Drupal\tool\Tool\ToolDefinition>
   *   The definitions.
   */
  private function named(): array {
    return array_filter(
      $this->container->get('plugin.manager.tool')->getDefinitions(),
      static fn($definition): bool => $definition instanceof ToolDefinition && McpToolsToolBase::owns($definition) && $definition->getClass()::drupalPermissions() !== [],
    );
  }

  /**
   * An account with every tool permission and these of Drupal.
   */
  private function account(array $permissions = []): AccountInterface {
    $all = array_keys($this->container->get('user.permissions')->getPermissions());
    return $this->createUser(array_merge(['access content'], array_values(preg_grep('/^mcp_tools use /', $all)), $permissions));
  }

  /**
   * Runs a tool as the server does, for this account.
   */
  private function read(string $id, AccountInterface $account, array $inputs = []): ExecutableResult {
    $this->setCurrentUser($account);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $this->assertTrue($this->container->get('plugin.manager.tool')->createInstance($id)->access($account), "$id is not offered with its tool permission.");
    return $this->runTool($id, $inputs + (self::INPUTS[$id] ?? []))->getResult();
  }

  /**
   * What a result says.
   */
  private function said(ExecutableResult $result): string {
    return McpToolsToolBase::plainMessage($result->getMessage());
  }

  /**
   * Each is refused without the permission, and says which one it needs.
   *
   * With any of those it names, Drupal's access no longer stops it.
   */
  public function testEachAsksItsPermission(): void {
    $named = $this->named();
    $this->assertGreaterThan(30, count($named));
    $known = $this->container->get('user.permissions')->getPermissions();
    $without = $this->account();
    foreach ($named as $id => $definition) {
      $permissions = $definition->getClass()::drupalPermissions();
      $result = $this->read($id, $without);
      $this->assertFalse($result->isSuccess(), "$id answered a user without " . implode(' or ', $permissions));
      $this->assertStringContainsString('that needs the permission "' . implode('" or "', $permissions) . '"', $this->said($result), $id);
      foreach ($permissions as $permission) {
        // A name with a typing mistake would lock out all but user 1.
        $this->assertArrayHasKey($permission, $known, "$id asks a permission that does not exist.");
        $this->assertStringNotContainsString('needs the permission', $this->said($this->read($id, $this->account([$permission, ...(self::BESIDES[$id] ?? [])]))), "$id with $permission");
      }
    }
  }

  /**
   * A site that keeps the tool permission alone keeps its reads.
   */
  public function testWithoutEntityAccessTheToolPermissionDecides(): void {
    $this->config('mcp_tools.settings')->set('access.entity_access', FALSE)->save();
    $account = $this->account();
    foreach (array_keys($this->named()) as $id) {
      $this->assertStringNotContainsString('needs the permission', $this->said($this->read($id, $account)), $id);
    }
  }

  /**
   * A refused read leaves a line in the audit log, as a refused write does.
   */
  public function testARefusedReadLeavesALine(): void {
    $this->read('mcp_tools_get_roles', $this->account());
    $lines = $this->container->get('database')->select('watchdog', 'w')->fields('w', ['message', 'variables'])->condition('type', 'mcp_tools')->execute()->fetchAll();
    $this->assertStringContainsString('mcp_tools_get_roles', json_encode(array_map(static fn($line): array => [$line->message, unserialize($line->variables, ['allowed_classes' => FALSE])], $lines)));
  }

  /**
   * The performance check leaves the log out for who may not read it.
   */
  public function testThePerformanceCheckLeavesTheLogOut(): void {
    $this->container->get('logger.factory')->get('php')->error('A secret path broke.');
    $this->container->get('logger.factory')->get('system')->error('Another.');
    $result = $this->read('mcp_analysis_performance', $this->account(['administer site configuration']));
    $this->assertTrue($result->isSuccess(), $this->said($result));
    $this->assertSame([], $result->getContextValues()['watchdog_errors']);
    $this->assertStringContainsString('access site reports', json_encode($result->getContextValues()['suggestions']));
    $both = $this->read('mcp_analysis_performance', $this->account(['administer site configuration', 'access site reports']));
    $this->assertStringContainsString('A secret path broke.', json_encode($both->getContextValues()['watchdog_errors']));
  }

  /**
   * A preview asks what the operation asks.
   */
  public function testAPreviewAsksForItsOperation(): void {
    $previews = [
      'export_config' => ['synchronize configuration', []],
      'delete_config' => ['synchronize configuration', ['config_name' => 'system.site']],
      'grant_permissions' => ['administer permissions', ['role' => 'anonymous', 'permissions' => ['access content']]],
      'delete_content_type' => ['administer content types', ['id' => 'page']],
      'add_field' => ['administer user fields', ['entity_type' => 'user', 'bundle' => 'user', 'field_name' => 'field_a']],
      'create_vocabulary' => ['administer taxonomy', ['id' => 'tags', 'label' => 'Tags']],
      'create_view' => ['administer views', ['id' => 'list', 'label' => 'List']],
    ];
    $preview = $this->container->get('mcp_tools_config.config_management');
    foreach ($previews as $operation => [$permission, $params]) {
      $this->setCurrentUser($this->account());
      $refused = $preview->previewOperation($operation, $params);
      $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, "$operation: " . json_encode($refused));
      $this->assertStringContainsString("\"$permission\"", $refused['error']);
      $this->setCurrentUser($this->account([$permission]));
      $this->assertNotSame('ACCESS_DENIED', $preview->previewOperation($operation, $params)['code'] ?? NULL, $operation);
    }
  }

  /**
   * The formats a user may write in, without who else may.
   */
  public function testTextFormatsAreThoseTheUserMayWriteIn(): void {
    FilterFormat::create(['format' => 'mine', 'name' => 'Mine'])->save();
    FilterFormat::create(['format' => 'theirs', 'name' => 'Theirs'])->save();
    $writer = $this->account(['use text format mine']);
    $listed = $this->read('mcp_list_text_formats', $writer)->getContextValues()['formats'];
    $this->assertContains('mine', array_column($listed, 'id'));
    $this->assertNotContains('theirs', array_column($listed, 'id'));
    $this->assertSame([], array_column($listed, 'roles'));
    $mine = $this->read('mcp_get_text_format', $writer, ['id' => 'mine']);
    $this->assertTrue($mine->isSuccess(), $this->said($mine));
    $this->assertArrayNotHasKey('roles', array_filter($mine->getContextValues(), static fn($value): bool => $value !== NULL), 'Who else may use a format.');
    $this->assertStringContainsString('"administer filters"', $this->said($this->read('mcp_get_text_format', $writer, ['id' => 'theirs'])));

    $manager = $this->account(['administer filters']);
    $listed = $this->read('mcp_list_text_formats', $manager)->getContextValues()['formats'];
    $this->assertContains('theirs', array_column($listed, 'id'));
    $this->assertSame(count($listed), count(array_column($listed, 'roles')));
    $roles = $this->read('mcp_get_text_format', $manager, ['id' => 'mine'])->getContextValues()['roles'];
    $this->assertSame(array_column($listed, 'roles', 'id')['mine'], $roles);
    $this->assertCount(1, $roles, 'The role of the writer above.');
  }

  /**
   * The resources and the site brief ask what the tools ask.
   */
  public function testResourcesAndThePromptAskTheSame(): void {
    $resources = $this->container->get('mcp_tools.resource_provider.core');
    $prompt = $this->container->get('mcp_tools.prompt_provider.core');
    $this->setCurrentUser($this->account());
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    foreach ([$resources->getSiteStatus(), $resources->getSiteSnapshot(), $resources->getSystemRequirements()] as $answer) {
      $this->assertSame(['error'], array_keys($answer));
      $this->assertStringContainsString('"administer site configuration"', $answer['error']);
    }
    $this->assertStringContainsString('"export configuration"', $resources->readConfig('system.site')['error']);
    $this->assertStringContainsString('"administer site configuration"', $prompt->siteBriefPrompt()[0]->content->text);

    $this->setCurrentUser($this->account(['administer site configuration']));
    $snapshot = $resources->getSiteSnapshot();
    $this->assertArrayHasKey('site', $snapshot);
    $this->assertSame(['content_types', 'vocabularies'], array_keys($snapshot['blueprint']));
    $this->assertStringContainsString('"synchronize configuration"', $snapshot['config_drift']['note']);

    $this->setCurrentUser($this->account(['administer site configuration', 'administer permissions', 'synchronize configuration']));
    $snapshot = $resources->getSiteSnapshot();
    $this->assertArrayHasKey('roles', $snapshot['blueprint']);
    $this->assertArrayNotHasKey('views', $snapshot['blueprint']);
    $this->assertArrayNotHasKey('note', $snapshot['config_drift']);

    $this->setCurrentUser($this->account(['administer site configuration', 'administer views', 'administer menu', 'administer themes']));
    $this->assertSame(['content_types', 'vocabularies', 'views', 'menus', 'themes'], array_keys($resources->getSiteSnapshot()['blueprint']));
  }

  /**
   * A role goes into a template only for who may see its permissions.
   */
  public function testARoleInATemplateNeedsAdministerPermissions(): void {
    $this->createRole(['access content'], 'editor');
    $export = function (AccountInterface $account, array $roles): array {
      $this->setCurrentUser($account);
      $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
      return $this->container->get('mcp_tools_templates.template')->exportAsTemplate('mine', [], [], $roles);
    };
    $this->assertSame('ACCESS_DENIED', $export($this->account(), ['editor'])['code'] ?? NULL);
    $this->assertTrue($export($this->account(), [])['success']);
    $this->assertTrue($export($this->account(['administer permissions']), ['editor'])['success']);
  }

  /**
   * A count does not tell of terms and links the user may not see.
   */
  public function testCountsLeaveOutWhatIsNotSeen(): void {
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    Term::create(['vid' => 'tags', 'name' => 'Open', 'status' => 1])->save();
    Term::create(['vid' => 'tags', 'name' => 'Draft', 'status' => 0])->save();
    foreach (['Front' => 'internal:/', 'Reports' => 'internal:/admin/reports/dblog'] as $title => $uri) {
      MenuLinkContent::create(['title' => $title, 'link' => ['uri' => $uri], 'menu_name' => 'main', 'enabled' => 1])->save();
    }
    $this->container->get('router.builder')->rebuild();
    $terms = fn(AccountInterface $account): int => array_column($this->read('mcp_structure_list_vocabularies', $account)->getContextValues()['vocabularies'], 'term_count', 'id')['tags'];
    $links = fn(AccountInterface $account): int => array_column($this->read('mcp_tools_get_menus', $account)->getContextValues()['menus'], 'link_count', 'id')['main'];
    $reader = $this->account();
    $this->assertSame(1, $terms($reader));
    $this->assertSame(1, $links($reader));
    $manager = $this->account(['administer taxonomy', 'administer menu']);
    $this->assertSame(2, $terms($manager));
    $this->assertSame(2, $links($manager));
  }

  /**
   * A layout asks for Layout Builder and for the page it is on.
   */
  public function testALayoutAsksBothPermissions(): void {
    $layout = fn(array $permissions, string $type): string => $this->said($this->read('mcp_layout_get', $this->account($permissions), ['entity_type' => $type, 'bundle' => $type === 'node' ? 'page' : $type]));
    $this->assertStringContainsString('"configure any layout"', $layout(['administer node display'], 'node'));
    $this->assertStringContainsString('"administer user display"', $layout(['configure any layout', 'administer node display'], 'user'));
    $this->assertStringNotContainsString('needs the permission', $layout(['configure any layout', 'administer user display'], 'user'));
  }

  /**
   * How many accounts are blocked is for "administer users".
   */
  public function testTheNumberOfAccounts(): void {
    $this->createUser([], 'blocked', FALSE, ['status' => 0]);
    $total = fn(array $permissions): array => array_intersect_key($this->read('mcp_tools_get_users', $this->account($permissions))->getContextValues(), ['total_users' => 1, 'blocked_users' => 1]);
    $seen = $total([]);
    $all = $total(['administer users']);
    $this->assertSame(1, $all['blocked_users']);
    // One account more was made for the second read, and the blocked one.
    $this->assertSame($seen['total_users'] + 2, $all['total_users']);
  }

}
