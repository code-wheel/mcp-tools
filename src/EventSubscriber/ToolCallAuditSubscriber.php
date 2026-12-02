<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\EventSubscriber;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\FailureCategory;
use Drupal\tool\Tool\ToolDefinition;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Audit lines for the tool calls that never came through MCP Tools.
 *
 * Tool API's runner tells of every call it runs (#3583131): an ECA model, an
 * agent, drush, MCP Server's bridge. What comes through our server, our
 * Drupal AI bridge or mcp_tools_policy is logged by ToolPolicy and left
 * alone here. Of the rest, a write or trigger tool that ran leaves a line,
 * and so does any call Tool API denied for access.
 *
 * The events are not in a Tool API release yet. Until they are, nothing
 * dispatches them and this class is never built: the two names below are
 * text, and no class of Tool API is loaded for them.
 *
 * Nothing is thrown from here. The runner logs what a subscriber throws,
 * to the same log: one that cannot be written would throw there again and
 * turn a call that ran into a failure. The reason goes to PHP's error log.
 */
final class ToolCallAuditSubscriber implements EventSubscriberInterface {

  /**
   * The names MCP Tools runs tools under. ToolPolicy logs those calls.
   */
  private const OURS = ['mcp_tools', 'mcp_tools_ai'];

  /**
   * The values of the calls that started and did not finish yet, by call.
   *
   * The finished event does not carry them.
   *
   * @var array<string, array<string, mixed>>
   */
  private array $values = [];

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\mcp_tools\Service\AuditLogger $auditLogger
   *   The audit log.
   * @param \Drupal\Component\Plugin\PluginManagerInterface $toolManager
   *   Tool API's tools.
   * @param \Closure $policy
   *   Gives the tool policy. It holds the runner, which dispatches to this
   *   class: asked for only once a call has finished.
   */
  public function __construct(
    private readonly AuditLogger $auditLogger,
    private readonly PluginManagerInterface $toolManager,
    private readonly \Closure $policy,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      'Drupal\tool\Event\ToolCallStartedEvent' => 'onStarted',
      'Drupal\tool\Event\ToolCallFinishedEvent' => 'onFinished',
    ];
  }

  /**
   * Keeps the values of a call another invoker started.
   *
   * @param \Drupal\tool\Event\ToolCallStartedEvent $event
   *   The event.
   */
  public function onStarted(object $event): void {
    if (!in_array($event->getInvoker()->id, self::OURS, TRUE)) {
      $this->values[$event->getCallId()] = $event->getValues();
    }
  }

  /**
   * Writes the line of a call another invoker made, when it is due one.
   *
   * @param \Drupal\tool\Event\ToolCallFinishedEvent $event
   *   The event.
   */
  public function onFinished(object $event): void {
    try {
      $this->finished($event);
    }
    catch (\Throwable $e) {
      error_log(sprintf('MCP Tools: no audit line could be written for the call of %s by %s: %s', $event->getToolId(), $event->getInvoker()->id, $e->getMessage()));
    }
  }

  /**
   * The line of a finished call.
   *
   * @param \Drupal\tool\Event\ToolCallFinishedEvent $event
   *   The event.
   */
  private function finished(object $event): void {
    $invoker = $event->getInvoker()->id;
    if (in_array($invoker, self::OURS, TRUE)) {
      // Kept for a call that started under another name only.
      unset($this->values[$event->getCallId()]);
      return;
    }
    // The runner has switched back by now: the line names who it ran as.
    $account = $event->getAccount();
    $values = $this->values[$event->getCallId()] ?? [];
    unset($this->values[$event->getCallId()]);

    $definition = $this->toolManager->getDefinition($event->getToolId(), FALSE);
    if (!$definition instanceof ToolDefinition) {
      return;
    }
    // Run through our policy with the rules, under another name: the policy
    // writes its lines.
    $policy = ($this->policy)();
    if ($policy->runsWithRules($definition)) {
      return;
    }

    $invocation = $event->getInvocation();
    if ($invocation !== NULL && !$invocation->hasExecuted()) {
      // Bad input is a mistake, not a refusal, and leaves no line.
      if ($invocation->getResult()->getFailureCategory() === FailureCategory::Access) {
        $this->auditLogger->logRefusal($definition, $values, 'tool_access', $invoker, $account);
        // A call mcp_tools_policy let in: its record() is still to come,
        // and must not add a line that reads as if the tool ran.
        if ($policy->awaitsOutcome($definition)) {
          $policy->noteDenied($definition);
        }
      }
      return;
    }

    // It ran, or it threw on the way. A tool of ours logs from inside its
    // service. A call mcp_tools_policy let in is recorded by that module
    // once MCP Server has answered.
    if (McpToolsToolBase::owns($definition) || $policy->awaitsOutcome($definition)) {
      return;
    }
    $this->auditLogger->logForeignTool($definition, $values, $invocation !== NULL && $invocation->getResult()->isSuccess(), $invoker, $account);
  }

}
