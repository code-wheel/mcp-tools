<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Command;

use Drupal\mcp_tools\Command\McpToolsCommandBase;
use Drupal\mcp_tools_remote\Service\ApiKeyManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Revokes (deletes) an API key by ID.
 */
#[AsCommand(name: 'mcp-tools:remote-key-revoke', description: 'Revokes (deletes) an API key by ID.', aliases: ['mcp-tools-remote:key-revoke'])]
class RemoteKeyRevokeCommand extends McpToolsCommandBase {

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
    $this->addArgument('keyId', InputArgument::REQUIRED);
    $this->setHelp(self::examples(['mcp-tools:remote-key-revoke 0123abcd' => 'Revoke a remote API key']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $keyId = (string) $input->getArgument('keyId');
    if ($this->apiKeyManager->revokeKey($keyId)) {
      $io->success('Revoked key: ' . $keyId);
      return self::SUCCESS;
    }

    $io->warning('Key not found: ' . $keyId);
    return self::SUCCESS;
  }

}
