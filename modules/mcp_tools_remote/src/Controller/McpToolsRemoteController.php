<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Controller;

use CodeWheel\McpSecurity\Validation\IpValidator;
use CodeWheel\McpSecurity\Validation\OriginValidator;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\mcp_tools\Mcp\Error\ToolErrorHandlerInterface;
use Drupal\mcp_tools\Mcp\McpToolsServerFactory;
use Drupal\mcp_tools\Mcp\MinimumLevelLogger;
use Drupal\mcp_tools\Mcp\Prompt\PromptRegistry;
use Drupal\mcp_tools\Mcp\Resource\ResourceRegistry;
use Drupal\mcp_tools\Mcp\Sdk;
use Drupal\mcp_tools\Mcp\ServerConfigRepository;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\McpClientBridge;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\mcp_tools\Service\SameOrigin;
use Drupal\mcp_tools_remote\Access\AllowedIpLine;
use Drupal\mcp_tools_remote\Service\ApiKeyManager;
use Drupal\mcp_tools_remote\Service\BearerAuthInterface;
use GuzzleHttp\Psr7\HttpFactory;
use Mcp\Server\Session\FileSessionStore;
use Mcp\Server\Transport\Http\Middleware\CorsMiddleware;
use Mcp\Server\Transport\Http\Middleware\DnsRebindingProtectionMiddleware;
use Mcp\Server\Transport\Http\Middleware\ProtocolVersionMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * HTTP endpoint for MCP Tools remote transport.
 */
final class McpToolsRemoteController implements ContainerInjectionInterface {

