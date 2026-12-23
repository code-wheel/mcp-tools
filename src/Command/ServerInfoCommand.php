<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\mcp_tools\Mcp\McpToolsServerFactory;
use Drupal\mcp_tools\Service\OtherModules;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows details for a single MCP server profile.
 */
#[AsCommand(name: 'mcp:server-info', description: 'Show details for a single MCP server profile.', aliases: ['mcp-server'])]
class ServerInfoCommand extends ServerProfileCommandBase {

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();
    $this->addOption('format', NULL, InputOption::VALUE_OPTIONAL, 'Output format (table, json)', 'table');
    $this->addOption('tools', NULL, InputOption::VALUE_NONE, 'List tool names for this server');
    $this->addOption('resources', NULL, InputOption::VALUE_NONE, 'List resources for this server');
    $this->addOption('prompts', NULL, InputOption::VALUE_NONE, 'List prompts for this server');
    $this->setHelp(self::examples(['mcp:server-info --server=default' => 'Show details for a server profile']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $serverId = self::serverId($input);
    $server = $this->server($serverId, $io);

    if (!$server) {
      return self::SUCCESS;
    }

    $allowedTools = $this->getAllowedTools((bool) ($server['include_all_tools'] ?? FALSE));
    $toolNames = array_map(
      static fn(string $id): string => McpToolsServerFactory::pluginIdToMcpName($id),
      array_keys($allowedTools),
    );
    sort($toolNames);

    // Which other modules' tools: those ticked on the settings page, every
    // module's while none was chosen, none without include_all_tools.
    $chosen = OtherModules::chosen();
    $otherModules = empty($server['include_all_tools']) ? [] : ($chosen ?? 'all');

    $resourceCount = 0;
    $resourceTemplates = 0;
    if (!empty($server['enable_resources'])) {
      $resources = $this->resourceRegistry->getResources();
      $templates = $this->resourceRegistry->getResourceTemplates();
      $resourceCount = count($this->dedupeListByKey($resources, 'uri'));
      $resourceTemplates = count($this->dedupeListByKey($templates, 'uriTemplate'));
    }

    $promptCount = 0;
    if (!empty($server['enable_prompts'])) {
      $prompts = $this->promptRegistry->getPrompts();
      $promptCount = count($this->dedupeListByKey($prompts, 'name'));
    }

    $availableToolCount = count($allowedTools);
    $exposedToolCount = !empty($server['gateway_mode']) ? 3 : $availableToolCount;

    if ($input->getOption('format') === 'json') {
      $payload = [
        'id' => $server['id'] ?? $serverId,
        'name' => $server['name'] ?? 'Drupal MCP Tools',
        'version' => $server['version'] ?? '1.0.0',
        'pagination_limit' => $server['pagination_limit'] ?? 50,
        'scopes' => $server['scopes'] ?? [],
        'gateway_mode' => (bool) ($server['gateway_mode'] ?? FALSE),
        'include_all_tools' => (bool) ($server['include_all_tools'] ?? FALSE),
        'other_modules' => $otherModules,
        'enable_resources' => (bool) ($server['enable_resources'] ?? TRUE),
        'enable_prompts' => (bool) ($server['enable_prompts'] ?? TRUE),
        'transports' => $server['transports'] ?? [],
        'counts' => [
          'available_tools' => $availableToolCount,
          'exposed_tools' => $exposedToolCount,
          'resources' => $resourceCount,
          'resource_templates' => $resourceTemplates,
          'prompts' => $promptCount,
        ],
      ];

      if (!empty($input->getOption('tools'))) {
        $payload['tools'] = $toolNames;
      }
      if (!empty($input->getOption('resources'))) {
        $payload['resources'] = !empty($server['enable_resources'])
          ? array_values(array_column($this->resourceRegistry->getResources(), 'uri'))
          : [];
        $payload['resource_templates'] = !empty($server['enable_resources'])
          ? array_values(array_column($this->resourceRegistry->getResourceTemplates(), 'uriTemplate'))
          : [];
      }
      if (!empty($input->getOption('prompts'))) {
        $payload['prompts'] = !empty($server['enable_prompts'])
          ? array_values(array_column($this->promptRegistry->getPrompts(), 'name'))
          : [];
      }

      $io->text(json_encode($payload, JSON_PRETTY_PRINT));
      return self::SUCCESS;
    }

    $io->title('MCP Server Profile: ' . ($server['id'] ?? $serverId));
    $io->definitionList(
      ['Name' => $server['name'] ?? 'Drupal MCP Tools'],
      ['Version' => $server['version'] ?? '1.0.0'],
      ['Scopes' => !empty($server['scopes']) ? implode(', ', (array) $server['scopes']) : '-'],
      ['Gateway mode' => !empty($server['gateway_mode']) ? 'Enabled' : 'Disabled'],
      ['Include all tools' => !empty($server['include_all_tools']) ? 'Yes' : 'No'],
      ['Other modules offered' => $otherModules === 'all' ? 'every module (none chosen on the settings page)' : ($otherModules === [] ? 'none' : implode(', ', $otherModules))],
      ['Resources enabled' => !empty($server['enable_resources']) ? 'Yes' : 'No'],
      ['Prompts enabled' => !empty($server['enable_prompts']) ? 'Yes' : 'No'],
      ['Transports' => !empty($server['transports']) ? implode(', ', (array) $server['transports']) : 'all'],
      ['Pagination limit' => (string) ($server['pagination_limit'] ?? 50)],
    );

    $io->section('Component Counts');
    $io->definitionList(
      ['Available tools' => (string) $availableToolCount],
      ['Exposed tools' => (string) $exposedToolCount],
      ['Resources' => (string) $resourceCount],
      ['Resource templates' => (string) $resourceTemplates],
      ['Prompts' => (string) $promptCount],
    );

    if (!empty($input->getOption('tools'))) {
      $io->section('Tools');
      $io->listing($toolNames ?: ['(none)']);
    }

    if (!empty($input->getOption('resources'))) {
      $resources = !empty($server['enable_resources'])
        ? array_values(array_column($this->dedupeListByKey($this->resourceRegistry->getResources(), 'uri'), 'uri'))
        : [];
      $templates = !empty($server['enable_resources'])
        ? array_values(array_column($this->dedupeListByKey($this->resourceRegistry->getResourceTemplates(), 'uriTemplate'), 'uriTemplate'))
        : [];
      $io->section('Resources');
      $io->listing($resources ?: ['(none)']);
      $io->section('Resource Templates');
      $io->listing($templates ?: ['(none)']);
    }

    if (!empty($input->getOption('prompts'))) {
      $prompts = !empty($server['enable_prompts'])
        ? array_values(array_column($this->dedupeListByKey($this->promptRegistry->getPrompts(), 'name'), 'name'))
        : [];
      $io->section('Prompts');
      $io->listing($prompts ?: ['(none)']);
    }
    return self::SUCCESS;
  }

}
