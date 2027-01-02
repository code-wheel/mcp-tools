<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Policy;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\mcp_tools\Approval\ApprovalGate;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\mcp_tools\Service\RateLimiter;
use Drupal\mcp_tools\Tool\AlwaysAsksForSomeInterface;
use Drupal\mcp_tools\Tool\AlwaysAsksInterface;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\DryRunInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\FailureCategory;
use Drupal\tool\Tool\Invoker;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolInvocation;
use Drupal\tool\Tool\ToolManager;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\Tool\ToolRunner;

/**
 * Runs a Tool API tool with the site's rules around it.
 *
 * The rules: what this session may do (its scopes, read-only mode,
 * config-only mode), the write limits, and an audit line. MCP Tools' own
 * tools carry them inside, in their access check and their services. A tool
 * of another module does not know them, so whoever runs it applies them
 * here.
 *
 * This class knows Tool API and nothing of MCP. A definition, values and an
 * invoker go in. Tool API's invocation or a refusal comes out. The MCP
 * server and the Drupal AI bridge both run their tools through it.
 *
 * It holds for the callers that use it. Tool API has no place yet where a
 * rule can refuse a call for every caller: #3583131 adds events for
 * watching a call, and refusing one is left for a follow-up. The three
 * steps (admit, giveBack, record) are the ones that would hang there. The
 * mcp_tools_policy module puts them in front of MCP Server's HTTP endpoint.
 */
final class ToolPolicy {

  public function __construct(
    private readonly ToolRunner $runner,
    private readonly AccessManager $accessManager,
    private readonly RateLimiter $rateLimiter,
    private readonly AuditLogger $auditLogger,
    private readonly AccountInterface $currentUser,
    private readonly ?McpToolCallContext $callContext = NULL,
    private readonly ?PluginManagerInterface $toolManager = NULL,
    private readonly ?CallStageInterface $stage = NULL,
  ) {}

  /**
   * How many calls of a tool were let in and have no outcome yet.
   *
   * @var array<string, int>
   */
  private array $awaited = [];

  /**
   * How many calls of a tool run() is at work on, with the rules.
   *
   * @var array<string, int>
   */
  private array $running = [];

  /**
   * How many calls of a tool that were let in are known to be denied.
   *
   * @var array<string, int>
   */
  private array $denied = [];

  /**
   * Step one: lets a call in, or refuses it. Counts a write.
   *
   * A caller that runs the tool itself uses run(). One that stands in
   * front of another server calls the three steps: this one before the
   * call, then giveBack() when the call did not run, or record() when it
   * did.
   *
   * @param \Drupal\tool\Tool\ToolDefinition $definition
   *   The tool.
   * @param array<string, mixed> $values
   *   The values of the call. One of MCP Tools' own tools may want a yes
   *   for some values and not for others.
   *
   * @return \Drupal\mcp_tools\Policy\ToolRefusal|null
   *   The refusal, or NULL when the call may go on. A refusal leaves an
   *   audit line: whoever reads the log sees what the rules stopped, not
   *   only what ran.
   */
  public function admit(ToolDefinition $definition, array $values = []): ?ToolRefusal {
    $refusal = $this->decide($definition, $values);
    if ($refusal !== NULL) {
      $this->logRefused($definition, $values, $refusal->reason);
    }
    elseif (!McpToolsToolBase::owns($definition)) {
      $id = (string) $definition->id();
      $this->awaited[$id] = ($this->awaited[$id] ?? 0) + 1;
    }
    return $refusal;
  }

  /**
   * The audit line of a call that was refused.
   *
   * The call did not run. A log that cannot be written must not turn the
   * refusal into an error, and the reason goes to PHP's error log.
   *
   * @param \Drupal\tool\Tool\ToolDefinition $definition
   *   The tool.
   * @param array<string, mixed> $values
   *   The values of the call.
   * @param string $reason
   *   A reason of ToolRefusal, 'tool_access' when Tool API denied it, or
   *   'declined' when the client's user said no. Public for the callers
   *   that refuse before admit(): our server asks the user first.
   */
  public function logRefused(ToolDefinition $definition, array $values, string $reason): void {
    try {
      $this->auditLogger->logRefusal($definition, $values, $reason);
    }
    catch (\Throwable $e) {
      error_log(sprintf('MCP Tools: no audit line could be written for the refused call to %s: %s', $definition->id(), $e->getMessage()));
    }
  }

  /**
   * Whether run() is at work on a call of this tool, with the rules.
   *
   * It writes that call's lines itself, the refusal Tool API gives too.
   * Who hears of the call another way leaves it alone.
   */
  public function runsWithRules(ToolDefinition $definition): bool {
    return ($this->running[(string) $definition->id()] ?? 0) > 0;
  }

