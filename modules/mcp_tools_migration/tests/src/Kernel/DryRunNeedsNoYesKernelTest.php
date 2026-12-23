<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_migration\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\mcp_tools\Traits\SdkSuspensionTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tool\Tool\Invoker;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

/**
 * A dry run of an import writes nothing, so it needs no yes.
 *
 * The imports say they are destructive. With the site's default
 * (access.confirm_destructive_tools on) a dry run was refused where nobody
 * can be asked, and a client that can ask was asked to confirm a preview.
 * The framework turned the setting off to use the dry run at all
 * (2026-11-23). The import itself still needs a yes, on every way in.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_migration')]
final class DryRunNeedsNoYesKernelTest extends KernelTestBase {

  use SdkSuspensionTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update',
    'migrate', 'migrate_plus', 'tool', 'mcp_tools', 'mcp_tools_migration',
  ];

  /**
   * The arguments of an import of one article.
   */
  private const ARGUMENTS = ['content_type' => 'article', 'items' => [['title' => 'Dry']], 'key' => 'title'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.confirm_destructive_tools', TRUE)->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * How many articles there are.
   */
  private function articles(): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()->accessCheck(FALSE)->count()->execute();
  }

  /**
   * Calls the import through our server's handler.
   *
   * @return array{0: bool, 1: object|null}
   *   Whether the call ran to its end, and the question asked, if any.
   */
  private function overMcp(array $arguments, bool $clientCanAsk): array {
    $handler = new ToolApiCallToolHandler(
      $this->container->get('plugin.manager.tool'),
      new NullLogger(),
      FALSE,
      'mcp_tools',
      new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()),
      NULL,
      $this->container->get('event_dispatcher'),
      NULL,
      $this->container->get('mcp_tools.access_manager'),
      $this->container->get('mcp_tools.tool_call_context'),
    );
    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnCallback(
      static fn(string $key, mixed $default = NULL) => $key === 'client_capabilities'
        ? ($clientCanAsk ? ['elicitation' => []] : [])
        : $default,
    );
    $session->method('getId')->willReturn(Uuid::v4());
    $request = (new CallToolRequest('mcp_migration_import_json', $arguments))->withId(1);
    $fiber = new \Fiber(static fn() => $handler->handle($request, $session));
    $value = $fiber->start();
    while (!$fiber->isTerminated() && $this->suspendedRequest($value) === NULL) {
      $value = $fiber->resume();
    }
    if (!$fiber->isTerminated()) {
      return [FALSE, $this->suspendedRequest($value)];
    }
    $result = $fiber->getReturn()->result ?? NULL;
    return [!($result->isError ?? TRUE), NULL];
  }

  /**
   * A dry run runs on every way in; the import still needs a yes.
   */
  public function testADryRunNeedsNoYes(): void {
    $dry = self::ARGUMENTS + ['dry_run' => TRUE];

    // Our server, a client that cannot ask: the dry run runs, the import
    // is refused.
    $config = fn(): array => $this->container->get('config.storage')->listAll('migrate_plus.migration');
    $before = $config();
    [$ran] = $this->overMcp($dry, FALSE);
    $this->assertTrue($ran, 'A dry run was refused for want of a yes.');
    $this->assertSame(0, $this->articles(), 'The dry run wrote.');
    $this->assertSame($before, $config(), 'The dry run left a migration behind.');
    [$ran] = $this->overMcp(self::ARGUMENTS, FALSE);
    $this->assertFalse($ran, 'The import ran with nobody asked.');

    // A client that can ask is not asked about a dry run; it is about the
    // import.
    [$ran, $question] = $this->overMcp($dry, TRUE);
    $this->assertNull($question, 'The user was asked to confirm a dry run.');
    $this->assertTrue($ran);
    [, $question] = $this->overMcp(self::ARGUMENTS, TRUE);
    $this->assertNotNull($question, 'The import was not confirmed first.');

    // ToolPolicy, the way of Drupal AI and of MCP Server with
    // mcp_tools_policy.
    $policy = $this->container->get('mcp_tools.tool_policy');
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('mcp_migration_import_json');
    $this->assertNull($policy->admit($definition, $dry), 'ToolPolicy refused a dry run.');
    $this->assertInstanceOf(ToolRefusal::class, $policy->admit($definition, self::ARGUMENTS));

    // Tool API's runner for a caller that is not a person.
    $invocation = $this->container->get('tool.runner')->run('mcp_migration_import_json', $dry, [], new Invoker('tool_ai_connector'));
    $this->assertTrue($invocation->getResult()->isSuccess(), (string) $invocation->getResult()->getMessage());
    $invocation = $this->container->get('tool.runner')->run('mcp_migration_import_json', self::ARGUMENTS, [], new Invoker('tool_ai_connector'));
    $this->assertFalse($invocation->getResult()->isSuccess(), 'The import ran for a caller that asked no one.');
    $this->assertSame(0, $this->articles());
  }

}
