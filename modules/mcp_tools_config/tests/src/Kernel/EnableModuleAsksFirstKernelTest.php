<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_config\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;
use Drupal\Tests\mcp_tools\Traits\SdkSuspensionTrait;
use Drupal\tool\Tool\Invoker;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

/**
 * A module is enabled only after a person's yes, on every site.
 *
 * Other strong calls follow the site's setting for a client that cannot ask
 * (access.confirm_destructive_tools): a site from before 1.0.0-beta22, or
 * one that switched it off, runs them. Enabling a module runs code on the
 * site, so it needs a yes there too: from the client's user, or from a
 * person in Drupal through the approval queue.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_config')]
final class EnableModuleAsksFirstKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;
  use SdkSuspensionTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_config'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      // A site that does not insist on a yes for strong calls.
      ->set('access.confirm_destructive_tools', FALSE)
      ->save();
    $this->actAsSiteAdmin();
  }

  /**
   * Whether a module is enabled now.
   */
  private function enabled(string $module): bool {
    return \Drupal::moduleHandler()->moduleExists($module);
  }

  /**
   * Starts a call through MCP Tools' server, in a fiber as the SDK does.
   *
   * @return array{0: \Fiber, 1: object|null}
   *   The fiber, and the request the server wants the client to answer, or
   *   NULL when the call finished without asking.
   */
  private function start(bool $clientCanAsk): array {
    \Drupal::service('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $handler = new ToolApiCallToolHandler(
      \Drupal::service('plugin.manager.tool'),
      new NullLogger(),
      TRUE,
      'mcp_tools',
      new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()),
      NULL,
      \Drupal::service('event_dispatcher'),
      NULL,
      \Drupal::service('mcp_tools.access_manager'),
      \Drupal::service('mcp_tools.tool_call_context'),
    );
    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnCallback(
      static fn(string $key, mixed $default = NULL) => $key === 'client_capabilities'
        ? ($clientCanAsk ? ['elicitation' => []] : [])
        : $default,
    );
    $session->method('getId')->willReturn(Uuid::v4());
    $request = (new CallToolRequest('mcp_config_enable_module', ['module' => 'datetime_range']))->withId(1);

    $fiber = new \Fiber(static fn() => $handler->handle($request, $session));
    $value = $fiber->start();
    while (!$fiber->isTerminated() && $this->suspendedRequest($value) === NULL) {
      $value = $fiber->resume();
    }
    return [$fiber, $fiber->isTerminated() ? NULL : $this->suspendedRequest($value)];
  }

  /**
   * Gives the client's answer and runs the call to its end.
   */
  private function answer(\Fiber $fiber, array $answer): Response {
    $fiber->resume(new Response(1, $answer));
    while (!$fiber->isTerminated()) {
      $fiber->resume();
    }
    return $fiber->getReturn();
  }

  /**
   * A client that cannot ask its user is refused, whatever the setting.
   */
  public function testAClientThatCannotAskIsRefused(): void {
    [$fiber, $asked] = $this->start(FALSE);
    $this->assertNull($asked);
    $result = $fiber->getReturn()->result;
    $this->assertTrue($result->isError, json_encode($result->structuredContent));
    $this->assertStringContainsString('cannot ask', $result->structuredContent['message']);
    $this->assertFalse($this->enabled('datetime_range'), 'The module was enabled without a yes.');
  }

  /**
   * A client that can ask asks its user; a no enables nothing.
   */
  public function testTheUserIsAskedAndDecides(): void {
    [$fiber, $asked] = $this->start(TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringContainsString('datetime_range', $asked->message);
    $this->answer($fiber, ['action' => 'decline']);
    $this->assertFalse($this->enabled('datetime_range'));

    [$fiber, $asked] = $this->start(TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]]);
    $this->assertTrue($response->result->structuredContent['success'] ?? FALSE, json_encode($response->result->structuredContent));
    $this->assertTrue($this->enabled('datetime_range'));
  }

  /**
   * Nobody can be asked on the other ways in: Drupal AI, MCP Server.
   */
  public function testNobodyToAskOnTheOtherWaysIn(): void {
    \Drupal::service('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $definition = \Drupal::service('plugin.manager.tool')->getDefinition('mcp_config_enable_module');
    $outcome = \Drupal::service('mcp_tools.tool_policy')->run($definition, ['module' => 'datetime_range'], new Invoker('mcp_tools_ai'));
    $this->assertInstanceOf(ToolRefusal::class, $outcome);
    $this->assertFalse($this->enabled('datetime_range'), 'The module was enabled without a yes.');
  }

}
