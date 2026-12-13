<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Tool;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\MapInputDefinition;

/**
 * What a model needs that a Tool API tool's definition lacks.
 *
 * Reads the definitions of the tools whose provider starts with a prefix
 * (mcp_tools, tool_belt, canvas_tools, ...) and runs nothing. Each rule is
 * a fault found in MCP Tools' own tools in November 2026, when a local
 * model tripped on it. A finding is a lead; the heuristic rule says
 * "maybe". MCP Tools' own 245 tools have no finding (2026-12-08), and its
 * release checks keep it so. `drush mcp-tools:check-tools <prefix>` runs
 * it for any module.
 *
 * Rules:
 * - deletes-undeclared: the id or label says it deletes, and the tool does
 *   not declare itself destructive. A client then does not ask before it,
 *   and no limit counts it as one.
 * - names-missing-tool: a description names a tool id that does not exist.
 *   A model calls what it is told.
 * - shapeless-list: a list or map input with no item or property
 *   definition, no refiner, and nothing in its text that shows an item.
 * - unlisted-choice (maybe): a text input whose name says it takes one of
 *   a few values (type, status, sort, ...), with no constraint and no
 *   values named in its text.
 * - bare-input: an input with no description, or one that only repeats
 *   its label.
 *
 * Tried and dropped, as noise: a short tool description ("Delete a menu
 * link." is short and clear, and no model failure came from one).
 */
final class ToolChecker {

  /**
   * Names that say "one of a few values".
   *
   * Not entity_type, content_type or a format: those are open sets, the
   * names a site has.
   */
  private const CHOICE_NAMES = '/^(type|status|sort|order|direction|mode|operation|op|state|kind|level|sort_by|order_by|scope)$/';

  public function __construct(
    private readonly PluginManagerInterface $toolManager,
  ) {}

  /**
   * The findings for the tools of the providers that start with $prefix.
   *
   * @return array{prefix: string, tools: int, tools_with_findings: int, by_rule: array<string, int>, findings: list<array{tool: string, rule: string, where: string, what: string}>}
   *   What was read and found. A "maybe" finding's what starts with
   *   "maybe:".
   */
  public function check(string $prefix): array {
    $all = $this->toolManager->getDefinitions();
    $ids = array_map('strval', array_keys($all));
    $known = array_flip($ids);
    // The same tools under their MCP names (":" as "___"), as docs write
    // them.
    foreach ($ids as $id) {
      $known[str_replace(':', '___', $id)] = TRUE;
    }
    // Id shapes to look for in texts: "mcp_..." and "<prefix>:<name>".
    $colonPrefixes = [];
    foreach ($ids as $id) {
      if (str_contains($id, ':')) {
        $colonPrefixes[strstr($id, ':', TRUE)] = TRUE;
      }
    }

    $findings = [];
    $tools = 0;
    $add = static function (string $tool, string $rule, string $where, string $what) use (&$findings): void {
      $findings[] = ['tool' => $tool, 'rule' => $rule, 'where' => $where, 'what' => $what];
    };
    $text = static fn($value): string => trim((string) $value);

    foreach ($all as $id => $definition) {
      if (!$definition instanceof ToolDefinition || !str_starts_with((string) ($definition->getProvider() ?? ''), $prefix)) {
        continue;
      }
      $tools++;
      $id = (string) $id;
      $label = $text($definition->getLabel());

      if (preg_match('/(^|[_:])(delete|remove|purge|destroy)([_:]|$)/', $id . ' ' . strtolower(str_replace(' ', '_', $label))) && $definition->get('destructive') !== TRUE) {
        $add($id, 'deletes-undeclared', 'tool', 'says it deletes and does not declare destructive');
      }

      $texts = ['tool' => $text($definition->getDescription())];
      foreach ($definition->getInputDefinitions() as $name => $input) {
        $description = $text($input->getDescription());
        $texts['input ' . $name] = $description;
        if ($description === '' || strcasecmp($description, $text($input->getLabel())) === 0) {
          $add($id, 'bare-input', 'input ' . $name, $description === '' ? 'no description' : 'the description is the label');
        }
        $type = (string) $input->getDataType();
        $structured = $input instanceof ListInputDefinition
          || $input instanceof MapInputDefinition
          || in_array($type, ['list', 'map'], TRUE)
          || ToolApiSchemaConverter::isMultiple($input);
        if ($structured) {
          $hasItems = ($input instanceof ListInputDefinition && $input->getItemDefinition() !== NULL)
            || ($input instanceof MapInputDefinition && $input->getPropertyDefinitions() !== []);
          // "Array of node IDs" says what an item is, and so does "Each
          // item has ...". A refiner makes the definition from other inputs.
          $showsItem = (bool) preg_match('/e\.g\.|for example|such as|keyed by|like |\[|\{|":|(array|list) of [a-z]|each (item|one|entry|can|should|has)|keys are|can include|\((bool|string|int|integer|object|array)\)|^[^.]*: [a-z_]+, [a-z_]+/i', $description);
          if (!$hasItems && $definition->getInputDefinitionRefiner((string) $name) === NULL && !$showsItem) {
            $add($id, 'shapeless-list', 'input ' . $name, '"' . $description . '"');
          }
        }
        // Values named in the text: quoted ones, or a list like "a, b, or c".
        $namesValues = (bool) preg_match('/(["\'][^"\']+["\'][^"\']*){2,}|e\.g\.|example:|\b[a-z_]+, [a-z_]+,? or [a-z_]+\b|\b[a-z_]+ or [a-z_]+\b/i', $description);
        if ($type === 'string' && preg_match(self::CHOICE_NAMES, (string) $name) && $input->getConstraints() === []
          && $definition->getInputDefinitionRefiner((string) $name) === NULL && !$namesValues) {
          $add($id, 'unlisted-choice', 'input ' . $name, 'maybe: "' . $description . '"');
        }
      }

      foreach ($texts as $where => $content) {
        preg_match_all('/\b(mcp_[a-z0-9_]*[a-z0-9]|[a-z0-9_]+:[a-z0-9_]+)\b/', $content, $found);
        foreach (array_unique($found[1]) as $name) {
          $isId = str_starts_with($name, 'mcp_') || isset($colonPrefixes[strstr($name, ':', TRUE) ?: '']);
          if ($isId && !isset($known[$name]) && !preg_match('/^mcp_tools(_[a-z]+)?$/', $name)) {
            $add($id, 'names-missing-tool', $where, $name);
          }
        }
      }
    }

    $byRule = [];
    foreach ($findings as $finding) {
      $byRule[$finding['rule']] = ($byRule[$finding['rule']] ?? 0) + 1;
    }
    ksort($byRule);
    return [
      'prefix' => $prefix,
      'tools' => $tools,
      'tools_with_findings' => count(array_unique(array_column($findings, 'tool'))),
      'by_rule' => $byRule,
      'findings' => $findings,
    ];
  }

}
