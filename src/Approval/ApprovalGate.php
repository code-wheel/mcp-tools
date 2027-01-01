<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Approval;

use Drupal\Core\Entity\EntityInterface;
use Drupal\mcp_tools\Mcp\McpToolsServerFactory;
use Drupal\tool\Tool\ToolDefinition;

/**
 * The approval gate, where the approval submodule is enabled.
 */
final class ApprovalGate {

  /**
   * The gate, or NULL when no module provides one.
   */
  public static function get(): ?ApprovalGateInterface {
    if (!\Drupal::hasContainer() || !\Drupal::hasService('mcp_tools_approval.gate')) {
      return NULL;
    }
    $gate = \Drupal::service('mcp_tools_approval.gate');
    return $gate instanceof ApprovalGateInterface ? $gate : NULL;
  }

  /**
   * Why a call of a destructive tool waits, when the tool says no more.
   *
   * One sentence on every way in: an approval is for the reason a person
   * read, so two wordings would give up each other's.
   */
  public static function plainReason(ToolDefinition $definition): string {
    return sprintf("The tool '%s' (%s) says it is destructive.", McpToolsServerFactory::pluginIdToMcpName((string) $definition->id()), (string) $definition->getLabel());
  }

  /**
   * A hash of a tool and its arguments, the same however they were sent.
   *
   * An argument left out and one sent as NULL are the same, and so is the
   * order of a map's keys: the caller's arguments at the door and the
   * inputs Tool API set on the tool (NULL for those not sent) then read
   * alike. A map stays a map (a map with the keys 1 and 0 is not the list
   * of its values).
   *
   * @throws \InvalidArgumentException
   *   Arguments that cannot be told apart safely, or shown to a person: an
   *   object (an entity too: its revision, language and unsaved values are
   *   not what a person reads), a number JSON cannot hold, text that is
   *   not UTF-8.
   */
  public static function key(string $pluginId, array $arguments): string {
    $given = array_filter($arguments, static fn(mixed $value): bool => $value !== NULL);
    try {
      $json = json_encode(self::comparable($given), JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new \InvalidArgumentException('The arguments cannot be compared: ' . $e->getMessage(), 0, $e);
    }
    return hash('sha256', $pluginId . "\0" . $json);
  }

  /**
   * A value as it is compared: maps sorted as objects, lists as they are.
   */
  private static function comparable(mixed $value): mixed {
    if ($value instanceof EntityInterface) {
      throw new \InvalidArgumentException(sprintf('The arguments hold an entity (%s %s), which a person cannot check from here.', $value->getEntityTypeId(), (string) $value->id()));
    }
    if (is_object($value)) {
      throw new \InvalidArgumentException(sprintf('The arguments hold an object (%s).', get_class($value)));
    }
    if (!is_array($value)) {
      return $value;
    }
    if (array_is_list($value)) {
      return array_map([self::class, 'comparable'], $value);
    }
    ksort($value);
    return (object) array_map([self::class, 'comparable'], $value);
  }

}
