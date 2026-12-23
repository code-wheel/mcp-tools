<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote\Unit\Controller;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\mcp_tools\Mcp\Error\ToolErrorHandlerInterface;
use Drupal\mcp_tools\Mcp\Prompt\PromptRegistry;
use Drupal\mcp_tools\Mcp\Resource\ResourceRegistry;
use Drupal\mcp_tools\Mcp\ServerConfigRepository;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools_remote\Controller\McpToolsRemoteController;
use Drupal\mcp_tools_remote\Service\ApiKeyManager;
use Drupal\Tests\mcp_tools\Traits\StubUnlessExpectedTrait;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;
use Composer\InstalledVersions;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests for McpToolsRemoteController.
 */
#[CoversClass(McpToolsRemoteController::class)]
#[Group('mcp_tools_remote')]
final class McpToolsRemoteControllerTest extends UnitTestCase {

  use StubUnlessExpectedTrait;

  /**
   * The tests that set expectations on each shared double.
   *
   * @see self::doubleFor()
   */
  private const TESTS_WITH_EXPECTATIONS = [
    'apiKeyManager' => [
      'testHandleReturns401WhenInvalidApiKey',
      'testHandleExtractsApiKeyFromBearerHeader',
      'testHandleExtractsApiKeyFromXMcpApiKeyHeader',
    ],
    'accessManager' => [
      'testHandleSetsScopes',
      'testHandleDefaultsToReadScopeWhenNoIntersection',
    ],
    'serverConfigRepository' => [
      'testHandleReturns500WhenServerProfileNotFound',
      'testHandleReturns403WhenServerAccessDenied',
      'testHandleReturns403WhenHttpTransportNotAllowed',
      'testHandleReturns403WhenNoPermittedScopes',
    ],
    'entityTypeManager' => [
      'testHandleReturns500WhenExecutionUserNotFound',
      'testHandleReturns403WhenServerAccessDenied',
      'testHandleSetsClientIdFromApiKey',
      'testHandleSetsScopes',
      'testHandleDefaultsToReadScopeWhenNoIntersection',
      'testHandleSwitchesBackEvenOnException',
      'testHandleReturns500WhenExecutionUserIsBlocked',
    ],
    'accountSwitcher' => [
      'testHandleSetsClientIdFromApiKey',
      'testHandleSwitchesBackEvenOnException',
      'testHandleReturns500WhenExecutionUserIsBlocked',
    ],
  ];

  private ConfigFactoryInterface $configFactory;
  private ApiKeyManager $apiKeyManager;
  private AccessManager $accessManager;
  private PluginManagerInterface $toolManager;
  private ResourceRegistry $resourceRegistry;
  private PromptRegistry $promptRegistry;
  private ServerConfigRepository $serverConfigRepository;
  private ToolErrorHandlerInterface $toolErrorHandler;
  private EntityTypeManagerInterface $entityTypeManager;
  private AccountSwitcherInterface $accountSwitcher;
  private EventDispatcherInterface $eventDispatcher;
  private LoggerInterface $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->apiKeyManager = $this->doubleFor('apiKeyManager', ApiKeyManager::class);
    $this->accessManager = $this->doubleFor('accessManager', AccessManager::class);
    $this->toolManager = $this->createStub(PluginManagerInterface::class);
    $this->toolManager->method('getDefinitions')->willReturn([]);
    $this->resourceRegistry = $this->createStub(ResourceRegistry::class);
    $this->promptRegistry = $this->createStub(PromptRegistry::class);
    $this->serverConfigRepository = $this->doubleFor('serverConfigRepository', ServerConfigRepository::class);
    $this->toolErrorHandler = $this->createStub(ToolErrorHandlerInterface::class);
    $this->entityTypeManager = $this->doubleFor('entityTypeManager', EntityTypeManagerInterface::class);
    $this->accountSwitcher = $this->doubleFor('accountSwitcher', AccountSwitcherInterface::class);
    $this->eventDispatcher = $this->createStub(EventDispatcherInterface::class);
    $this->logger = $this->createStub(LoggerInterface::class);

