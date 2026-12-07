<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Approval;

/**
 * What the approval gate said of one call.
 */
final class ApprovalOutcome {

  /**
   * What the gate said.
   *
   * @param bool $approved
   *   TRUE when the call takes an approval now: it runs as confirmed.
   * @param string $message
   *   For a call that does not run: why, and what to do.
   * @param int|null $requestId
   *   The approval request.
   */
  public function __construct(
    public readonly bool $approved,
    public readonly string $message,
    public readonly ?int $requestId = NULL,
  ) {}

}
