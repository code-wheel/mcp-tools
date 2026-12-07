<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_approval\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\mcp_tools_approval\Service\ApprovalQueue;

/**
 * The status report says when calls wait for a person.
 */
class McpToolsApprovalHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly ApprovalQueue $queue,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    return $this->waiting(RequirementSeverity::Warning);
  }

  /**
   * The line, with the severity as the Drupal version names it.
   *
   * @param mixed $severity
   *   RequirementSeverity::Warning, or REQUIREMENT_WARNING before 11.3.
   */
  public function waiting(mixed $severity): array {
    $waiting = count($this->queue->pending());
    if ($waiting === 0) {
      return [];
    }
    return [
      'mcp_tools_approval_waiting' => [
        'title' => $this->t('MCP Tools: calls that wait for approval'),
        'value' => $this->formatPlural($waiting, '1 call', '@count calls'),
        'description' => $this->t('Strong MCP tool calls wait for a person to approve or deny them: <a href=":url">MCP tool call approvals</a>.', [':url' => Url::fromRoute('mcp_tools_approval.list')->toString()]),
        'severity' => $severity,
      ],
    ];
  }

  /**
   * Implements hook_cron().
   *
   * Requests that ended go after KEEP_DAYS even when no call comes.
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->queue->prune();
  }

}
