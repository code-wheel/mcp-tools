<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Form\SettingsForm;
use Drupal\mcp_tools\Mcp\McpToolsServerFactory;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\NullLogger;

/**
 * A site chooses which other modules' tools its server offers.
 *
 * "Expose all Tool API tools" offered every module's tools at once, and a
 * module enabled later was offered without a word. MCP Server's bridge has
 * a site builder pick its tools. Now a site picks modules: a site that
 * never chose keeps all, as before; once it chose, a module it did not
 * tick is offered nowhere (2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class OtherModulesKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'foreign_tool_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write', 'admin'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * The tool IDs a server that offers all tools lists.
   *
   * @return string[]
   *   Plugin IDs.
   */
  private function listed(bool $all = TRUE): array {
    $factory = new McpToolsServerFactory(
      $this->container->get('plugin.manager.tool'),
      new ToolApiSchemaConverter(),
      new NullLogger(),
      $this->container->get('event_dispatcher'),
      accessManager: $this->container->get('mcp_tools.access_manager'),
    );
    return array_keys($factory->listedTools($all)[0]);
  }

  /**
   * Whether a call by name of another module's tool reaches it.
   */
  private function reachable(string $tool): bool {
    $handler = new ToolApiCallToolHandler(
      $this->container->get('plugin.manager.tool'),
      new NullLogger(),
      TRUE,
      'mcp_tools',
      new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()),
      NULL,
      $this->container->get('event_dispatcher'),
      NULL,
      $this->container->get('mcp_tools.access_manager'),
      $this->container->get('mcp_tools.tool_call_context'),
    );
    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnArgument(1);
    return !$handler->handle((new CallToolRequest($tool, []))->withId(7), $session) instanceof Error;
  }

  /**
   * Never chose: every module; chose: those ticked, and ours always.
   */
  public function testTheSiteChoosesModules(): void {
    $this->assertContains('foreign_test_read', $this->listed(), 'A site that never chose lost other modules\' tools.');
    $this->assertNotContains('foreign_test_read', $this->listed(FALSE));
    $this->assertTrue($this->reachable('foreign_test_read'));

    $this->config('mcp_tools.settings')->set('access.other_modules', [])->save();
    $listed = $this->listed();
    $this->assertNotContains('foreign_test_read', $listed, 'A module the site did not tick is offered.');
    $this->assertContains('mcp_tools_list_config', $listed, 'MCP Tools\' own tools went with it.');
    $this->assertFalse($this->reachable('foreign_test_read'), 'A tool of a module the site did not tick runs when called by name.');

    $this->config('mcp_tools.settings')->set('access.other_modules', ['foreign_tool_test'])->save();
    $this->assertContains('foreign_test_read', $this->listed());
    $this->assertTrue($this->reachable('foreign_test_read'));
  }

  /**
   * A module that is uninstalled leaves the list, and is not ticked again.
   *
   * It came back ticked when it was enabled again (review of beta34,
   * 2026-11-28).
   */
  public function testAnUninstalledModuleLeavesTheList(): void {
    // The user module's own uninstall step clears this table.
    $this->installSchema('user', ['users_data']);
    $this->config('mcp_tools.settings')->set('access.other_modules', ['foreign_tool_test', 'some_other'])->save();
    $this->container->get('module_installer')->uninstall(['foreign_tool_test']);
    $this->assertSame(['some_other'], $this->config('mcp_tools.settings')->get('access.other_modules'));
  }

  /**
   * The settings form lists the modules with their tools and saves the pick.
   */
  public function testTheFormSavesThePick(): void {
    $form = $this->container->get('class_resolver')->getInstanceFromDefinition(SettingsForm::class);
    // A cached form is serialized: it has to come back with its services.
    $form = unserialize(serialize($form));
    $state = new FormState();
    $built = $this->container->get('form_builder')->buildForm($form, $state);
    $field = $built['access']['other_modules'] ?? NULL;
    $this->assertNotNull($field, 'The form has no choice of other modules\' tools.');
    $this->assertArrayHasKey('foreign_tool_test', $field['#options']);
    $this->assertContains('foreign_tool_test', $field['#default_value'], 'A site that never chose does not see its modules as offered.');

    $state = new FormState();
    // A programmed submit marks an unticked box with NULL; a browser sends
    // nothing for it.
    $state->setValues(['other_modules' => ['foreign_tool_test' => NULL]]);
    $this->container->get('form_builder')->submitForm($form, $state);
    $this->assertSame([], $state->getErrors(), implode(' ', array_map('strval', $state->getErrors())));
    $this->assertSame([], $this->config('mcp_tools.settings')->get('access.other_modules'));
    $this->assertNotContains('foreign_test_read', $this->listed());
  }

}