  /**
   * A call that was let in turned out denied, and has its refusal line.
   *
   * Told by who heard of the denial (Tool API's call events). The record()
   * that follows for it writes no line: the call did not run.
   */
  public function noteDenied(ToolDefinition $definition): void {
    $id = (string) $definition->id();
    $this->denied[$id] = ($this->denied[$id] ?? 0) + 1;
  }

  /**
   * Whether a call of this tool was let in and its outcome is still to come.
   *
   * Its line is then record()'s to write. Who hears of the call another way
   * (Tool API's call events) leaves it alone.
   */
  public function awaitsOutcome(ToolDefinition $definition): bool {
    return ($this->awaited[(string) $definition->id()] ?? 0) > 0;
  }

  /**
   * The outcome of one call that was let in has come.
   */
  private function settle(ToolDefinition $definition): void {
    $id = (string) $definition->id();
    if (($this->awaited[$id] ?? 0) > 0) {
      $this->awaited[$id]--;
    }
  }

  /**
   * The rules for one call: a refusal, or NULL when the call may go on.
   */
  private function decide(ToolDefinition $definition, array $values): ?ToolRefusal {
    if (($refusal = $this->unconfirmed($definition, $values)) !== NULL) {
      return $refusal;
    }
    $refusal = $this->decideConfirmed($definition, $values);
    // Refused for another reason after a person's approval was taken: the
    // call does not run, so the approval goes back.
    if ($refusal !== NULL) {
      $this->releaseApproval($definition, $values);
    }
    return $refusal;
  }

  /**
   * The steps after the yes: the stage, other modules' tools, the limits.
   */
  private function decideConfirmed(ToolDefinition $definition, array $values): ?ToolRefusal {
    // A stage holds content, not config: a config change would go live at
    // once, past the person who was to look at the staged work first.
    if (($target = $this->stage?->target()) !== NULL && McpToolsToolBase::writesConfig($definition)) {
      return ToolRefusal::staged("This site stages AI writes in the workspace '$target', for a person to look at before they go live. A config change cannot be staged and would go live at once, so nothing was done. Change content, or ask a person to make this change.");
    }
    if (McpToolsToolBase::owns($definition)) {
      return NULL;
    }
    $operation = $definition->getOperation() ?? ToolOperation::Transform;
    if (!$this->accessManager->allowsForeignToolOperation($operation->value)) {
      return ToolRefusal::access();
    }
    // What the tool says it lacks here (Tool API's checkRequirements()):
    // it is left off the list, and a call by name is told why. Only a
    // caller who may use the tool: what it lacks is its set-up (a key, a
    // service), and Tool API asks for the declared permission only later.
    if (($lacks = $this->accessManager->unmetRequirement($definition)) !== NULL) {
      if (!ToolManager::checkPermission($definition, $this->currentUser)->isAllowed()) {
        return ToolRefusal::access();
      }
      return ToolRefusal::unavailable(sprintf("The tool '%s' says it cannot work on this site yet: %s Nothing was run. A person has to set that up first.", (string) $definition->id(), rtrim($lacks, '.') . '.'));
    }
    $limit = $this->limitFor($definition);
    if ($limit !== NULL) {
      $check = $this->rateLimiter->checkLimit($limit);
      if (!$check['allowed']) {
        return ToolRefusal::limit($check);
      }
    }
    return NULL;
  }

  /**
   * A strong call that nobody confirmed, on a site that insists on a yes.
   *
   * Strong is a tool that declares itself destructive, of any provider, and
   * a tool of MCP Tools that says so for these values: a grant of a
   * permission for trusted roles only, a recipe no person has read.
   *
   * MCP Tools' own server asks the client's user before the call gets here
   * and marks it. On the other ways through this policy nobody can be
   * asked: Drupal AI, MCP Server with mcp_tools_policy in front of it, code
   * that calls run(). Up to 1.0.0-beta21 such a call just ran there,
   * whatever the site had set. Now the site's setting decides, as it does
   * in our server for a client that cannot ask: with
   * access.confirm_destructive_tools on, the call is refused.
   *
   * MCP Server without mcp_tools_policy does not come through here: its
   * bridge runs the tool itself.
   */
  private function unconfirmed(ToolDefinition $definition, array $values): ?ToolRefusal {
    $refusal = $this->unconfirmedWithoutApproval($definition, $values);
    // A person's approval in Drupal, where the site has the approval
    // submodule, in place of the refusal.
    if ($refusal === NULL || ($gate = ApprovalGate::get()) === NULL) {
      return $refusal;
    }
    $why = $this->reasonToAsk($definition, $values) ?? ApprovalGate::plainReason($definition);
    $outcome = $gate->admit((string) $definition->id(), $values, $why);
    if ($outcome->approved) {
      // For the tool's own check, which runs after Tool API's runner set
      // the inputs (MCP Tools' own tools hold the same rule themselves).
      $this->callContext?->admitApproved((string) $definition->id(), $values, (int) $outcome->requestId);
      return NULL;
    }
    return ToolRefusal::confirmation($outcome->message);
  }

