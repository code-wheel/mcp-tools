<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Command;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolManager;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The base of MCP Tools' console commands, for core's dr and for Drush.
 *
 * A command is a class in src/Command with #[AsCommand], which core finds
 * and autowires (its services named with #[Autowire]). A class of the same
 * name in src/Drush/Commands extends it with the same #[AsCommand], for
 * Drush, which builds it with create() from AutowireTrait.
 */
abstract class McpToolsCommandBase extends Command {

  use AutowireTrait;

  /**
   * The style to print with.
   */
  protected function io(InputInterface $input, OutputInterface $output): McpToolsStyle {
    return new McpToolsStyle($input, $output);
  }

  /**
   * Help text with examples, each with what it does.
   *
   * @param array<string, string> $examples
   *   What to type, without drush or dr, and what it does.
   * @param string $intro
   *   Text before the examples, if any.
   */
  protected static function examples(array $examples, string $intro = ''): string {
    $width = max(array_map('strlen', array_keys($examples)));
    $lines = $intro === '' ? [] : [$intro, ''];
    $lines[] = 'Examples:';
    foreach ($examples as $usage => $description) {
      $lines[] = '  ' . str_pad($usage, $width) . '  ' . $description;
    }
    return implode("\n", $lines);
  }

  /**
   * The Tool API tools of MCP Tools and its submodules.
   *
   * @return array<string, \Drupal\tool\Tool\ToolDefinition>
   *   The definitions, by plugin ID.
   */
  protected static function mcpTools(ToolManager $toolManager): array {
    $tools = [];
    foreach ($toolManager->getDefinitions() as $id => $definition) {
      if (!$definition instanceof ToolDefinition) {
        continue;
      }
      $provider = $definition->getProvider() ?? '';
      if (is_string($provider) && str_starts_with($provider, 'mcp_tools')) {
        $tools[$id] = $definition;
      }
    }
    return $tools;
  }

}
