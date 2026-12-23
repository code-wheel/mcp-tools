<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\mcp_tools\Mcp\Sdk;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Smoke-tests server configuration and dependencies.
 */
#[AsCommand(name: 'mcp:server-smoke', description: 'Smoke-test server configuration and dependencies.', aliases: ['mcp-smoke'])]
class ServerSmokeCommand extends ServerProfileCommandBase {

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();
    $this->setHelp(self::examples(['mcp:server-smoke --server=default' => 'Smoke-test server config and dependencies']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $server = $this->server(self::serverId($input), $io);

    if (!$server) {
      return self::SUCCESS;
    }

    $issues = [];

    if (Sdk::serverClass() === NULL) {
      $issues[] = 'Missing dependency: mcp/sdk (' . Sdk::INSTALL_COMMAND . ').';
    }

    if (!$this->moduleHandler->moduleExists('tool')) {
      $issues[] = 'Drupal Tool API module is not enabled.';
    }

    $access = $this->serverConfigRepository->checkAccess($server, NULL);
    if (!$access['allowed']) {
      $issues[] = $access['message'] ?? 'Access denied by server permission callback.';
    }

    $allowedTools = $this->getAllowedTools((bool) ($server['include_all_tools'] ?? FALSE));
    if (empty($allowedTools)) {
      $issues[] = 'No Tool API tools are available for this server profile.';
    }

    if (!empty($server['enable_resources'])) {
      $resources = $this->resourceRegistry->getResources();
      $templates = $this->resourceRegistry->getResourceTemplates();
      $resourceCount = count($this->dedupeListByKey($resources, 'uri'));
      $resourceTemplates = count($this->dedupeListByKey($templates, 'uriTemplate'));
      if ($resourceCount === 0 && $resourceTemplates === 0) {
        $issues[] = 'Resources are enabled but none are registered.';
      }
    }

    if (!empty($server['enable_prompts'])) {
      $prompts = $this->promptRegistry->getPrompts();
      if (count($this->dedupeListByKey($prompts, 'name')) === 0) {
        $issues[] = 'Prompts are enabled but none are registered.';
      }
    }

    if (!empty($issues)) {
      $io->warning('Smoke test detected issues:');
      $io->listing($issues);
      return self::SUCCESS;
    }

    $io->success('Smoke test passed.');
    return self::SUCCESS;
  }

}