    // Set up container with services and parameters for Drupal:: static calls.
    $loggerFactory = $this->createStub(LoggerChannelFactoryInterface::class);
    $loggerFactory->method('get')->willReturn($this->logger);
    $container = new ContainerBuilder();
    $container->set('logger.factory', $loggerFactory);
    $container->set('string_translation', $this->getStringTranslationStub());
    $container->set('cache.default', $this->createStub(CacheBackendInterface::class));
    $container->setParameter('app.root', '/tmp');
    \Drupal::setContainer($container);
  }

  private function createController(?ConfigFactoryInterface $configFactory = NULL): McpToolsRemoteController {
    return new McpToolsRemoteController(
      $configFactory ?? $this->configFactory,
      $this->apiKeyManager,
      $this->accessManager,
      $this->toolManager,
      $this->resourceRegistry,
      $this->promptRegistry,
      $this->serverConfigRepository,
      $this->toolErrorHandler,
      $this->entityTypeManager,
      $this->accountSwitcher,
      $this->eventDispatcher,
      $this->logger,
    );
  }

  private function createRemoteConfig(array $values = []): ImmutableConfig {
    $defaults = [
      'enabled' => TRUE,
      'uid' => 5,
      'allow_uid1' => FALSE,
      'allowed_ips' => [],
      'allowed_origins' => [],
      'server_id' => '',
      'server_name' => 'Test Server',
      'server_version' => '1.0.0',
      'pagination_limit' => 50,
      'include_all_tools' => FALSE,
      'gateway_mode' => FALSE,
    ];
    $values = array_merge($defaults, $values);

    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(fn(string $key) => $values[$key] ?? NULL);
    return $config;
  }

  private function createMainConfig(array $values = []): ImmutableConfig {
    $defaults = [
      'access.allowed_scopes' => ['read', 'write'],
    ];
    $values = array_merge($defaults, $values);

    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturnCallback(fn(string $key) => $values[$key] ?? NULL);
    return $config;
  }

  private function setupConfigFactory(ImmutableConfig $remoteConfig, ?ImmutableConfig $mainConfig = NULL): ConfigFactoryInterface {
    $mainConfig = $mainConfig ?? $this->createMainConfig();

    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturnCallback(
      fn(string $name) => match ($name) {
        'mcp_tools_remote.settings' => $remoteConfig,
        'mcp_tools.settings' => $mainConfig,
        default => $this->createStub(ImmutableConfig::class),
      }
    );
    return $configFactory;
  }

  public function testHandleReturns404WhenDisabled(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => FALSE]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');

    $response = $controller->handle($request);

    $this->assertSame(404, $response->getStatusCode());
    $this->assertSame('Not found.', $response->getContent());
  }

  public function testHandleReturns401WhenNoApiKey(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(NULL);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(401, $response->getStatusCode());
    $this->assertSame('Bearer realm="mcp_tools_remote"', $response->headers->get('WWW-Authenticate'));
  }

  public function testHandleReturns401WhenInvalidApiKey(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->with('invalid-key')->willReturn(NULL);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer invalid-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(401, $response->getStatusCode());
  }

  /**
   * A key we refuse is called invalid (RFC 6750 §3.1), in either header.
   */
  public function testHandleCallsARefusedKeyInvalid(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE]);
    $configFactory = $this->setupConfigFactory($remoteConfig);
    $this->apiKeyManager->method('validate')->willReturn(NULL);
    $controller = $this->createController($configFactory);

    foreach (['Authorization' => 'Bearer invalid-key', 'X-MCP-Api-Key' => 'invalid-key'] as $header => $value) {
      $request = Request::create('/_mcp_tools', 'POST');
      $request->headers->set($header, $value);
      $request->headers->set('Accept', 'application/json, text/event-stream');

      $response = $controller->handle($request);

      $this->assertSame(401, $response->getStatusCode());
      $this->assertSame('Bearer realm="mcp_tools_remote", error="invalid_token"', $response->headers->get('WWW-Authenticate'), $header);
    }
  }

  public function testHandleExtractsApiKeyFromBearerHeader(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE, 'uid' => 0]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->expects($this->once())
      ->method('validate')
      ->with('my-api-key')
      ->willReturn(['key_id' => 'test', 'scopes' => ['read']]);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer my-api-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    // Will fail at execution user check, but API key was validated.
    $response = $controller->handle($request);

    // 500 because uid=0 is not configured.
    $this->assertSame(500, $response->getStatusCode());
    $this->assertStringContainsString('Execution user not configured', $response->getContent());
  }

  public function testHandleExtractsApiKeyFromXMcpApiKeyHeader(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE, 'uid' => 0]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->expects($this->once())
      ->method('validate')
      ->with('header-api-key')
      ->willReturn(['key_id' => 'test', 'scopes' => ['read']]);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('X-MCP-Api-Key', 'header-api-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    // 500 because uid=0, but key was validated.
    $this->assertSame(500, $response->getStatusCode());
  }

  public function testHandleReturns404WhenIpNotAllowed(): void {
    $remoteConfig = $this->createRemoteConfig([
      'enabled' => TRUE,
      'allowed_ips' => ['192.168.1.0/24'],
    ]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [
      'REMOTE_ADDR' => '10.0.0.1',
    ]);
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(404, $response->getStatusCode());
  }

  public function testHandleAllowsRequestWhenIpInAllowlist(): void {
    $remoteConfig = $this->createRemoteConfig([
      'enabled' => TRUE,
      'allowed_ips' => ['192.168.1.0/24'],
      'uid' => 0,
    ]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [
      'REMOTE_ADDR' => '192.168.1.100',
    ]);
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    // Should pass IP check and fail at execution user (uid=0).
    $this->assertSame(500, $response->getStatusCode());
    $this->assertStringContainsString('Execution user not configured', $response->getContent());
  }

  public function testHandleReturns406WhenPostMissingAcceptHeaders(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Accept', 'text/html');

    $response = $controller->handle($request);

    $this->assertSame(406, $response->getStatusCode());
    $this->assertSame('Not acceptable.', $response->getContent());
  }

  public function testHandleReturns406WhenGetMissingEventStreamAccept(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'GET');
    $request->headers->set('Accept', 'application/json');

    $response = $controller->handle($request);

    $this->assertSame(406, $response->getStatusCode());
  }

  public function testHandleReturns500WhenExecutionUserNotConfigured(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE, 'uid' => 0]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(500, $response->getStatusCode());
    $this->assertStringContainsString('Execution user not configured', $response->getContent());
  }

  public function testHandleReturns500WhenUid1NotAllowed(): void {
    $remoteConfig = $this->createRemoteConfig([
      'enabled' => TRUE,
      'uid' => 1,
      'allow_uid1' => FALSE,
    ]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(500, $response->getStatusCode());
    $this->assertStringContainsString('uid 1 is not allowed', $response->getContent());
  }

  public function testHandleReturns500WhenExecutionUserNotFound(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE, 'uid' => 999]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);

    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(999)->willReturn(NULL);
    $this->entityTypeManager->method('getStorage')->with('user')->willReturn($userStorage);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(500, $response->getStatusCode());
    $this->assertStringContainsString('uid 999', $response->getContent());
    $this->assertStringContainsString('not found', $response->getContent());
  }

  public function testHandleReturns500WhenServerProfileNotFound(): void {
    $remoteConfig = $this->createRemoteConfig([
      'enabled' => TRUE,
      'uid' => 5,
      'server_id' => 'missing_profile',
    ]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);
    $this->serverConfigRepository->method('getServer')->with('missing_profile')->willReturn(NULL);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(500, $response->getStatusCode());
    $this->assertStringContainsString('missing_profile', $response->getContent());
  }

  public function testHandleReturns403WhenServerAccessDenied(): void {
    $remoteConfig = $this->createRemoteConfig([
      'enabled' => TRUE,
      'uid' => 5,
      'server_id' => 'restricted_server',
    ]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);
    $this->serverConfigRepository->method('getServer')
      ->with('restricted_server')
      ->willReturn(['id' => 'restricted_server', 'name' => 'Restricted']);
    $this->serverConfigRepository->method('checkAccess')
      ->willReturn(['allowed' => FALSE, 'message' => 'IP not allowed']);
    $this->serverConfigRepository->method('allowsTransport')->willReturn(TRUE);
    // The profile's callback is asked as the account the calls run as
    // (audit of 1.0.0-beta43), so the account is looked up first.
    $user = $this->createStub(UserInterface::class);
    $user->method('isActive')->willReturn(TRUE);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(5)->willReturn($user);
    $this->entityTypeManager->method('getStorage')->with('user')->willReturn($userStorage);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(403, $response->getStatusCode());
    $this->assertStringContainsString('IP not allowed', $response->getContent());
  }

  public function testHandleReturns403WhenHttpTransportNotAllowed(): void {
    $remoteConfig = $this->createRemoteConfig([
      'enabled' => TRUE,
      'uid' => 5,
      'server_id' => 'stdio_only',
    ]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);
    $this->serverConfigRepository->method('getServer')
      ->with('stdio_only')
      ->willReturn(['id' => 'stdio_only', 'transports' => ['stdio']]);
    $this->serverConfigRepository->method('checkAccess')
      ->willReturn(['allowed' => TRUE]);
    $this->serverConfigRepository->method('allowsTransport')
      ->with($this->anything(), 'http')
      ->willReturn(FALSE);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(403, $response->getStatusCode());
    $this->assertStringContainsString('HTTP transport', $response->getContent());
  }

  public function testHandleReturns403WhenNoPermittedScopes(): void {
    $remoteConfig = $this->createRemoteConfig([
      'enabled' => TRUE,
      'uid' => 5,
      'server_id' => 'admin_only',
    ]);
    $mainConfig = $this->createMainConfig(['access.allowed_scopes' => ['read']]);
    $configFactory = $this->setupConfigFactory($remoteConfig, $mainConfig);

    $this->apiKeyManager->method('validate')->willReturn([
      'key_id' => 'test',
      'scopes' => ['read'],
    ]);
    $this->serverConfigRepository->method('getServer')
      ->with('admin_only')
      ->willReturn(['id' => 'admin_only', 'scopes' => ['admin']]);
    $this->serverConfigRepository->method('checkAccess')
      ->willReturn(['allowed' => TRUE]);
    $this->serverConfigRepository->method('allowsTransport')
      ->willReturn(TRUE);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(403, $response->getStatusCode());
    $this->assertStringContainsString('no permitted scopes', $response->getContent());
  }

  public function testHandleReturns404WhenOriginMismatch(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [
      'HTTP_HOST' => 'example.com',
    ]);
    $request->headers->set('Origin', 'https://evil.com');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(404, $response->getStatusCode());
  }

  public function testHandleReturns404ForAnotherPortOfTheHost(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [
      'HTTP_HOST' => 'example.com',
    ]);
    // A page on another port of the host is another site (2026-11-28).
    $request->headers->set('Origin', 'https://example.com:8443');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    $this->assertSame(404, $response->getStatusCode());
  }

  public function testHandleAllowsMatchingOrigin(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE, 'uid' => 0]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [
      'HTTP_HOST' => 'example.com',
    ]);
    $request->headers->set('Origin', 'https://example.com');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    // Should pass origin check and fail at execution user.
    $this->assertSame(500, $response->getStatusCode());
    $this->assertStringContainsString('Execution user', $response->getContent());
  }

  public function testHandleAllowsOriginInAllowlist(): void {
    $remoteConfig = $this->createRemoteConfig([
      'enabled' => TRUE,
      'uid' => 0,
      'allowed_origins' => ['trusted.com', '*.example.com'],
    ]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST', [], [], [], [
      'HTTP_HOST' => 'other.com',
    ]);
    $request->headers->set('Origin', 'https://trusted.com');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $response = $controller->handle($request);

    // Should pass origin check.
    $this->assertSame(500, $response->getStatusCode());
    $this->assertStringContainsString('Execution user', $response->getContent());
  }

  public function testHandleSetsClientIdFromApiKey(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE, 'uid' => 5]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn([
      'key_id' => 'client_abc123',
      'scopes' => ['read'],
    ]);

    $user = $this->createStub(UserInterface::class);
    $user->method('isActive')->willReturn(TRUE);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(5)->willReturn($user);
    $this->entityTypeManager->method('getStorage')->with('user')->willReturn($userStorage);

    // Account switcher should be called.
    $this->accountSwitcher->expects($this->once())->method('switchTo')->with($user);
    $this->accountSwitcher->expects($this->once())->method('switchBack');

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    // This will fail because Mcp\Server class doesn't exist in unit test context.
    $response = $controller->handle($request);

    // Verify client ID was set on request.
    $this->assertSame('remote_key:client_abc123', $request->attributes->get('mcp_tools.client_id'));
  }

  public function testHandleSetsScopes(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE, 'uid' => 5]);
    $mainConfig = $this->createMainConfig(['access.allowed_scopes' => ['read', 'write', 'admin']]);
    $configFactory = $this->setupConfigFactory($remoteConfig, $mainConfig);

    $this->apiKeyManager->method('validate')->willReturn([
      'key_id' => 'test',
      'scopes' => ['read', 'write'],
    ]);

    $user = $this->createStub(UserInterface::class);
    $user->method('isActive')->willReturn(TRUE);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(5)->willReturn($user);
    $this->entityTypeManager->method('getStorage')->with('user')->willReturn($userStorage);

    // Access manager should receive intersected scopes.
    $this->accessManager->expects($this->once())
      ->method('setScopes')
      ->with(['read', 'write']);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    // Will fail at MCP SDK check but scopes were set.
    $controller->handle($request);
  }

  public function testHandleDefaultsToReadScopeWhenNoIntersection(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE, 'uid' => 5]);
    $mainConfig = $this->createMainConfig(['access.allowed_scopes' => ['admin']]);
    $configFactory = $this->setupConfigFactory($remoteConfig, $mainConfig);

    $this->apiKeyManager->method('validate')->willReturn([
      'key_id' => 'test',
      'scopes' => ['read', 'write'],
    ]);

    $user = $this->createStub(UserInterface::class);
    $user->method('isActive')->willReturn(TRUE);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(5)->willReturn($user);
    $this->entityTypeManager->method('getStorage')->with('user')->willReturn($userStorage);

    // When no intersection, defaults to ['read'].
    $this->accessManager->expects($this->once())
      ->method('setScopes')
      ->with(['read']);

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    $controller->handle($request);
  }

  public function testHandleSwitchesBackEvenOnException(): void {
    $remoteConfig = $this->createRemoteConfig(['enabled' => TRUE, 'uid' => 5]);
    $configFactory = $this->setupConfigFactory($remoteConfig);

    $this->apiKeyManager->method('validate')->willReturn([
      'key_id' => 'test',
      'scopes' => ['read'],
    ]);

    $user = $this->createStub(UserInterface::class);
    $user->method('isActive')->willReturn(TRUE);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(5)->willReturn($user);
    $this->entityTypeManager->method('getStorage')->with('user')->willReturn($userStorage);

    // switchBack should always be called.
    $this->accountSwitcher->expects($this->once())->method('switchTo');
    $this->accountSwitcher->expects($this->once())->method('switchBack');

    $controller = $this->createController($configFactory);
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');

    // This will fail at MCP SDK check but switchBack should still be called.
    $controller->handle($request);
  }

  public function testDnsRebindAllowedHostsExtractsHostnames(): void {
    $remoteConfig = $this->createRemoteConfig([
      'allowed_origins' => [
        'https://example.com',
        'app.example.com:8443',
        'Example.COM',
        '  ',
      ],
    ]);
    $controller = $this->createController($this->setupConfigFactory($remoteConfig));

    $method = new \ReflectionMethod($controller, 'dnsRebindAllowedHosts');
    $hosts = $method->invoke($controller, $remoteConfig);

    // Localhost variants stay allowed; config entries are reduced to
    // lowercased hostnames (scheme and port stripped) and deduplicated.
    $this->assertSame(
      ['localhost', '127.0.0.1', '[::1]', 'example.com', 'app.example.com'],
      $hosts,
    );
  }

  public function testDnsRebindAllowedHostsDefaultsToLocalhostOnly(): void {
    $remoteConfig = $this->createRemoteConfig(['allowed_origins' => []]);
    $controller = $this->createController($this->setupConfigFactory($remoteConfig));

    $method = new \ReflectionMethod($controller, 'dnsRebindAllowedHosts');

    $this->assertSame(
      ['localhost', '127.0.0.1', '[::1]'],
      $method->invoke($controller, $remoteConfig),
    );
  }

  /**
   * A host outside the allowed origins is refused, logged and explained.
   */
  public function testRefusedHostLogsTheHostAndWhatToSet(): void {
    $remoteConfig = $this->createRemoteConfig(['allowed_origins' => ['example.com', '*.example.org']]);
    $this->logger = $this->createMock(LoggerInterface::class);
    $controller = $this->createController($this->setupConfigFactory($remoteConfig));
    $method = new \ReflectionMethod($controller, 'refusedHost');
    $request = fn(string $host) => new ServerRequest('POST', 'http://localhost/_mcp_tools', ['Host' => $host]);
    // The gate, against the installed SDK's version (not against itself).
    $hostAlone = version_compare((string) InstalledVersions::getVersion('mcp/sdk'), '0.9.0-dev', '>=');
    $this->assertSame($hostAlone, (new \ReflectionMethod(McpToolsRemoteController::class, 'sdkChecksHostAlone'))->invoke(NULL));
    if (!$hostAlone) {
      // Up to mcp/sdk 0.8 the SDK decides alone, as before.
      $this->logger->expects($this->never())->method('warning');
      $this->assertNull($method->invoke($controller, $request('a-tunnel.ngrok-free.dev'), $remoteConfig));
      return;
    }
    // The hint adds the host after the two entries (index 2), not over the
    // first one (index 0).
    $this->logger->expects($this->exactly(2))->method('warning')
      ->with($this->logicalAnd($this->stringContains('allowed origins'), $this->stringContains('allowed_origins.@next')), $this->logicalOr(
        $this->equalTo(['@host' => 'a-tunnel.ngrok-free.dev', '@next' => 2]),
        $this->equalTo(['@host' => 'shop.example.org', '@next' => 2]),
      ));

    $response = $method->invoke($controller, $request('A-Tunnel.ngrok-free.dev'), $remoteConfig);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertStringContainsString('Invalid Host header', (string) $response->getContent());
    // A wildcard entry does not admit a host: the SDK matches exact names.
    $this->assertSame(403, $method->invoke($controller, $request('shop.example.org'), $remoteConfig)->getStatusCode());

    // What the SDK lets through, this lets through: listed hosts, any port.
    $this->assertNull($method->invoke($controller, $request('example.com'), $remoteConfig));
    $this->assertNull($method->invoke($controller, $request('EXAMPLE.com:8443'), $remoteConfig));
    $this->assertNull($method->invoke($controller, $request('localhost:8898'), $remoteConfig));
    $this->assertNull($method->invoke($controller, $request('[::1]:80'), $remoteConfig));
  }

  /**
   * A '*' entry admits any host, as it does in the SDK (on every version).
   */
  public function testRefusedHostLetsAnyHostThroughForStar(): void {
    $remoteConfig = $this->createRemoteConfig(['allowed_origins' => ['*']]);
    $controller = $this->createController($this->setupConfigFactory($remoteConfig));
    $method = new \ReflectionMethod($controller, 'refusedHost');
    $request = new ServerRequest('POST', 'http://localhost/_mcp_tools', ['Host' => 'anything.example']);
    $this->assertNull($method->invoke($controller, $request, $remoteConfig));
  }

  /**
   * A blocked execution user stops the endpoint.
   */
  public function testHandleReturns500WhenExecutionUserIsBlocked(): void {
    $configFactory = $this->setupConfigFactory($this->createRemoteConfig(['enabled' => TRUE, 'uid' => 5]));
    $this->apiKeyManager->method('validate')->willReturn(['key_id' => 'test', 'scopes' => ['read']]);
    $user = $this->createStub(UserInterface::class);
    $user->method('isActive')->willReturn(FALSE);
    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('load')->with(5)->willReturn($user);
    $this->entityTypeManager->method('getStorage')->with('user')->willReturn($userStorage);
    $this->accountSwitcher->expects($this->never())->method('switchTo');
    $request = Request::create('/_mcp_tools', 'POST');
    $request->headers->set('Authorization', 'Bearer test-key');
    $request->headers->set('Accept', 'application/json, text/event-stream');
    $response = $this->createController($configFactory)->handle($request);
    $this->assertSame(500, $response->getStatusCode());
    $this->assertStringContainsString('blocked', $response->getContent());
  }

  /**
   * Each API key has sessions of its own.
   */
  public function testSessionsAreKeptApartByKey(): void {
    $folder = new \ReflectionMethod(McpToolsRemoteController::class, 'sessionFolder');
    $controller = $this->createController($this->setupConfigFactory($this->createRemoteConfig()));
    $a = $folder->invoke($controller, 'read-key');
    $this->assertNotSame($a, $folder->invoke($controller, 'admin-key'));
    $this->assertSame($a, $folder->invoke($controller, 'read-key'));
    $this->assertStringNotContainsString('read-key', $a);
  }

}
