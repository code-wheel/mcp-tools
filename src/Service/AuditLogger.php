<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Service;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\Tool\ToolOperation;

/**
 * Service for logging MCP write operations.
 *
 * Shared by all MCP write submodules.
 */
class AuditLogger implements AuditLoggerInterface {

  /**
   * How many refusal lines one client gets in a minute.
   */
  private const REFUSAL_LINES_PER_MINUTE = 60;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * The entries this process gave the log, for entries().
   */
  private int $entries = 0;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected AccountProxyInterface $currentUser,
    LoggerChannelFactoryInterface $loggerFactory,
    protected AccessManager $accessManager,
    protected RequestStack $requestStack,
    protected McpToolCallContext $toolCallContext,
    protected RateLimiter $rateLimiter,
  ) {
    $this->logger = $loggerFactory->get('mcp_tools');
  }

  /**
   * Log a write operation.
   *
   * @param string $operation
   *   The operation type (e.g., 'create_content_type', 'add_field').
   * @param string $entityType
   *   The entity type being modified.
   * @param string $entityId
   *   The entity ID or identifier.
   * @param array $details
   *   Additional details about the operation.
   * @param bool $success
   *   Whether the operation succeeded.
   * @param bool $sensitive
   *   Whether a person should look at it: see logSensitive().
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Whose call it was, when that is not the current user: a call heard
   *   of after Tool API's runner switched back from the account it ran as.
   */
  public function log(string $operation, string $entityType, string $entityId, array $details = [], bool $success = TRUE, bool $sensitive = FALSE, ?AccountInterface $account = NULL): void {
    $this->entries++;
    $config = $this->configFactory->get('mcp_tools.settings');

    // Check if audit logging is enabled (default TRUE for write operations).
    $enabled = $config->get('access.audit_logging');
    if ($enabled === NULL) {
      $enabled = TRUE;
    }
    if (!$enabled) {
      return;
    }

    // Drush has a request too, so a request alone does not mean HTTP. Our
    // endpoint marks its request with the key that was used.
    $request = $this->requestStack->getCurrentRequest();
    $viaEndpoint = $request && $request->attributes->has('mcp_tools.client_id');
    $transport = ($viaEndpoint || PHP_SAPI !== 'cli') ? 'http' : 'cli';

    $client = '';
    if ($request) {
      $client = (string) $request->attributes->get('mcp_tools.client_id', '');
    }
    if ($client === '') {
      $rateStatus = $this->rateLimiter->getStatus();
      $client = (string) ($rateStatus['client_id'] ?? '-');
    }
    if ($client === '') {
      $client = '-';
    }

    $scopes = $this->accessManager->getCurrentScopes();
    $scopesText = $scopes ? implode(',', $scopes) : '-';

    $correlationId = $this->toolCallContext->getCorrelationId() ?? '-';

    $context = [
      '@operation' => $operation,
      '@entity_type' => $entityType,
      '@entity_id' => $entityId,
      '@user' => ($account ?? $this->currentUser)->getAccountName() ?: 'anonymous',
      '@uid' => ($account ?? $this->currentUser)->id(),
      '@cid' => $correlationId,
      '@transport' => $transport,
      '@client' => $client,
      '@scopes' => $scopesText,
    ];

    $message = 'MCP[@cid] (@transport, client: @client, scopes: @scopes): @operation on @entity_type "@entity_id" by @user (uid: @uid)';

    // A person approved this call in Drupal (mcp_tools_approval), or the
    // client's user was asked about it and said yes.
    $confirmed = $this->toolCallContext->wasConfirmedByUser();
    if (($approval = $this->toolCallContext->approvalRequest()) !== NULL) {
      $details['approved_in_drupal'] = $approval;
    }
    elseif ($confirmed) {
      $details['confirmed_by_user'] = TRUE;
    }

    if (!empty($details)) {
      $safeDetails = $this->sanitizeDetails($details);
      $message .= ' | Details: @details';
      // A line without its details would hide what was done.
      $context['@details'] = JsonText::of($safeDetails);
    }

    if (!$success) {
      $this->logger->error($message, $context);
    }
    elseif ($sensitive && !$confirmed) {
      $this->logger->warning($message, $context);
    }
    else {
      $this->logger->notice($message, $context);
    }
  }

  /**
   * Logs a call to a write or trigger tool of another provider.
   *
   * MCP Tools' own tools log from inside their services, with the thing
   * they changed. For a Tool API tool of another module, whoever ran it logs
   * here: which tool, whose, the arguments, and whether it worked. A read
   * tool and a tool of MCP Tools itself leave no line.
   *
   * @param \Drupal\tool\Tool\ToolDefinition $definition
   *   The tool that ran.
   * @param array<string, mixed> $arguments
   *   The arguments it ran with.
   * @param bool $success
   *   Whether it reported success.
   * @param string|null $invoker
   *   Who ran it, when that was not MCP Tools: the name the caller gave
   *   Tool API's runner.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Whose call it was, when that is not the current user.
   */
  public function logForeignTool(ToolDefinition $definition, array $arguments, bool $success, ?string $invoker = NULL, ?AccountInterface $account = NULL): void {
    if (McpToolsToolBase::owns($definition)) {
      return;
    }
    $provider = (string) $definition->getProvider();
    $operation = $definition->getOperation() ?? ToolOperation::Transform;
    if (!in_array($operation, [ToolOperation::Write, ToolOperation::Trigger], TRUE)) {
      return;
    }

    $this->log('run_' . $operation->value . '_tool', 'tool', (string) $definition->id(), [
      'provider' => $provider,
      'declared_destructive' => $definition->get('destructive') === TRUE,
      'arguments' => $arguments,
    ] + ($invoker !== NULL ? ['invoker' => $invoker] : []), $success, FALSE, $account);
  }

  /**
   * Logs a call the site's rules refused before it ran.
   *
   * Any tool, ours included: a call can be refused for its scope, read-only
   * mode, a limit, a missing yes or a stage, and a tool of ours is held to
   * the last two here too. The line names the tool, its provider, why it was
   * refused and the values, secrets redacted. A warning: a client trying
   * what it may not is what a person reading the log looks for.
   *
   * @param \Drupal\tool\Tool\ToolDefinition $definition
   *   The tool that was asked for.
   * @param array<string, mixed> $arguments
   *   The values of the call.
   * @param string $reason
   *   The refusal's reason: one of ToolRefusal's constants, or
   *   'tool_access' for a call Tool API itself denied.
   * @param string|null $invoker
   *   Who made the call, when that was not MCP Tools.
   * @param \Drupal\Core\Session\AccountInterface|null $account
   *   Whose call it was, when that is not the current user.
   */
  public function logRefusal(ToolDefinition $definition, array $arguments, string $reason, ?string $invoker = NULL, ?AccountInterface $account = NULL): void {
    $this->entries++;
    // A refused call costs a client nothing: its lines are capped, so they
    // are no way to fill the log or to push the lines of real writes out
    // of it. One line says that the rest of the minute is left out.
    $count = $this->rateLimiter->countRefusalLine();
    if ($count > self::REFUSAL_LINES_PER_MINUTE) {
      if ($count === self::REFUSAL_LINES_PER_MINUTE + 1) {
        $this->log('refused_calls_not_logged', 'tool', (string) $definition->id(), [
          'note' => sprintf('This client had more than %d calls refused within a minute. The further ones of this minute leave no line.', self::REFUSAL_LINES_PER_MINUTE),
        ], TRUE, TRUE, $account);
      }
      return;
    }
    $this->log('refused_call', 'tool', (string) $definition->id(), [
      'reason' => $reason,
      'provider' => (string) $definition->getProvider(),
      'arguments' => self::cut($arguments),
    ] + ($invoker !== NULL ? ['invoker' => $invoker] : []), TRUE, TRUE, $account);
  }

  /**
   * The values of a refused call, small enough for a log line.
   *
   * A value over 500 characters is cut to its start and its size. When the
   * whole is still big (many values), only the names and sizes stay.
   *
   * @param array<string, mixed> $arguments
   *   The values.
   *
   * @return array<string, mixed>
   *   The same names, with what fits.
   */
  private static function cut(array $arguments): array {
    $size = static fn(mixed $value): int => strlen(is_string($value) ? $value : JsonText::of(['v' => $value]));
    foreach ($arguments as $name => $value) {
      $length = $size($value);
      if ($length > 500) {
        $arguments[$name] = is_string($value)
          ? mb_substr($value, 0, 200) . sprintf('… [cut, %d characters]', mb_strlen($value))
          : sprintf('[cut, %d bytes as JSON]', $length);
      }
    }
    if (strlen(JsonText::of($arguments)) > 4000) {
      return [
        'cut' => sprintf('%d values, too big for a log line', count($arguments)),
        'names' => array_slice(array_map('strval', array_keys($arguments)), 0, 50),
      ];
    }
    return $arguments;
  }

  /**
   * Log a successful operation.
   */
  public function logSuccess(string $operation, string $entityType, string $entityId, array $details = []): void {
    $this->log($operation, $entityType, $entityId, $details, TRUE);
  }

  /**
   * How many entries this process gave the log, written or not.
   *
   * A tool compares it before and after its call: one that was refused, or
   * broke, with nothing said to the log leaves its line then. Entries that
   * the settings or the cap leave out count too.
   */
  public function entries(): int {
    return $this->entries;
  }

  /**
   * Logs something that worked and that a person should look at.
   *
   * It is written as a warning, so it stands out among the notices. When
   * the client's user was asked about the call and said yes, a person has
   * seen it already, and it is a notice like any other.
   */
  public function logSensitive(string $operation, string $entityType, string $entityId, array $details = []): void {
    $this->log($operation, $entityType, $entityId, $details, TRUE, TRUE);
  }

  /**
   * Log a failed operation.
   */
  public function logFailure(string $operation, string $entityType, string $entityId, array $details = []): void {
    $this->log($operation, $entityType, $entityId, $details, FALSE);
  }

  /**
   * Sanitize details to remove sensitive information.
   */
  protected function sanitizeDetails(array $details): array {
    return SecretRedactor::redactOpened($details);
  }

}
