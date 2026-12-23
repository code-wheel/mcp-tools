<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\mcp_tools\Mcp\ServerConfigRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Lists configured MCP server profiles.
 */
#[AsCommand(name: 'mcp:servers', description: 'List configured MCP server profiles.', aliases: ['mcp-servers'])]
class ServersCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'mcp_tools.server_config_repository')]
    protected readonly ServerConfigRepository $serverConfigRepository,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('format', NULL, InputOption::VALUE_OPTIONAL, 'Output format (table, json)', 'table');
    $this->setHelp(self::examples(['mcp:servers' => 'List configured MCP server profiles']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $servers = $this->serverConfigRepository->getServers();

    if (empty($servers)) {
      $io->warning('No MCP server profiles found.');
      return self::SUCCESS;
    }

    $defaultId = $this->serverConfigRepository->getDefaultServerId($servers);

    if ($input->getOption('format') === 'json') {
      $io->text(json_encode([
        'default_server' => $defaultId,
        'servers' => $servers,
      ], JSON_PRETTY_PRINT));
      return self::SUCCESS;
    }

    $rows = [];
    foreach ($servers as $id => $server) {
      $rows[] = [
        $id,
        $server['name'] ?? 'Unknown',
        $id === $defaultId ? 'yes' : '',
        !empty($server['scopes']) ? implode(', ', (array) $server['scopes']) : '-',
        !empty($server['gateway_mode']) ? 'gateway' : 'full',
        !empty($server['include_all_tools']) ? 'all' : 'mcp_tools',
        !empty($server['enable_resources']) ? 'yes' : 'no',
        !empty($server['enable_prompts']) ? 'yes' : 'no',
      ];
    }

    $io->title('MCP Server Profiles');
    $io->table(['ID', 'Name', 'Default', 'Scopes', 'Mode', 'Tools', 'Resources', 'Prompts'], $rows);
    return self::SUCCESS;
  }

}
