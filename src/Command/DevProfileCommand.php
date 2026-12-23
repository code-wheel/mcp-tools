<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\tool\Tool\ToolManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Applies the development profile: core submodules and development mode.
 */
#[AsCommand(name: 'mcp:dev-profile', description: 'Apply development profile: enable core submodules and set development mode.', aliases: ['mcp-dev'])]
class DevProfileCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'config.factory')]
    protected readonly ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'module_handler')]
    protected readonly ModuleHandlerInterface $moduleHandler,
    #[Autowire(service: 'module_installer')]
    protected readonly ModuleInstallerInterface $moduleInstaller,
    #[Autowire(service: 'extension.list.module')]
    protected readonly ModuleExtensionList $moduleList,
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly ToolManager $toolManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('skip-modules', NULL, InputOption::VALUE_NONE, 'Skip enabling submodules (only apply config preset)');
    $this->setHelp(self::examples(['mcp:dev-profile' => 'Apply development preset and enable recommended submodules']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $io->title('MCP Tools Development Profile');

    // Apply development mode preset.
    $config = $this->configFactory->getEditable('mcp_tools.settings');
    $config->set('mode', 'development');
    $config->set('access.read_only_mode', FALSE);
    $config->set('access.config_only_mode', FALSE);
    $config->set('access.default_scopes', ['read', 'write']);
    $config->set('access.allowed_scopes', ['read', 'write', 'admin']);
    $config->set('access.audit_logging', FALSE);
    $config->set('rate_limiting.enabled', FALSE);
    $config->save();

    $io->success('Applied development mode preset.');

    if (!empty($input->getOption('skip-modules'))) {
      $io->text('Skipped module installation (--skip-modules).');
      return self::SUCCESS;
    }

    // Enable recommended core-only submodules for development.
    $recommendedModules = [
      'mcp_tools_content',
      'mcp_tools_structure',
      'mcp_tools_users',
      'mcp_tools_menus',
      'mcp_tools_views',
      'mcp_tools_blocks',
      'mcp_tools_media',
      'mcp_tools_theme',
      'mcp_tools_config',
      'mcp_tools_cache',
      'mcp_tools_templates',
      'mcp_tools_analysis',
      'mcp_tools_stdio',
    ];

    $toInstall = [];
    foreach ($recommendedModules as $module) {
      if (!$this->moduleHandler->moduleExists($module)) {
        // Check if module exists in the filesystem.
        $moduleInfo = $this->moduleList->getExtensionInfo($module);
        if (!empty($moduleInfo)) {
          $toInstall[] = $module;
        }
      }
    }

    if (empty($toInstall)) {
      $io->text('All recommended submodules are already enabled.');
    }
    else {
      $io->text('Enabling: ' . implode(', ', $toInstall));
      try {
        $this->moduleInstaller->install($toInstall);
        $io->success('Enabled ' . count($toInstall) . ' submodules.');
      }
      catch (\Exception $e) {
        $io->error('Failed to enable modules: ' . $e->getMessage());
        return self::SUCCESS;
      }
    }

    $toolCount = count(self::mcpTools($this->toolManager));
    $io->newLine();
    $io->text("Development profile applied. $toolCount MCP tools now available.");
    $io->text('');
    $io->text('Next steps:');
    $io->text('  1) Start STDIO server: drush mcp-tools:serve --uid=1');
    $io->text('  2) Configure your MCP client (see docs/CLIENT_INTEGRATIONS.md)');
    $io->text('  3) Run drush mcp:status to verify configuration');
    return self::SUCCESS;
  }

}
