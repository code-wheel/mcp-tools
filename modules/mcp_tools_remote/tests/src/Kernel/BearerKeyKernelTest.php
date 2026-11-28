<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Symfony\Component\HttpFoundation\Request;

/**
 * An API key sent as "Authorization: Bearer" reaches the endpoint.
 *
 * The request goes through Drupal's HTTP kernel, so through its
 * authentication providers. Simple OAuth's provider is global and takes
 * every request with a Bearer header unless the route opts out: on a site
 * with Simple OAuth (MCP Server's OAuth, Agent Access) our API key was
 * refused as a broken OAuth token before our controller saw it.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools_remote')]
final class BearerKeyKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_remote'];

  /**
   * The API key the requests carry.
   */
  private string $key = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools', 'mcp_tools_remote']);
    // uid 1 first, then the account the endpoint runs as.
    $this->createUser();
    $runner = $this->createUser();
    $this->config('mcp_tools_remote.settings')->set('enabled', TRUE)->set('uid', (int) $runner->id())->save();
    $this->key = $this->container->get('mcp_tools_remote.api_key_manager')->createKey('test', ['read'])['api_key'];
  }

  /**
   * Sends an MCP initialize request with the key in the given header.
   */
  private function initialize(string $header, string $value): string {
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [], json_encode([
      'jsonrpc' => '2.0',
      'id' => 1,
      'method' => 'initialize',
      'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']],
    ]));
    $request->headers->set('Content-Type', 'application/json');
    $request->headers->set('Accept', 'application/json, text/event-stream');
    $request->headers->set($header, $value);
    $response = $this->container->get('http_kernel')->handle($request);
    $body = (string) $response->getContent();
    $this->assertSame(200, $response->getStatusCode(), substr($body, 0, 300));
    return $body;
  }

  /**
   * Without Simple OAuth: both ways of sending the key reach the server.
   */
  public function testTheKeyReachesTheServer(): void {
    $this->container->get('router.builder')->rebuild();
    $this->assertStringContainsString('serverInfo', $this->initialize('Authorization', 'Bearer ' . $this->key));
    $this->assertStringContainsString('serverInfo', $this->initialize('X-MCP-Api-Key', $this->key));
  }

  /**
   * With Simple OAuth on, the Bearer key still reaches the server.
   */
  public function testTheKeyReachesTheServerOnASiteWithSimpleOauth(): void {
    if (!$this->container->get('extension.list.module')->exists('simple_oauth')) {
      $this->markTestSkipped('Needs simple_oauth in the codebase (the eval site has it).');
    }
    $this->enableModules(['serialization', 'options', 'path_alias', 'file', 'image', 'consumers', 'simple_oauth']);
    // Simple OAuth finds the route by its path, through the aliases: a site
    // has the table, and without it the opt-out is never read.
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->container->get('router.builder')->rebuild();
    $this->assertStringContainsString('serverInfo', $this->initialize('Authorization', 'Bearer ' . $this->key));
  }

}