  /**
   * The white space JSON may start with.
   */
  private const JSON_SPACE = " \t\n\r";

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly ApiKeyManager $apiKeyManager,
    private readonly AccessManager $accessManager,
    private readonly PluginManagerInterface $toolManager,
    private readonly ResourceRegistry $resourceRegistry,
    private readonly PromptRegistry $promptRegistry,
    private readonly ServerConfigRepository $serverConfigRepository,
    private readonly ToolErrorHandlerInterface $toolErrorHandler,
    private readonly EntityTypeManagerInterface $entityTypeManagerService,
    private readonly AccountSwitcherInterface $accountSwitcher,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly LoggerInterface $logger,
    private readonly ?McpClientBridge $clientBridge = NULL,
    private readonly ?CacheBackendInterface $schemaCache = NULL,
    private readonly ?McpToolCallContext $toolCallContext = NULL,
    private readonly string $appRoot = '',
    private readonly ?BearerAuthInterface $bearerAuth = NULL,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('mcp_tools_remote.api_key_manager'),
      $container->get('mcp_tools.access_manager'),
      $container->get('plugin.manager.tool'),
      $container->get('mcp_tools.resource_registry'),
      $container->get('mcp_tools.prompt_registry'),
      $container->get('mcp_tools.server_config_repository'),
      $container->get('mcp_tools.tool_error_handler'),
      $container->get('entity_type.manager'),
      $container->get('account_switcher'),
      $container->get('event_dispatcher'),
      $container->get('logger.channel.mcp_tools_remote'),
      $container->get('mcp_tools.client_bridge'),
      $container->get('cache.default'),
      $container->get('mcp_tools.tool_call_context'),
      (string) $container->getParameter('app.root'),
      $container->has('mcp_tools_remote.bearer_auth') ? $container->get('mcp_tools_remote.bearer_auth') : NULL,
    );
  }

  /**
   * Handles MCP requests over HTTP using Streamable HTTP transport.
   */
  public function handle(Request $request): Response {
    $remoteConfig = $this->configFactory->get('mcp_tools_remote.settings');
    if (!$remoteConfig->get('enabled')) {
      return new Response('Not found.', 404);
    }

    // Security validations (IP, Origin, Accept header).
    $securityCheck = $this->performSecurityChecks($request, $remoteConfig);
    if ($securityCheck) {
      return $securityCheck;
    }

    if (Sdk::serverClass() === NULL) {
      return new Response('Missing dependency: mcp/sdk', 500);
    }

    // API key authentication. A Bearer value that is not one of our keys
    // may be a login token, when a module knows one (mcp_tools_oauth).
    $apiKey = $this->extractApiKey($request);
    $key = $apiKey ? $this->apiKeyManager->validate($apiKey) : NULL;
    $grant = NULL;
    if (!$key && $this->bearerAuth !== NULL && str_starts_with((string) $request->headers->get('Authorization', ''), 'Bearer ')) {
      $grant = $this->bearerAuth->authenticate($request);
    }
    if (!$key && !$grant) {
      $response = new JsonResponse(['error' => 'Authentication required'], 401);
      $challenge = $this->bearerAuth?->challenge($request) ?? 'Bearer realm="mcp_tools_remote"';
      // A key or token that was sent and refused is called invalid (RFC
      // 6750 §3.1): a client takes it as the signal to refresh or log in
      // again. A request that sent none gets no error code.
      if ($apiKey !== NULL && $apiKey !== '') {
        $challenge .= ', error="invalid_token"';
      }
      $response->headers->set('WWW-Authenticate', $challenge);
      return $response;
    }

    // One message a request, as MCP has it since 2025-06-18 and SDK 0.10
    // holds to. An older SDK ran several one after the other, and after a
    // call that rebuilt the container (a cache clear) the next ran with the
    // site's default scopes, and without what a login token leaves out of
    // its user's permissions (audit before 1.0.0).
    if (self::holdsSeveralMessages($request->getContent())) {
      return new JsonResponse([
        'jsonrpc' => '2.0',
        'id' => NULL,
        'error' => ['code' => -32600, 'message' => 'JSON-RPC batching is not supported; send one message per request.'],
      ], 400);
    }

    // Server profile validation.
    $serverConfig = $this->loadServerConfig($remoteConfig);
    if ($serverConfig instanceof Response) {
      return $serverConfig;
    }
    // Whether the profile takes HTTP at all, before anything else: it asks
    // nothing of the account (its permission callback does, below).
    if ($serverConfig && !$this->serverConfigRepository->allowsTransport($serverConfig, 'http')) {
      return new Response('Server profile does not allow HTTP transport.', 403);
    }

    // Set rate-limit client ID from API key, or from the token's client and
    // user.
    if (!empty($key['key_id']) && is_string($key['key_id'])) {
      $request->attributes->set('mcp_tools.client_id', 'remote_key:' . $key['key_id']);
    }
    if ($grant) {
      $request->attributes->set('mcp_tools.client_id', 'oauth:' . $grant->client . ':' . $grant->account->id());
    }

    // Resolve and set scopes: a token's go through the same caps as a key's.
    $scopeResult = $this->resolveScopes($key ?: ['scopes' => $grant->scopes], $serverConfig);
    if ($scopeResult instanceof Response) {
      return $scopeResult;
    }
    $this->accessManager->setScopes($scopeResult);

    // Resolve execution user: a token's own user, with Drupal's permissions
    // as its scopes let it have them; for an API key, the configured one.
    $accountResult = $grant ? $grant->account : $this->resolveExecutionAccount($remoteConfig);
    if ($accountResult instanceof Response) {
      return $accountResult;
    }
    // Nothing runs as uid 1 here unless the site said so, also for a token
    // of uid 1: Simple OAuth keeps uid 1's all-access pass for a token uid 1
    // authorized, whatever the scopes (found 2026-11-28).
    if ($grant && (int) $grant->account->id() === 1 && !$remoteConfig->get('allow_uid1')) {
      return new JsonResponse(['error' => 'This site does not run MCP calls as uid 1, the site admin. Log in as another user, or enable "Use site admin (uid 1)" in the remote settings.'], 403);
    }

    // Execute request as configured user.
    $this->accountSwitcher->switchTo($accountResult);
    try {
      // The profile's own check, as the account the calls run as: it was
      // asked as the anonymous user of the HTTP request, before the switch
      // (audit of 1.0.0-beta43). The STDIO server asks it after its own.
      $denied = $serverConfig ? $this->checkServerAccess($serverConfig, $request) : NULL;
      $response = $denied ?? $this->executeRequest($request, $remoteConfig, $serverConfig);
    }
    finally {
      $this->accountSwitcher->switchBack();
    }

    // A streamed (SSE) response runs the MCP request loop while the body is
    // sent — after this method has returned and the switchBack() above has
    // already reverted to the anonymous user. Re-apply the execution account
    // around the streaming callback so tool execution keeps the configured
    // user's permissions.
    if ($response instanceof StreamedResponse) {
      $callback = $response->getCallback();
      if ($callback !== NULL) {
        $response->setCallback(function () use ($callback, $accountResult): void {
          $this->accountSwitcher->switchTo($accountResult);
          try {
            $callback();
          }
          finally {
            $this->accountSwitcher->switchBack();
          }
        });
      }
    }

    return $response;
  }

  /**
   * Whether an SDK before 0.10 takes a body for more than one message.
   *
   * It decodes an object into a PHP array and asks whether that is a list:
   * {"0": ..., "1": ...} is one as much as [..., ...].
   */
  private static function holdsSeveralMessages(string $body): bool {
    if (str_starts_with(ltrim($body, self::JSON_SPACE), '[')) {
      return TRUE;
    }
    $decoded = json_decode($body, TRUE);
    return is_array($decoded) && $decoded !== [] && array_is_list($decoded);
  }

  /**
   * Performs IP, Origin, and Accept header security checks.
   */
  private function performSecurityChecks(Request $request, $remoteConfig): ?Response {
    // IP allowlist check.
    // A wrong line matches nobody. The list is empty, which is no limit, only
    // when nothing is written in it: one with wrong lines alone lets nobody in.
    $configured = $remoteConfig->get('allowed_ips');
    $lines = is_array($configured) ? array_filter(array_map('trim', $configured), 'strlen') : [];
    if ($lines !== []) {
      $allowedIps = array_values(array_filter($lines, AllowedIpLine::isValid(...)));
      $ipValidator = new IpValidator($allowedIps);
      $clientIp = $request->getClientIp();
      // The validator takes an empty list for "anyone".
      if ($allowedIps === [] || !$clientIp || !$ipValidator->isAllowed($clientIp)) {
        return new Response('Not found.', 404);
      }
    }

    // Origin allowlist check.
    $allowedOrigins = $this->normalizeConfigList($remoteConfig->get('allowed_origins'));
    $originCheck = $this->validateOrigin($request, $allowedOrigins);
    if ($originCheck) {
      return $originCheck;
    }

    // Accept header check.
    return $this->validateAcceptHeader($request);
  }

  /**
   * Loads the server config if specified.
   *
   * @return array|Response|null
   *   Server config array, error Response, or NULL if no profile configured.
   */
  private function loadServerConfig($remoteConfig): array|Response|null {
    $serverId = trim((string) ($remoteConfig->get('server_id') ?? ''));
    if ($serverId === '') {
      return NULL;
    }

    $serverConfig = $this->serverConfigRepository->getServer($serverId);
    if (!$serverConfig) {
      return new Response('Configured MCP server profile not found: ' . $serverId, 500);
    }

    return $serverConfig;
  }

  /**
   * Checks server profile access and transport permissions.
   */
  private function checkServerAccess(array $serverConfig, Request $request): ?Response {
    $access = $this->serverConfigRepository->checkAccess($serverConfig, $request);
    if (!$access['allowed']) {
      return new Response($access['message'] ?? 'Access denied.', 403);
    }
    return NULL;
  }

  /**
   * Resolves effective scopes from key and server config.
   *
   * @return array|Response
   *   Array of scopes or error Response.
   */
  private function resolveScopes(array $key, ?array $serverConfig): array|Response {
    $allowedScopes = $this->configFactory->get('mcp_tools.settings')->get('access.allowed_scopes') ?? ['read'];
    $scopes = array_values(array_intersect($key['scopes'] ?? ['read'], $allowedScopes));
    if (empty($scopes)) {
      $scopes = ['read'];
    }

    if ($serverConfig && !empty($serverConfig['scopes'])) {
      $scopes = array_values(array_intersect($scopes, (array) $serverConfig['scopes']));
      if (empty($scopes)) {
        return new Response('Access denied: no permitted scopes for this server profile.', 403);
      }
    }

    return $scopes;
  }

  /**
   * Resolves and validates the execution user account.
   *
   * @return \Drupal\user\UserInterface|Response
   *   User account or error Response.
   */
  private function resolveExecutionAccount($remoteConfig): mixed {
    $uid = (int) ($remoteConfig->get('uid') ?? 0);
    if ($uid === 0) {
      return new Response('Execution user not configured. Visit /admin/config/services/mcp-tools/remote to set up.', 500);
    }

    $allowUid1 = (bool) $remoteConfig->get('allow_uid1');
    if ($uid === 1 && !$allowUid1) {
      return new Response('Execution user uid 1 is not allowed. Enable "Use site admin (uid 1)" in remote settings to override.', 500);
    }

    $account = $this->entityTypeManagerService->getStorage('user')->load($uid);
    if (!$account) {
      return new Response('Configured execution user (uid ' . $uid . ') not found.', 500);
    }
    // Drupal's permission checks do not look at this: a blocked account kept
    // all its permissions here.
    if (!$account->isActive()) {
      return new Response('Configured execution user (uid ' . $uid . ') is blocked.', 500);
    }

    return $account;
  }

  /**
   * The site's hash salt; none where Drupal's settings are not loaded.
   *
   * A site always has its settings loaded and a salt (Drupal installs no
   * site without one). Code run without a site, as a unit test, has no
   * settings at all; an empty salt on a site still stops here.
   */
  private static function salt(): string {
    try {
      return Settings::getHashSalt();
    }
    catch (\Error) {
      return '';
    }
  }

  /**
   * The folder of a key's sessions.
   *
   * A session is found by its id alone, so one key could answer a question
   * put to the session of another. Each key has a folder of its own.
   */
  private function sessionFolder(string $client): string {
    // Named by a keyed hash, and made here for this account alone: the
    // folder is in the temporary folder every account of the server
    // shares, its name was the hash of what others can know, and the SDK
    // makes it writable by the group (audit of 1.0.0-beta43).
    $name = substr(hash_hmac('sha256', $this->appRoot . "\0" . $client, self::salt()), 0, 32);
    $folder = rtrim(sys_get_temp_dir(), \DIRECTORY_SEPARATOR) . \DIRECTORY_SEPARATOR . 'mcp_tools_remote_sessions_' . $name;
    if (!is_dir($folder)) {
      @mkdir($folder, 0700, TRUE);
    }
    if (is_link($folder) || (is_dir($folder) && function_exists('posix_getuid') && fileowner($folder) !== posix_getuid())) {
      throw new \RuntimeException('The MCP session folder is not this site\'s own: ' . $folder);
    }
    @chmod($folder, 0700);
    return $folder;
  }

  /**
   * Executes the MCP request via the transport.
   */
  private function executeRequest(Request $request, $remoteConfig, ?array $serverConfig): Response {
    // Persistent schema cache: the stateless HTTP transport rebuilds the
    // server per request; caching converted schemas turns an O(tools)
    // per-call cost into a one-time warm-up.
    $schemaConverter = new ToolApiSchemaConverter($this->schemaCache);
    $serverFactory = new McpToolsServerFactory(
      $this->toolManager,
      $schemaConverter,
      $this->logger,
      $this->eventDispatcher,
      $this->resourceRegistry,
      $this->promptRegistry,
      $this->toolErrorHandler,
      $this->clientBridge,
      $this->accessManager,
      $this->toolCallContext,
    );

    $serverParams = $this->resolveServerParams($remoteConfig, $serverConfig);

    $server = $serverFactory->create(
      $serverParams['name'],
      $serverParams['version'],
      $serverParams['pagination_limit'],
      $serverParams['include_all_tools'],
      new FileSessionStore(
        $this->sessionFolder((string) $request->attributes->get('mcp_tools.client_id', '')),
        3600,
      ),
      3600,
      $serverParams['gateway_mode'],
      $serverParams['enable_resources'],
      $serverParams['enable_prompts'],
      $serverParams['grow_tools'],
      $serverParams['core_tools'],
    );

    $httpFactory = new HttpFactory();
    $psrHttpFactory = new PsrHttpFactory($httpFactory, $httpFactory, $httpFactory, $httpFactory);
    $psrRequest = $psrHttpFactory->createRequest($request);
    // SDK 0.6 knows an object by the first byte of the body. After a space it
    // took each value of the object for a message.
    $body = $request->getContent();
    if ($body !== ltrim($body, self::JSON_SPACE)) {
      $psrRequest = $psrRequest->withBody($httpFactory->createStream(ltrim($body, self::JSON_SPACE)));
    }

    $refused = $this->refusedHost($psrRequest, $remoteConfig);
    if ($refused !== NULL) {
      return $refused;
    }

    $transport = $this->createTransport($psrRequest, $httpFactory, $remoteConfig);

    $psrResponse = $server->run($transport);

    $streamed = !$psrResponse->getBody()->isSeekable();
    $foundationFactory = new HttpFoundationFactory();
    $response = $foundationFactory->createResponse($psrResponse, $streamed);
    $response->headers->set('Cache-Control', 'no-store');

    return $response;
  }

  /**
   * Creates the Streamable HTTP transport with a tailored host allowlist.
   *
   * The mcp/sdk (>= 0.3) installs DnsRebindingProtectionMiddleware with a
   * localhost-only allowlist by default, which rejects every non-local
   * deployment with "Forbidden: Invalid Host header.". Feed the middleware
   * the hostnames from allowed_origins so public deployments work once
   * their hostname is configured. The middleware matches literal hostnames
   * only; wildcard patterns (*.example.com) are still enforced by the
   * Origin validation in performSecurityChecks().
   */
  private function createTransport(ServerRequestInterface $psrRequest, HttpFactory $httpFactory, $remoteConfig): StreamableHttpTransport {
    // mcp/sdk 0.2.x has no HTTP middleware stack.
    if (!class_exists(DnsRebindingProtectionMiddleware::class)) {
      return new StreamableHttpTransport(
        $psrRequest,
        $httpFactory,
        $httpFactory,
        logger: new MinimumLevelLogger($this->logger),
      );
    }

    $dnsRebindArguments = [$this->dnsRebindAllowedHosts($remoteConfig)];
    // Up to mcp/sdk 0.8 the middleware compared the Origin header's host
    // with the host list above. From 0.9 it compares the whole Origin with
    // a list of full origins (scheme, host, port) of its own. The
    // allowed_origins setting holds host names and wildcards, not full
    // origins, and performSecurityChecks() has already applied it to this
    // request. So the SDK is told to leave Origin to that check; it still
    // validates Host.
    if (self::constructorAccepts(DnsRebindingProtectionMiddleware::class, 'allowedOrigins')) {
      $dnsRebindArguments[] = ['*'];
    }
    $middleware = [
      new CorsMiddleware(),
      new DnsRebindingProtectionMiddleware(...$dnsRebindArguments),
    ];
    // Up to mcp/sdk 0.7 a custom list replaces the whole default stack, so
    // the protocol version check has to be listed. From 0.8 the transport
    // applies it on its own, and listing it again logs a warning on every
    // request and rejects the newest protocol revision.
    if (!method_exists(StreamableHttpTransport::class, 'handshakeMiddleware')) {
      $middleware[] = new ProtocolVersionMiddleware();
    }

    return new StreamableHttpTransport(
      $psrRequest,
      $httpFactory,
      $httpFactory,
      logger: new MinimumLevelLogger($this->logger),
      middleware: $middleware,
    );
  }

  /**
   * Whether a class's constructor has a parameter of the given name.
   *
   * Lets one code base follow the SDK's constructors across versions.
   */
  private static function constructorAccepts(string $class, string $parameter): bool {
    foreach ((new \ReflectionMethod($class, '__construct'))->getParameters() as $candidate) {
      if ($candidate->getName() === $parameter) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Builds the DNS-rebind host allowlist from the Origin allowlist config.
   *
   * Accepts both bare hostnames and full origins (https://example.com) as
   * config entries; localhost variants are always allowed so local
   * development keeps working with an empty allowlist.
   *
   * @return list<string>
   *   Lowercased hostnames for DnsRebindingProtectionMiddleware.
   */
  protected function dnsRebindAllowedHosts($remoteConfig): array {
    $allowedHosts = ['localhost', '127.0.0.1', '[::1]'];
    $originValidator = new OriginValidator([]);
    foreach ($this->normalizeConfigList($remoteConfig->get('allowed_origins')) as $origin) {
      $host = $originValidator->extractHostname($origin);
      if ($host !== NULL) {
        $allowedHosts[] = $host;
      }
    }

    return array_values(array_unique($allowedHosts));
  }

  /**
   * Refuses a Host the SDK's DNS rebinding check would refuse, and says why.
   *
   * The SDK answers such a request with a bare 403 "Forbidden: Invalid Host
   * header." and logs nothing, so a site reached by a new address (a tunnel,
   * a new domain, a proxy that passes its own Host) fails after the client's
   * login with no trace on the site. This makes the same decision, with the
   * same host list and matching, logs the host and what to set, and answers
   * with the same 403. Only from mcp/sdk 0.9, whose check this is: up to
   * 0.8 the SDK compared the Origin's host when there was one, not Host, so
   * there it decides alone, as before.
   *
   * @return \Symfony\Component\HttpFoundation\Response|null
   *   The 403, or NULL when the SDK would let the request through.
   */
  protected function refusedHost(ServerRequestInterface $psrRequest, $remoteConfig): ?Response {
    if (!self::sdkChecksHostAlone()) {
      return NULL;
    }
    $header = $psrRequest->getHeaderLine('Host');
    if (str_starts_with($header, '[')) {
      $closing = strpos($header, ']');
      $hostname = $closing === FALSE ? '' : substr($header, 0, $closing + 1);
    }
    else {
      $hostname = explode(':', $header, 2)[0];
    }
    $hostname = strtolower($hostname);
    $allowed = $this->dnsRebindAllowedHosts($remoteConfig);
    if ($hostname !== '' && (in_array('*', $allowed, TRUE) || in_array($hostname, $allowed, TRUE))) {
      return NULL;
    }
    // One past the highest index adds the host (a smaller one replaces an
    // entry; a list may have gaps after a delete).
    $keys = array_filter(array_keys((array) ($remoteConfig->get('allowed_origins') ?? [])), 'is_int');
    $next = $keys === [] ? 0 : max($keys) + 1;
    $this->logger->warning(
      'Refused an MCP request for the host "@host": the remote endpoint answers only the host names in its allowed origins, and localhost. Add this exact host name (a wildcard entry does not count here) at /admin/config/services/mcp-tools/remote, or: drush config:set mcp_tools_remote.settings allowed_origins.@next @host',
      ['@host' => $hostname, '@next' => $next],
    );
    return new JsonResponse([
      'error' => 'Forbidden: Invalid Host header. This host is not among the allowed origins of the endpoint; the site log says what to set.',
    ], 403, ['Cache-Control' => 'no-store']);
  }

  /**
   * Whether the installed mcp/sdk checks Host alone (0.9 and later).
   *
   * From 0.9 its DnsRebindingProtectionMiddleware takes a list of full
   * origins of its own, and checks Host against the host list.
   */
  protected static function sdkChecksHostAlone(): bool {
    return class_exists(DnsRebindingProtectionMiddleware::class)
      && self::constructorAccepts(DnsRebindingProtectionMiddleware::class, 'allowedOrigins');
  }

  /**
   * Resolves server parameters from config and server profile.
   */
  private function resolveServerParams($remoteConfig, ?array $serverConfig): array {
    return [
      'name' => $serverConfig
        ? (string) ($serverConfig['name'] ?? 'Drupal MCP Tools')
        : (string) ($remoteConfig->get('server_name') ?? 'Drupal MCP Tools'),
      'version' => $serverConfig
        ? (string) ($serverConfig['version'] ?? '1.0.0')
        : (string) ($remoteConfig->get('server_version') ?? '1.0.0'),
      'pagination_limit' => $serverConfig
        ? (int) ($serverConfig['pagination_limit'] ?? 50)
        : (int) ($remoteConfig->get('pagination_limit') ?? 50),
      'include_all_tools' => $serverConfig
        ? (bool) ($serverConfig['include_all_tools'] ?? FALSE)
        : (bool) ($remoteConfig->get('include_all_tools') ?? FALSE),
      'gateway_mode' => $serverConfig
        ? (bool) ($serverConfig['gateway_mode'] ?? FALSE)
        : (bool) ($remoteConfig->get('gateway_mode') ?? FALSE),
      'enable_resources' => $serverConfig
        ? (bool) ($serverConfig['enable_resources'] ?? TRUE)
        : TRUE,
      'enable_prompts' => $serverConfig
        ? (bool) ($serverConfig['enable_prompts'] ?? TRUE)
        : TRUE,
      // A server profile sets these; the remote settings form has no field.
      'grow_tools' => (bool) ($serverConfig['grow_tools'] ?? FALSE),
      'core_tools' => (array) ($serverConfig['core_tools'] ?? []),
    ];
  }

  /**
   * Normalizes a config value to a list of trimmed strings.
   */
  private function normalizeConfigList(mixed $value): array {
    if (!is_array($value)) {
      return [];
    }
    return array_values(array_filter(array_map('trim', $value)));
  }

  /**
   * Extract Api Key.
   */
  private function extractApiKey(Request $request): ?string {
    $auth = (string) $request->headers->get('Authorization', '');
    if (str_starts_with($auth, 'Bearer ')) {
      return trim(substr($auth, 7));
    }

    $headerKey = (string) $request->headers->get('X-MCP-Api-Key', '');
    return $headerKey !== '' ? trim($headerKey) : NULL;
  }

  /**
   * Extract a hostname for allowlist checks.
   *
   * Uses Origin, then Referer, then Host (non-browser clients generally won't
   * send Origin/Referer).
   */
  private function extractHostname(Request $request): ?string {
    $origin = (string) $request->headers->get('Origin', '');
    $referer = (string) $request->headers->get('Referer', '');

    $candidate = '';
    if ($origin !== '') {
      $candidate = $origin;
    }
    elseif ($referer !== '') {
      $candidate = $referer;
    }

    if ($candidate === '') {
      $host = $request->getHost();
      return $host !== '' ? $host : NULL;
    }

    // Use the package's hostname extraction.
    return (new OriginValidator([]))->extractHostname($candidate);
  }

  /**
   * Validate the Origin header per MCP Streamable HTTP guidance.
   */
  private function validateOrigin(Request $request, array $allowedOrigins): ?Response {
    $originHeader = trim((string) $request->headers->get('Origin', ''));

    if ($originHeader !== '') {
      $originHost = $this->extractHostnameFromHeader($originHeader);
      if (!$originHost) {
        return new Response('Not found.', 404);
      }

      if (!empty($allowedOrigins)) {
        $originValidator = new OriginValidator($allowedOrigins);
        if (!$originValidator->isAllowed($originHost)) {
          return new Response('Not found.', 404);
        }
      }
      // This site: host and port, as the browser sent them. A page on
      // another port of the host is another site (found 2026-11-28).
      elseif (!SameOrigin::is($originHeader, (string) $request->headers->get('host', ''))) {
        return new Response('Not found.', 404);
      }

      return NULL;
    }

    if (!empty($allowedOrigins)) {
      $hostname = $this->extractHostname($request);
      if (!$hostname) {
        return new Response('Not found.', 404);
      }
      $originValidator = new OriginValidator($allowedOrigins);
      if (!$originValidator->isAllowed($hostname)) {
        return new Response('Not found.', 404);
      }
    }

    return NULL;
  }

  /**
   * Ensure clients advertise required Accept types for Streamable HTTP.
   */
  private function validateAcceptHeader(Request $request): ?Response {
    $method = strtoupper($request->getMethod());
    if ($method !== 'GET' && $method !== 'POST') {
      return NULL;
    }

    $accept = strtolower((string) $request->headers->get('Accept', ''));
    if ($method === 'POST') {
      if (!str_contains($accept, 'application/json') || !str_contains($accept, 'text/event-stream')) {
        return new Response('Not acceptable.', 406);
      }
      return NULL;
    }

    if ($method === 'GET') {
      if (!str_contains($accept, 'text/event-stream')) {
        return new Response('Not acceptable.', 406);
      }
    }

    return NULL;
  }

  /**
   * Extract Hostname From Header.
   */
  private function extractHostnameFromHeader(string $value): ?string {
    return (new OriginValidator([]))->extractHostname($value);
  }

}
