<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\tool\Tool\ToolManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Lists all available MCP tools.
 */
#[AsCommand(name: 'mcp:tools', description: 'List all available MCP tools.', aliases: ['mcp-tools'])]
class ToolsCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'module_handler')]
    protected readonly ModuleHandlerInterface $moduleHandler,
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly ToolManager $toolManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('format', NULL, InputOption::VALUE_OPTIONAL, 'Output format (table, json)', 'table');
    $this->setHelp(self::examples(['mcp:tools' => 'List all available MCP tools']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $tools = [];

    // The MCP tools of the Tool API plugins.
    if ($this->moduleHandler->moduleExists('tool')) {
      foreach (self::mcpTools($this->toolManager) as $id => $definition) {
        $tools[] = [
          'id' => $id,
          'label' => (string) $definition->getLabel(),
          'provider' => $definition->getProvider(),
        ];
      }
    }

    if ($input->getOption('format') === 'json') {
      $io->text(json_encode($tools, JSON_PRETTY_PRINT));
      return self::SUCCESS;
    }

    $io->title('Available MCP Tools');

    if (empty($tools)) {
      $io->warning('No MCP tools found. Make sure tool module is enabled.');
      return self::SUCCESS;
    }

    $rows = array_map(fn($t) => [$t['id'], $t['label'], $t['provider']], $tools);
    $io->table(['Tool ID', 'Label', 'Provider'], $rows);
    $io->text('Total: ' . count($tools) . ' tools');
    return self::SUCCESS;
  }

}
