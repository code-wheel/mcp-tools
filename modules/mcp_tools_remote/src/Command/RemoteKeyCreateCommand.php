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
 * Creates a new API key for the remote endpoint.
 */
#[AsCommand(name: 'mcp-tools:remote-key-create', description: 'Creates a new API key for the remote endpoint.', aliases: ['mcp-tools-remote:key-create'])]
class RemoteKeyCreateCommand extends McpToolsCommandBase {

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
    $this->addOption('label', NULL, InputOption::VALUE_OPTIONAL, 'Key label for admins', '');
    $this->addOption('scopes', NULL, InputOption::VALUE_OPTIONAL, 'Comma-separated scopes: read,write,admin (default: read)', 'read');
    $this->addOption('ttl', NULL, InputOption::VALUE_OPTIONAL, 'Optional time-to-live in seconds (0 = no expiry)', 0);
    $this->setHelp(self::examples(['mcp-tools:remote-key-create --label="My Key" --scopes=read,write' => 'Create an API key and print it (shown once)']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $options = $input->getOptions();
    $label = (string) ($options['label'] ?? '');
    $scopes = array_filter(array_map('trim', explode(',', (string) ($options['scopes'] ?? 'read'))));
    if (empty($scopes)) {
      $scopes = ['read'];
    }

    // A scope with a typo gave a key that only reads, and nothing said so.
    if (($unknown = array_diff($scopes, ['read', 'write', 'admin'])) !== []) {
      $io->error('No such scope: ' . implode(', ', $unknown) . '. The scopes are read, write and admin. No key was made.');
      return self::FAILURE;
    }

    $ttl = (int) ($options['ttl'] ?? 0);
    $ttl = $ttl > 0 ? $ttl : NULL;

    $created = $this->apiKeyManager->createKey($label, $scopes, $ttl);

    $io->writeln('Key ID: ' . $created['key_id']);
    $io->writeln('API Key: ' . $created['api_key']);
    $io->writeln('');
    $io->writeln('Store this API key now; it cannot be shown again.');
    return self::SUCCESS;
  }

}
