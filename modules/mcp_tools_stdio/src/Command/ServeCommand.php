<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_stdio\Command;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\mcp_tools\Command\McpToolsCommandBase;
use Drupal\mcp_tools\Mcp\Error\ToolErrorHandlerInterface;
use Drupal\mcp_tools\Mcp\McpToolsServerFactory;
use Drupal\mcp_tools\Mcp\Prompt\PromptRegistry;
use Drupal\mcp_tools\Mcp\Resource\ResourceRegistry;
use Drupal\mcp_tools\Mcp\Sdk;
use Drupal\mcp_tools\Mcp\ServerConfigRepository;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\McpClientBridge;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\tool\Tool\ToolManager;
use Mcp\Server\Transport\StdioTransport;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Start an MCP server over STDIO (for local MCP clients).
 *
 * Stdout carries the protocol alone: the SDK's transport writes it, and
 * this command writes only to stderr, never through the console's output.
 */
#[AsCommand(name: 'mcp-tools:serve', aliases: ['mcp-tools-server', 'mcp-tools:server'], description: 'Start an MCP server over STDIO (for local MCP clients).')]
class ServeCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly ToolManager $toolManager,
    #[Autowire(service: 'mcp_tools.resource_registry')]
    protected readonly ResourceRegistry $resourceRegistry,
    #[Autowire(service: 'mcp_tools.prompt_registry')]
    protected readonly PromptRegistry $promptRegistry,
    #[Autowire(service: 'mcp_tools.server_config_repository')]
    protected readonly ServerConfigRepository $serverConfigRepository,
    #[Autowire(service: 'mcp_tools.tool_error_handler')]
    protected readonly ToolErrorHandlerInterface $toolErrorHandler,
    #[Autowire(service: 'mcp_tools.access_manager')]
    protected readonly AccessManager $accessManager,
    #[Autowire(service: 'entity_type.manager')]
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'account_switcher')]
    protected readonly AccountSwitcherInterface $accountSwitcher,
    #[Autowire(service: 'event_dispatcher')]
    protected readonly EventDispatcherInterface $eventDispatcher,
    #[Autowire(service: 'logger.channel.mcp_tools_stdio')]
    protected readonly LoggerInterface $mcpLogger,
    #[Autowire(service: 'mcp_tools.client_bridge')]
    protected readonly ?McpClientBridge $clientBridge = NULL,
    #[Autowire(service: 'mcp_tools.tool_call_context')]
    protected readonly ?McpToolCallContext $toolCallContext = NULL,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('server', NULL, InputOption::VALUE_OPTIONAL, 'Server profile ID from mcp_tools.servers');
    $this->addOption('scope', NULL, InputOption::VALUE_OPTIONAL, 'Scopes for this process (comma-separated: read,write,admin). Never more than the site allows (access.allowed_scopes).');
    $this->addOption('uid', NULL, InputOption::VALUE_OPTIONAL, 'Drupal user ID to run tool execution as (defaults to the user Drush runs as; anonymous under core\'s dr)');
    $this->addOption('all-tools', NULL, InputOption::VALUE_NONE, 'Expose all Tool API tools (not only mcp_tools providers)');
    $this->addOption('gateway', NULL, InputOption::VALUE_NONE, 'Expose gateway tools (discover/info/execute) instead of the full tool list');
    $this->addOption('grow', NULL, InputOption::VALUE_NONE, 'With --gateway: start with the gateway and a few core tools, and add each tool a session finds to its list');
    $this->setHelp(self::examples(['mcp-tools:serve' => 'Start an MCP server over STDIO exposing Tool API tools']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $this->serve($input->getOptions());
    return self::SUCCESS;
  }

  /**
   * Serves MCP over STDIO until stdin closes.
   *
   * @param array<string, mixed> $options
   *   The command's options.
   */
  protected function serve(array $options): void {
    // Stdout carries the protocol alone, and a PHP notice printed there would
    // break it. Drush and core's dr differ in where PHP prints one, so this
    // says it for both.
    ini_set('display_errors', 'stderr');
    if (Sdk::serverClass() === NULL) {
      fwrite(\STDERR, 'Missing dependency: mcp/sdk. Run: ' . Sdk::INSTALL_COMMAND . "\n");
      return;
    }

    // Optionally switch to a specific Drupal user.
    $switched = FALSE;
    if (!empty($options['uid']) && is_numeric($options['uid'])) {
      $account = $this->entityTypeManager->getStorage('user')->load((int) $options['uid']);
      if ($account) {
        $this->accountSwitcher->switchTo($account);
        $switched = TRUE;
      }
      else {
        fwrite(\STDERR, "User not found for --uid={$options['uid']}; continuing with current user.\n");
      }
    }

    $serverId = isset($options['server']) && is_string($options['server']) ? trim($options['server']) : NULL;
    $serverConfig = $this->serverConfigRepository->getServer($serverId);
    if (!$serverConfig) {
      fwrite(\STDERR, "Unknown MCP server profile" . ($serverId ? ": {$serverId}" : '') . ".\n");
      if ($switched) {
        $this->accountSwitcher->switchBack();
      }
      return;
    }

    if (!$this->serverConfigRepository->allowsTransport($serverConfig, 'stdio')) {
      fwrite(\STDERR, "Server profile does not allow STDIO transport.\n");
      if ($switched) {
        $this->accountSwitcher->switchBack();
      }
      return;
    }

    // Optionally override scopes for this process: --scope, or else the
    // scopes of the server profile. Neither gets more than the site allows
    // (access.allowed_scopes), as for every other way to ask for scopes.
    $asked = [];
    if (!empty($options['scope']) && is_string($options['scope'])) {
      $asked = array_filter(array_map('trim', explode(',', $options['scope'])));
    }
    elseif (!empty($serverConfig['scopes'])) {
      $asked = (array) $serverConfig['scopes'];
    }
    if (!empty($asked)) {
      [$scopes, $dropped] = $this->accessManager->limitToAllowed($asked);
      if ($dropped !== []) {
        fwrite(\STDERR, sprintf(
          "MCP Tools: this site does not allow the scope %s, so this session runs with: %s. To allow it, tick it under \"Allowed scopes\" on the MCP Tools settings form, or run: drush config:set mcp_tools.settings access.allowed_scopes '[%s]' --input-format=yaml -y\n",
          implode(', ', $dropped),
          implode(', ', $scopes),
          implode(', ', array_unique(array_merge($scopes, $dropped))),
        ));
      }
      $this->accessManager->setScopes($scopes);
    }
    // The session's scopes, for the replacement of the access manager
    // should a tool rebuild the container, and held to what the site
    // allows at each call: without --scope or a profile they were worked
    // out once and kept for the life of the server.
    AccessManager::setProcessScopes($this->accessManager->getCurrentScopes());

    // Either the command line or the server profile can turn these on. An
    // option that is not given arrives as FALSE, so it cannot be used to
    // tell "not given" from "off": ask both.
    $includeAllTools = !empty($options['all-tools']) || !empty($serverConfig['include_all_tools']);
    $gatewayMode = !empty($options['gateway']) || !empty($serverConfig['gateway_mode']);
    $growTools = !empty($options['grow']) || !empty($serverConfig['grow_tools']);
    $enableResources = (bool) ($serverConfig['enable_resources'] ?? TRUE);
    $enablePrompts = (bool) ($serverConfig['enable_prompts'] ?? TRUE);

    $access = $this->serverConfigRepository->checkAccess($serverConfig, NULL);
    if (!$access['allowed']) {
      fwrite(\STDERR, ($access['message'] ?? 'Access denied.') . "\n");
      if ($switched) {
        $this->accountSwitcher->switchBack();
      }
      return;
    }

    $schemaConverter = new ToolApiSchemaConverter();
    $serverFactory = new McpToolsServerFactory(
      $this->toolManager,
      $schemaConverter,
      $this->mcpLogger,
      $this->eventDispatcher,
      $this->resourceRegistry,
      $this->promptRegistry,
      $this->toolErrorHandler,
      $this->clientBridge,
      $this->accessManager,
      $this->toolCallContext,
    );

    fwrite(\STDERR, "MCP Tools STDIO Server\n");
    fwrite(\STDERR, "Starting MCP server over STDIO...\n");

    $server = $serverFactory->create(
      (string) ($serverConfig['name'] ?? 'Drupal MCP Tools'),
      (string) ($serverConfig['version'] ?? '1.0.0'),
      (int) ($serverConfig['pagination_limit'] ?? 50),
      $includeAllTools,
      NULL,
      3600,
      $gatewayMode,
      $enableResources,
      $enablePrompts,
      $growTools,
      (array) ($serverConfig['core_tools'] ?? []),
    );

    try {
      $server->run(new StdioTransport());
    }
    finally {
      if ($switched) {
        $this->accountSwitcher->switchBack();
      }
    }
  }

}
