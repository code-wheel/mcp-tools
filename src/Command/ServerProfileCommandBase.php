<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\mcp_tools\Mcp\Prompt\PromptRegistry;
use Drupal\mcp_tools\Mcp\Resource\ResourceRegistry;
use Drupal\mcp_tools\Mcp\ServerConfigRepository;
use Drupal\mcp_tools\Service\OtherModules;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolManager;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The base of the commands about one server profile (--server).
 */
abstract class ServerProfileCommandBase extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'mcp_tools.server_config_repository')]
    protected readonly ServerConfigRepository $serverConfigRepository,
    #[Autowire(service: 'mcp_tools.resource_registry')]
    protected readonly ResourceRegistry $resourceRegistry,
    #[Autowire(service: 'mcp_tools.prompt_registry')]
    protected readonly PromptRegistry $promptRegistry,
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly ToolManager $toolManager,
    #[Autowire(service: 'module_handler')]
    protected readonly ModuleHandlerInterface $moduleHandler,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('server', NULL, InputOption::VALUE_OPTIONAL, 'Server profile ID');
  }

  /**
   * The profile ID --server gives, if any.
   */
  protected static function serverId(InputInterface $input): ?string {
    $option = $input->getOption('server');
    return is_string($option) ? trim($option) : NULL;
  }

  /**
   * A profile, the default for no ID.
   *
   * @return array|null
   *   The profile, or NULL when there is none, after saying so.
   */
  protected function server(?string $serverId, SymfonyStyle $io): ?array {
    $server = $this->serverConfigRepository->getServer($serverId);
    if (!$server) {
      $io->error('Unknown MCP server profile' . ($serverId ? ": {$serverId}" : '') . '.');
      return NULL;
    }
    return $server;
  }

  /**
   * Returns allowed Tool API plugin definitions for a server profile.
   *
   * @return array<string,
   *   \Drupal\tool\Tool\ToolDefinition>
   */
  protected function getAllowedTools(bool $includeAllTools, string $providerPrefix = 'mcp_tools'): array {
    $definitions = $this->toolManager->getDefinitions();
    $allowed = [];

    foreach ($definitions as $id => $definition) {
      if (!$definition instanceof ToolDefinition) {
        continue;
      }
      if (!OtherModules::offered($definition, $includeAllTools, $providerPrefix)) {
        continue;
      }
      $allowed[(string) $id] = $definition;
    }

    return $allowed;
  }

  /**
   * Deduplicates component lists by key.
   *
   * @param array<int, array<string, mixed>> $items
   *   The items to deduplicate.
   * @param string $key
   *   The key to deduplicate by.
   *
   * @return array<int, array<string, mixed>>
   *   The deduplicated items.
   */
  protected function dedupeListByKey(array $items, string $key): array {
    $seen = [];
    $deduped = [];

    foreach ($items as $item) {
      $value = $item[$key] ?? NULL;
      if (!is_string($value) || $value === '') {
        continue;
      }
      if (isset($seen[$value])) {
        continue;
      }
      $seen[$value] = TRUE;
      $deduped[] = $item;
    }

    return $deduped;
  }

}
