<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\mcp_tools\Tool\ToolChecker;
use Drupal\tool\Tool\ToolManager;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * What a model needs that a module's Tool API tools lack.
 */
#[AsCommand(name: 'mcp-tools:check-tools', description: "What a model needs that a module's Tool API tools lack.", aliases: ['mcp-check-tools'])]
class CheckToolsCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly ToolManager $toolManager,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addArgument('prefix', InputArgument::REQUIRED, 'The tools of the modules whose name starts with this, for example tool_belt or canvas_tools');
    $this->addOption('json', NULL, InputOption::VALUE_NONE, 'Print the findings as JSON');
    $this->setHelp(self::examples([
      'mcp-tools:check-tools tool_belt' => "Check Tool Belt's tools",
      'mcp-tools:check-tools mcp_tools' => "Check MCP Tools' own tools",
    ], 'For any module with Tool API tools, ours or another\'s: it reads their definitions and runs nothing. Exit code 1 when there are findings (a "maybe" alone does not count).'));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = $this->io($input, $output);
    $prefix = (string) $input->getArgument('prefix');
    $result = (new ToolChecker($this->toolManager))->check($prefix);
    $counted = array_values(array_filter($result['findings'], static fn(array $f): bool => !str_starts_with($f['what'], 'maybe')));
    if (!empty($input->getOption('json'))) {
      $output->writeln((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
      // No tools for the prefix is not a pass (a typo, a module not on).
      return $counted === [] && $result['tools'] > 0 ? self::SUCCESS : self::FAILURE;
    }
    if ($result['tools'] === 0) {
      $io->warning("No Tool API tools of a module whose name starts with '$prefix' are on this site (is the module enabled?).");
      return self::FAILURE;
    }
    $io->text(sprintf('%s: %d tools, %d with findings.', $prefix, $result['tools'], $result['tools_with_findings']));
    foreach ($result['findings'] as $finding) {
      $io->text(sprintf('  - %s [%s] %s: %s', $finding['tool'], $finding['rule'], $finding['where'], $finding['what']));
    }
    if ($counted === []) {
      $io->success($result['findings'] === [] ? 'Nothing found.' : 'Only "maybe" findings: read them, nothing failed.');
      return self::SUCCESS;
    }
    $io->text('What each rule means: deletes-undeclared (a delete that does not declare destructive, so no client asks first), names-missing-tool (a description names a tool that is not there), shapeless-list (a list or map whose items neither schema nor text shows), bare-input (an input with no description), unlisted-choice (maybe: a choice with its values not named).');
    return self::FAILURE;
  }

}