  /**
   * The refusal for want of a person's yes, before any approval.
   */
  private function unconfirmedWithoutApproval(ToolDefinition $definition, array $values): ?ToolRefusal {
    $class = $definition->getClass();
    if ($this->callContext?->wasConfirmedByUser((string) $definition->id())) {
      return NULL;
    }
    if (!$this->accessManager->destructiveToolsNeedConfirmation() && !$this->alwaysAsks($definition, $values)) {
      return NULL;
    }
    // A session that may not run the tool at all is refused for that, as
    // for every tool, by the steps that follow.
    if (!$this->accessManager->couldCall($definition)) {
      return NULL;
    }
    $reason = $this->reasonToAsk($definition, $values);
    if ($reason !== NULL) {
      return ToolRefusal::confirmation($reason . ' This site runs such a call only after a person confirmed it. Nobody was asked, so nothing was run. No argument changes that: do not call it again. Tell the user what you wanted to run, so a person can do it or allow it.');
    }
    $dryRun = is_string($class) && is_a($class, DryRunInterface::class, TRUE) && $class::isDryRun($values);
    if ($definition->get('destructive') === TRUE && !$dryRun) {
      return ToolRefusal::confirmation(sprintf("The tool '%s' says it is destructive, and this site runs such a tool only after a person confirmed it. Nobody was asked, so the tool was not run. No argument changes that: do not call it again. Tell the user what you wanted to run, so a person can do it or allow it.", (string) $definition->id()));
    }
    return NULL;
  }

  /**
   * Why one of MCP Tools' own tools wants a yes for these values, if it does.
   */
  private function reasonToAsk(ToolDefinition $definition, array $values): ?string {
    $class = $definition->getClass();
    if ($this->toolManager === NULL || !is_string($class) || !is_a($class, AsksFirstInterface::class, TRUE)) {
      return NULL;
    }
    try {
      $tool = $this->toolManager->createInstance((string) $definition->id());
      return $tool instanceof AsksFirstInterface ? $tool->reasonToAsk($values) : NULL;
    }
    catch (\Throwable) {
      // The call itself will say what is wrong with the tool.
      return NULL;
    }
  }

  /**
   * Whether this call runs only after a yes, whatever the site has set.
   */
  private function alwaysAsks(ToolDefinition $definition, array $values): bool {
    $class = $definition->getClass();
    if (!is_string($class)) {
      return FALSE;
    }
    if (is_a($class, AlwaysAsksInterface::class, TRUE)) {
      return TRUE;
    }
    if ($this->toolManager === NULL || !is_a($class, AlwaysAsksForSomeInterface::class, TRUE)) {
      return FALSE;
    }
    try {
      $tool = $this->toolManager->createInstance((string) $definition->id());
      return $tool instanceof AlwaysAsksForSomeInterface && $tool->alwaysAsks($values);
    }
    catch (\Throwable) {
      // The call itself will say what is wrong with the tool.
      return FALSE;
    }
  }

  /**
   * Gives back the person's approval a call was let in with, if any.
   */
  private function releaseApproval(ToolDefinition $definition, array $values): void {
    if (($requestId = $this->callContext?->takeAdmitted((string) $definition->id(), $values)) !== NULL) {
      ApprovalGate::get()?->giveBack($requestId);
    }
  }

  /**
   * Step two, for a call that was let in and then did not run.
   *
   * Gives its count back: a refused call must not use the limit up. With
   * the call's arguments, it gives back the person's approval it was let
   * in with too, as nothing ran.
   */
  public function giveBack(ToolDefinition $definition, ?array $values = NULL): void {
    if ($values !== NULL) {
      $this->releaseApproval($definition, $values);
    }
    $this->settle($definition);
    $id = (string) $definition->id();
    if (($this->denied[$id] ?? 0) > 0) {
      $this->denied[$id]--;
    }
    $limit = McpToolsToolBase::owns($definition) ? NULL : $this->limitFor($definition);
    if ($limit !== NULL) {
      $this->rateLimiter->refund($limit);
    }
  }

