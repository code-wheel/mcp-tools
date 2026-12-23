<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Command;

use Drupal\mcp_tools\Command\McpToolsCommandBase;
use Drupal\mcp_tools_remote\Service\ApiKeyManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Lists existing API keys (redacted).
 */
#[AsCommand(name: 'mcp-tools:remote-key-list', description: 'Lists existing API keys (redacted).', aliases: ['mcp-tools-remote:key-list'])]
class RemoteKeyListCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'mcp_tools_remote.api_key_manager')]
    protected readonly ApiKeyManager $apiKeyManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('format', NULL, InputOption::VALUE_OPTIONAL, 'Output format (table,json)', 'table');
    $this->setHelp(self::examples(['mcp-tools:remote-key-list' => 'List remote API keys (hashes are not shown)']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $options = $input->getOptions();
    $keys = $this->apiKeyManager->listKeys();

    if (($options['format'] ?? 'table') === 'json') {
      $io->writeln(json_encode($keys, JSON_PRETTY_PRINT));
      return self::SUCCESS;
    }

    $rows = [];
    foreach ($keys as $id => $data) {
      $rows[] = [
        $id,
        $data['label'] ?? '',
        implode(',', $data['scopes'] ?? []),
        $data['created'] ?? '',
        $data['last_used'] ?? '',
      ];
    }

    $io->table(['ID', 'Label', 'Scopes', 'Created', 'Last used'], $rows);
    return self::SUCCESS;
  }

}
