<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Composer\Autoload\ClassLoader;
use Drupal\mcp_tools\Service\ClientConfigGenerator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Generates MCP client configuration JSON for AI editors.
 */
#[AsCommand(name: 'mcp-tools:client-config', description: 'Generate MCP client configuration JSON for AI editors.', aliases: ['mcp-client-config'])]
class ClientConfigCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(param: 'app.root')]
    protected readonly string $appRoot,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('scope', NULL, InputOption::VALUE_OPTIONAL, 'Scopes for the MCP server (default: read,write)', 'read,write');
    $this->addOption('uid', NULL, InputOption::VALUE_OPTIONAL, 'Drupal user ID for tool execution (default: 1)', '1');
    $this->setHelp(self::examples([
      'mcp-tools:client-config' => 'Generate MCP client config JSON',
      'mcp-tools:client-config --scope=read' => 'Generate read-only config',
      'mcp-tools:client-config > .mcp.json' => 'Save config directly to file',
    ]));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $scope = is_string($input->getOption('scope')) ? $input->getOption('scope') : 'read,write';
    $uid = is_string($input->getOption('uid')) ? $input->getOption('uid') : '1';

    $drupalRoot = $this->appRoot;
    $isDdev = (bool) getenv('IS_DDEV_PROJECT');
    $isLando = (bool) getenv('LANDO');

    // Where Composer installed drush (or core's dr). On a site built from
    // drupal/recommended-project that is beside the web root, not inside it.
    $vendorDir = dirname((string) (new \ReflectionClass(ClassLoader::class))->getFileName(), 2);

    $generator = new ClientConfigGenerator();
    $config = $generator->buildConfig($drupalRoot, $isDdev, $isLando, $scope, $uid, $vendorDir, ClientConfigGenerator::consoleOf($vendorDir));

    // JSON to stdout (pipeable to file).
    $output->write(json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

    // Instructions to stderr (not captured when piping).
    $help = "\nSave this as one of:\n"
      . "  Claude Code:    .mcp.json (project root)\n"
      . "  Claude Desktop: ~/Library/Application Support/Claude/claude_desktop_config.json\n"
      . "  Cursor:         .cursor/mcp.json (project root)\n"
      . "  Windsurf:       .windsurf/mcp.json (project root)\n";
    if ($output instanceof ConsoleOutputInterface) {
      $output->getErrorOutput()->write($help);
    }
    else {
      fwrite(\STDERR, $help);
    }
    return self::SUCCESS;
  }

}