  /**
   * Step three, for a call that ran: its audit line.
   *
   * The tool has run by now. An audit log that cannot be written must not
   * turn the answer into "failed": the caller would run the tool again.
   * The site's own logger may be what is broken, so the reason goes to
   * PHP's error log.
   *
   * @param \Drupal\tool\Tool\ToolDefinition $definition
   *   The tool.
   * @param array<string, mixed> $values
   *   The values it ran with.
   * @param bool $success
   *   Whether it reported success.
   */
  public function record(ToolDefinition $definition, array $values, bool $success): void {
    $this->settle($definition);
    $id = (string) $definition->id();
    if (($this->denied[$id] ?? 0) > 0) {
      $this->denied[$id]--;
      return;
    }
    if (McpToolsToolBase::owns($definition)) {
      return;
    }
    try {
      $this->auditLogger->logForeignTool($definition, $values, $success);
    }
    catch (\Throwable $e) {
      error_log(sprintf('MCP Tools: no audit line could be written for the tool %s: %s', $definition->id(), $e->getMessage()));
    }
  }

  /**
   * The limit a call counts against, or NULL when it counts against none.
   *
   * A write counts against the write limits, a trigger against the
   * structure limit, and a write that declares itself destructive against
   * the delete limit. Tool API calls every write that declares nothing
   * destructive, so its isDestructive() is not asked.
   *
   * Tool API refuses a user without the declared permission before
   * anything else. Such a call is not counted, and not told about a limit.
   */
  private function limitFor(ToolDefinition $definition): ?string {
    $limit = match ($definition->getOperation()) {
      ToolOperation::Trigger => 'admin',
      ToolOperation::Write => $definition->get('destructive') === TRUE ? 'delete' : 'write',
      default => NULL,
    };
    if ($limit !== NULL && !ToolManager::checkPermission($definition, $this->currentUser)->isAllowed()) {
      return NULL;
    }
    return $limit;
  }

  /**
   * Runs one tool call: the three steps around Tool API's runner.
   *
   * @param \Drupal\tool\Tool\ToolDefinition $definition
   *   The tool.
   * @param array<string, mixed> $values
   *   The input values.
   * @param \Drupal\tool\Tool\Invoker $invoker
   *   Who is calling, as Tool API passes it to the tool.
   * @param bool $enforce
   *   FALSE runs the tool with Tool API's own checks only. For a caller
   *   that has its own rules, such as another module that builds our call
   *   handler for its own server.
   *
   * @return \Drupal\tool\Tool\ToolInvocation|\Drupal\mcp_tools\Policy\ToolRefusal
   *   Tool API's invocation, also for a call Tool API refused or a tool
   *   that failed. A refusal when one of the rules here said no.
   */
  public function run(ToolDefinition $definition, array $values, Invoker $invoker, bool $enforce = TRUE): ToolInvocation|ToolRefusal {
    if ($enforce && ($refusal = $this->admit($definition, $values)) !== NULL) {
      return $refusal;
    }

    // The call is counted before it runs, because nothing can be refused
    // between Tool API's access check and the tool.
    $id = (string) $definition->id();
    if ($enforce) {
      $this->running[$id] = ($this->running[$id] ?? 0) + 1;
    }
    try {
      $call = fn() => $this->runner->run($id, $values, [], $invoker);
      $invocation = $this->stage !== NULL ? $this->stage->run($call) : $call();
    }
    catch (\Throwable $e) {
      if ($enforce) {
        // It may have run in part: an approval it was let in with is spent.
        $this->giveBack($definition);
        $this->callContext?->takeAdmitted($id, $values);
      }
      throw $e;
    }
    finally {
      if ($enforce) {
        $this->running[$id]--;
      }
    }

    if ($enforce) {
      if ($invocation->hasExecuted()) {
        $this->record($definition, $values, $invocation->getResult()->isSuccess());
      }
      else {
        // Its approval goes back only where Tool API itself refused before
        // the tool: its access, or for MCP Tools' own tools its input. A
        // tool of another module can override execute() and fail with the
        // input category after it ran: it does not get to run again on it.
        $category = $invocation->getResult()->getFailureCategory();
        $before = $category === FailureCategory::Access || ($category === FailureCategory::Input && McpToolsToolBase::owns($definition));
        $this->giveBack($definition, $before ? $values : NULL);
        // Tool API denied it: the permission the tool declares, or the
        // tool's own access check. That is where MCP Tools' own tools hold
        // the scopes and the modes, so this is the line of most refusals.
        // Bad input is a mistake, not a refusal, and leaves none.
        if ($invocation->getResult()->getFailureCategory() === FailureCategory::Access) {
          $this->logRefused($definition, $values, 'tool_access');
        }
      }
      // A tool that does not check for itself (not one of MCP Tools' own)
      // left the approval it was let in with: it ran, so it is spent.
      $this->callContext?->takeAdmitted($id, $values);
    }
    return $invocation;
  }

}
