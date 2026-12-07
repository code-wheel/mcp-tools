<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Approval;

/**
 * A person's approval in Drupal, for a call that waits for a yes.
 *
 * Where a strong call is refused because nobody could be asked (the
 * client cannot ask its user, or the caller is not a person), a site with
 * the approval submodule lets the call wait for a person instead: the
 * first call is recorded as a request, a person approves or denies it in
 * Drupal, and the same call made again takes the approval as its yes.
 * Provided by mcp_tools_approval; without it nothing changes.
 */
interface ApprovalGateInterface {

  /**
   * The approval this call may take now, or the answer that it waits.
   *
   * @param string $pluginId
   *   The tool.
   * @param array<string, mixed> $arguments
   *   The call's arguments, as this way in received them.
   * @param string $why
   *   Why the call needs a person's yes, as the refusal would have said.
   */
  public function admit(string $pluginId, array $arguments, string $why): ApprovalOutcome;

  /**
   * Gives back an approval taken for a call that then did not run.
   *
   * Tool API refused it before the tool ran (its input, its access), or
   * MCP Server's door refused the POST it came in. Single use stays: one
   * run per approval.
   *
   * @param int $requestId
   *   The approval request admit() took.
   */
  public function giveBack(int $requestId): void;

}
