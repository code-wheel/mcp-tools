<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Mcp;

use CodeWheel\McpEvents\ToolExecutionFailedEvent;
use CodeWheel\McpEvents\ToolExecutionStartedEvent;
use CodeWheel\McpEvents\ToolExecutionSucceededEvent;
use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\mcp_tools\Approval\ApprovalGate;
use Drupal\mcp_tools\Mcp\Error\DefaultToolErrorHandler;
use Drupal\mcp_tools\Mcp\Error\FailureText;
use Drupal\mcp_tools\Mcp\Error\ToolErrorHandlerInterface;
use Drupal\mcp_tools\Policy\ToolPolicy;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\mcp_tools\Service\AccessManager;
use Drupal\mcp_tools\Service\McpClientBridge;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\mcp_tools\Service\OtherModules;
use Drupal\mcp_tools\Service\JsonText;
use Drupal\mcp_tools\Service\SecretRedactor;
use Drupal\mcp_tools\Tool\AlwaysAsksForSomeInterface;
use Drupal\mcp_tools\Tool\AlwaysAsksInterface;
use Drupal\mcp_tools\Tool\AsksFirstInterface;
use Drupal\mcp_tools\Tool\DryRunInterface;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\tool\FailureCategory;
use Drupal\tool\Tool\Invoker;
use Drupal\tool\Tool\InvokerCapability;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\tool\TypedData\InputDefinitionInterface;
use Drupal\tool\TypedData\ListInputDefinition;
use Drupal\tool\TypedData\MapInputDefinition;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Elicitation\BooleanSchemaDefinition;
use Mcp\Schema\Elicitation\ElicitationSchema;
use Mcp\Schema\Enum\ElicitAction;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Request;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Result\CallToolResult;
use Mcp\Server\ClientGateway;
use Mcp\Server\Handler\Request\RequestHandlerInterface;
use Mcp\Server\Session\SessionInterface;
use Mcp\Server\Stateless\InputContext;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;

/**
 * Executes Drupal Tool API tools from MCP tool call requests.
 *
 * This bypasses the SDK's reflection-based parameter mapping and instead passes
 * arguments as an associative array to Tool API plugins.
 *
 * @implements \Mcp\Server\Handler\Request\RequestHandlerInterface<\Mcp\Schema\Result\CallToolResult>
 */
class ToolApiCallToolHandler implements RequestHandlerInterface {

  /**
   * Where the questions that wait for an answer are kept.
   */
  private const QUESTIONS = 'mcp_tools.questions';

  /**
   * How long a question can be answered by sending the call again: an hour.
   *
   * It counts from the first time the question was asked.
   */
  private const QUESTION_LASTS = 3600;

  /**
   * The answer to a call whose yes another call has used.
   */
  private const YES_WAS_USED = 'The yes that came with this call was already used for another one, so nothing was run. A yes is for one call. Call the tool again without it, and the user is asked.';

  public function __construct(
    private readonly PluginManagerInterface $toolManager,
    private readonly LoggerInterface $logger,
    private readonly bool $includeAllTools = FALSE,
    private readonly string $allowedProviderPrefix = 'mcp_tools',
    private readonly ?ToolInputValidator $inputValidator = NULL,
    private readonly ?ToolErrorHandlerInterface $errorHandler = NULL,
    private readonly ?EventDispatcherInterface $eventDispatcher = NULL,
    private readonly ?McpClientBridge $clientBridge = NULL,
    private readonly ?AccessManager $accessManager = NULL,
    private readonly ?McpToolCallContext $toolCallContext = NULL,
  ) {}

  /**
   * What runs a tool: Tool API's runner, with the site's rules around it.
   *
   * Taken from the container for each call and not kept. Other code builds
   * this handler too (MCPIO, tests) with the arguments it knew, and a long
   * STDIO session outlives the container it started with when a module is
   * installed along the way.
   */
  private function policy(): ToolPolicy {
    return \Drupal::service('mcp_tools.tool_policy');
  }

  /**
   * Who is calling, as Tool API passes it to the tool.
   *
   * A tool can decide by its caller. Without an invoker a call looks like
   * code of the site itself. Tool API is adding a "remote" capability for
   * callers outside the site (#3583130): it is passed as soon as the
   * installed Tool API has it.
   */
  private static function invoker(): Invoker {
    $remote = InvokerCapability::class . '::Remote';
    return defined($remote) ? new Invoker('mcp_tools', constant($remote)) : new Invoker('mcp_tools');
  }

  /**
   * {@inheritdoc}
   */
  public function supports(Request $request): bool {
    return $request instanceof CallToolRequest;
  }

  /**
   * {@inheritdoc}
   *
   * The call runs in a Fiber of its own, so Drupal's Fiber suspensions do
   * not reach the SDK. See FiberIsolation.
   */
  public function handle(Request $request, SessionInterface $session): Response|Error {
    return FiberIsolation::run(function () use ($request, $session): Response|Error {
      // The call starts like a new request before anything is checked, so
      // the access check reads the settings as they are now. A tool's own
      // enter() inside this one resets nothing a second time.
      $this->toolCallContext?->enter();
      try {
        return $this->doHandle($request, $session);
      }
      finally {
        $this->toolCallContext?->leave();
      }
    });
  }

  /**
   * Converts the JSON objects in tool arguments to arrays.
   *
   * @param mixed $value
   *   The arguments, or a value inside them.
   * @param bool $keepEmptyObjects
   *   Leave an empty object as it is, so it still reads as an object.
   *
   * @return mixed
   *   The same value with \stdClass objects turned into arrays.
   */
  private static function objectsToArrays(mixed $value, bool $keepEmptyObjects = FALSE): mixed {
    if ($value instanceof \stdClass) {
      $properties = get_object_vars($value);
      if ($properties === [] && $keepEmptyObjects) {
        return $value;
      }
      $value = $properties;
    }
    if (is_array($value)) {
      foreach ($value as $key => $item) {
        $value[$key] = self::objectsToArrays($item, $keepEmptyObjects);
      }
    }
    return $value;
  }

  /**
   * Handles a tools/call request.
   */
  private function doHandle(Request $request, SessionInterface $session): Response|Error {
    assert($request instanceof CallToolRequest);

    $startedAt = microtime(TRUE);
    $requestId = $request->getId();
    $toolName = $request->name;
    // Up to mcp/sdk 0.9 the SDK decoded every JSON object in the arguments
    // to a PHP array. From 0.10 it keeps nested objects as \stdClass, so
    // that {} and [] stay apart. Tool API inputs and the tools work with
    // arrays, so that is what they get. The input check below gets a copy
    // that keeps empty objects: an empty PHP array would read as a JSON
    // list and be refused for an input that is a map.
    $rawArguments = $request->arguments ?? [];
    $arguments = self::objectsToArrays($rawArguments);
    $sanitizedArguments = $this->sanitizeArguments($arguments);

    $pluginId = $this->mcpNameToPluginId($toolName);

    $definitions = $this->toolManager->getDefinitions();
    $definition = $definitions[$pluginId] ?? NULL;

    // A name with only "tools_" left out (mcp_search_content) is the tool
    // with it, and one with "tools_" put in (mcp_tools_redirect_create) the
    // tool without it. From here on the call is one by the full name: the same
    // checks, limits and audit line.
    $meant = $definition instanceof ToolDefinition ? NULL : ToolNameSuggester::meantAmong($toolName, array_map(static fn($id): string => McpToolsServerFactory::pluginIdToMcpName((string) $id), array_keys($definitions)));
    if ($meant !== NULL && ($definitions[$this->mcpNameToPluginId($meant)] ?? NULL) instanceof ToolDefinition) {
      $toolName = $meant;
      $pluginId = $this->mcpNameToPluginId($meant);
      $definition = $definitions[$pluginId];
    }

    if (!$definition instanceof ToolDefinition) {
      return $this->unknownTool($request->name, $definitions, $request->getId());
    }

    if (!OtherModules::offered($definition, $this->includeAllTools, $this->allowedProviderPrefix)) {
      return $this->unknownTool($request->name, $definitions, $request->getId());
    }

    $this->dispatchEvent(new ToolExecutionStartedEvent(
      $toolName,
      $pluginId,
      $sanitizedArguments,
      $requestId,
      $startedAt,
    ));

    $toolErrorHandler = $this->errorHandler ?? new DefaultToolErrorHandler($this->logger);
    $validator = $this->inputValidator ?? new ToolInputValidator(new ToolApiSchemaConverter(), $this->logger);
    $inputDefinitions = $definition->getInputDefinitions();
    $normalizedArguments = $this->normalizeArgumentsForValidation($inputDefinitions, self::objectsToArrays($rawArguments, TRUE));
    // Tools without declared inputs must still reject stray arguments —
    // their schema declares additionalProperties: false too.
    if (!empty($inputDefinitions) || !empty($normalizedArguments)) {
      $validation = $validator->validate($definition, $normalizedArguments);
      if (!$validation['valid']) {
        $result = $toolErrorHandler->validationFailed($toolName, $validation['errors']);
        $this->dispatchEvent(new ToolExecutionFailedEvent(
          $toolName,
          $pluginId,
          $sanitizedArguments,
          ToolExecutionFailedEvent::REASON_VALIDATION,
          $result,
          NULL,
          $this->calculateDurationMs($startedAt),
          $requestId,
        ));
        return new Response($requestId, $result);
      }
    }

    // Elicitation-based destructive confirmation: when the client can ask
    // its human, a bare destructive call elicits a native confirmation
    // instead of returning the refusal round-trip.
    // The question is about the values that will run: a list sent as JSON
    // text was asked about as text, which is no list, and then ran as one.
    $arguments = $this->normalizeArgumentsForValidation($inputDefinitions, $arguments);
    $elicited = $this->maybeElicitDestructiveConfirmation($pluginId, $arguments, $session, $requestId);
    if ($elicited instanceof Response) {
      return $elicited;
    }
    $arguments = $elicited;

    $gateway = NULL;
    if (class_exists(ClientGateway::class) && \Fiber::getCurrent() !== NULL) {
      $gateway = new ClientGateway($session);
    }
    $this->clientBridge?->setGateway($gateway, (array) $session->get('client_capabilities', []));
    try {
      return $this->executeCall($toolName, $pluginId, $definition, $arguments, $sanitizedArguments, $toolErrorHandler, $startedAt, $requestId);
    }
    finally {
      $this->clientBridge?->setGateway(NULL);
    }
  }

  /**
   * Runs the tool through Tool API's runner and builds the MCP response.
   *
   * The runner checks the declared permission, sets and validates the
   * inputs, asks the tool for access and executes it. The site's rules for
   * a tool of another provider are around it, in ToolPolicy.
   *
   * @param string $toolName
   *   The wire-format tool name.
   * @param string $pluginId
   *   The Tool API plugin ID.
   * @param \Drupal\tool\Tool\ToolDefinition $definition
   *   The tool's definition.
   * @param array<string, mixed> $arguments
   *   Validated (and possibly confirmation-amended) arguments.
   * @param array<string, mixed> $sanitizedArguments
   *   Redacted arguments for observability payloads.
   * @param \Drupal\mcp_tools\Mcp\Error\ToolErrorHandlerInterface $toolErrorHandler
   *   The error handler.
   * @param float $startedAt
   *   Execution start time.
   * @param mixed $requestId
   *   The JSON-RPC request id.
   */
  private function executeCall(string $toolName, string $pluginId, ToolDefinition $definition, array $arguments, array $sanitizedArguments, ToolErrorHandlerInterface $toolErrorHandler, float $startedAt, mixed $requestId): Response {
    $failed = function (string $reason, CallToolResult $result, ?\Throwable $exception = NULL) use ($toolName, $pluginId, $sanitizedArguments, $startedAt, $requestId): Response {
      $this->dispatchEvent(new ToolExecutionFailedEvent(
        $toolName,
        $pluginId,
        $sanitizedArguments,
        $reason,
        $result,
        $exception,
        $this->calculateDurationMs($startedAt),
        $requestId,
      ));
      return new Response($requestId, $result);
    };

    // The values, with best-effort upcasting.
    $values = [];
    foreach ($definition->getInputDefinitions() as $name => $inputDefinition) {
      if (!array_key_exists($name, $arguments)) {
        continue;
      }
      $values[$name] = $inputDefinition instanceof InputDefinitionInterface
        ? $this->upcastArgument($arguments[$name], $inputDefinition)
        : $arguments[$name];
      // An entity is given as the handle an earlier call returned for it.
      if ($inputDefinition instanceof InputDefinitionInterface && self::isEntityType($inputDefinition->getDataType())) {
        // An empty text is no entity: for an optional input it means not
        // given, as a null does (models send "" for a field they skip).
        if ($values[$name] === '' && !$inputDefinition->isRequired()) {
          unset($values[$name]);
          continue;
        }
        try {
          $values[$name] = $this->entitiesOfHandles($values[$name]);
        }
        catch (\Throwable $e) {
          $message = "$name: " . $e->getMessage() . ' An entity is given as a handle: the text that starts with "handle:" which a tool that returns an entity gave for it, in a call of this user.';
          return $failed(ToolExecutionFailedEvent::REASON_VALIDATION, new CallToolResult([new TextContent($message)], TRUE, [
            'success' => FALSE,
            'message' => $message,
            'data' => [],
          ]));
        }
      }
    }

    // A call a person approved in Drupal: with the values the policy runs
    // it with, so that the policy gives the approval back if Tool API
    // refuses it before the tool (its access, its input).
    if (($approval = $this->toolCallContext?->approvalRequest()) !== NULL) {
      $this->toolCallContext->admitApproved($pluginId, $values, $approval);
    }

    // The site's rules apply when this server was built with them. Another
    // module that builds this handler for its own server brings its own.
    try {
      $outcome = $this->policy()->run($definition, $values, self::invoker(), $this->accessManager !== NULL);
    }
    catch (PluginException $e) {
      return $failed(ToolExecutionFailedEvent::REASON_INSTANTIATION, $toolErrorHandler->instantiationFailed($pluginId, $e), $e);
    }
    catch (\Throwable $e) {
      // Tool API turns what a tool throws while it runs into a failed
      // result. What gets here was thrown around that, by the tool's own
      // access check for one.
      return $failed(ToolExecutionFailedEvent::REASON_EXECUTION, $toolErrorHandler->executionFailed($toolName, $e), $e);
    }

    if ($outcome instanceof ToolRefusal) {
      if ($outcome->reason === ToolRefusal::ACCESS) {
        return $failed(ToolExecutionFailedEvent::REASON_ACCESS_DENIED, $toolErrorHandler->accessDenied($toolName));
      }
      if ($outcome->reason === ToolRefusal::CONFIRMATION) {
        return $this->confirmationRefusal($requestId, $toolName, $outcome->message);
      }
      if ($outcome->reason === ToolRefusal::STAGED || $outcome->reason === ToolRefusal::UNAVAILABLE) {
        return $failed(ToolExecutionFailedEvent::REASON_POLICY, new CallToolResult([new TextContent($outcome->message)], TRUE, [
          'success' => FALSE,
          'message' => $outcome->message,
          'error' => $outcome->message,
          'error_code' => $outcome->code,
          'tool' => $toolName,
        ]));
      }
      return $failed(ToolExecutionFailedEvent::REASON_POLICY_BUDGET, new CallToolResult([new TextContent($outcome->message)], TRUE, [
        'success' => FALSE,
        'message' => $outcome->message,
        'error' => $outcome->message,
        'error_code' => $outcome->code,
        'tool' => $toolName,
        'retry_after' => $outcome->retryAfter,
        'remediation' => 'Wait for the number of seconds in retry_after, then call again.',
      ]));
    }

    $result = $outcome->getResult();
    $message = McpToolsToolBase::plainMessage($result->getMessage());

    // Refused by Tool API before the tool ran: by its declared permission,
    // by its own access check, or for an input Tool API could not take.
    if (!$outcome->hasExecuted()) {
      if ($result->getFailureCategory() === FailureCategory::Access) {
        return $failed(ToolExecutionFailedEvent::REASON_ACCESS_DENIED, $toolErrorHandler->accessDenied($toolName));
      }
      $message = $message !== '' ? $message : 'Invalid input.';
      return $failed(ToolExecutionFailedEvent::REASON_VALIDATION, new CallToolResult([new TextContent(FailureText::short($message))], TRUE, [
        'success' => FALSE,
        'message' => $message,
        'data' => [],
      ]));
    }

    if ($message === '') {
      $message = $result->isSuccess() ? 'Success.' : 'Tool execution failed.';
    }

    // A failed tool has no outputs. A tool that worked has its declared
    // outputs, each present, and what it returned when it declares none.
    // The values are the tool's own, not Tool API's formatted ones: those
    // follow the schema of Tool API's serializer, and this server
    // advertises the schema of ToolApiSchemaConverter.
    $output = [];
    if ($result->isSuccess()) {
      $context = $result->getContextValues();
      $declared = $definition->getOutputDefinitions();
      if ($declared === []) {
        $output = $context;
      }
      else {
        foreach (array_keys($declared) as $name) {
          $output[$name] = $context[$name] ?? NULL;
        }
      }
      // An entity goes out as a handle, with a line on what it stands for.
      $handleHints = [];
      if (is_array($output)) {
        foreach ($output as $name => $value) {
          $output[$name] = $this->handlesOfEntities((string) $name, $value, $handleHints);
        }
      }
      $output = $this->normalizeValue($output);
      if (is_array($output)) {
        $output = self::emptyMapsAsObjects($output, $declared);
      }
    }

    $structured = [
      'success' => $result->isSuccess(),
      'message' => $message,
      'data' => $output,
    ];

    // The message, then the data: the message and "success" were given a
    // second time inside the JSON. The structured content keeps all three.
    // A failure's text is cut for the model when it is long; the structured
    // content keeps all of it.
    $text = $result->isSuccess() ? $message : FailureText::short($message);
    if (!empty($output)) {
      $text .= "\n" . json_encode($output, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    if (!empty($handleHints)) {
      $text .= "\n" . implode("\n", $handleHints);
    }

    $callToolResult = new CallToolResult([new TextContent($text)], !$result->isSuccess(), $structured);
    if (!$result->isSuccess()) {
      return $failed(ToolExecutionFailedEvent::REASON_RESULT, $callToolResult);
    }
    $this->dispatchEvent(new ToolExecutionSucceededEvent(
      $toolName,
      $pluginId,
      $sanitizedArguments,
      $callToolResult,
      $this->calculateDurationMs($startedAt),
      $requestId,
    ));
    return new Response($requestId, $callToolResult);
  }

  /**
   * Converts MCP tool names back to Tool API plugin IDs.
   */
  private function mcpNameToPluginId(string $toolName): string {
    return str_replace('___', ':', $toolName);
  }

  /**
   * The answer to a tool name that does not exist: with the closest names.
   *
   * Only names this session is shown are offered: tools of the providers
   * this server serves, which the session may call.
   *
   * @param string $toolName
   *   The name that was used.
   * @param array $definitions
   *   All tool definitions, by plugin ID.
   * @param string|int $requestId
   *   The ID of the request.
   */
  private function unknownTool(string $toolName, array $definitions, string|int $requestId): Error {
    $names = [];
    foreach ($definitions as $pluginId => $definition) {
      if (!$definition instanceof ToolDefinition) {
        continue;
      }
      if (!OtherModules::offered($definition, $this->includeAllTools, $this->allowedProviderPrefix)) {
        continue;
      }
      if ($this->accessManager !== NULL && !$this->accessManager->listsTool($definition)) {
        continue;
      }
      $names[] = McpToolsServerFactory::pluginIdToMcpName((string) $pluginId);
    }

    $closest = ToolNameSuggester::closest($toolName, $names);
    $message = "Unknown tool: {$toolName}";
    if ($closest !== []) {
      $message .= '. Did you mean ' . implode(', ', $closest) . '?';
    }
    return Error::forMethodNotFound($message, $requestId);
  }

  /**
   * Best-effort upcasting of input arguments based on input definition.
   */
  private function upcastArgument(mixed $argument, InputDefinitionInterface $definition): mixed {
    $dataType = $definition->getDataType();

    // An object or a list sent as its JSON text is meant as the object or
    // the list. nemotron-3.5-lightning sent "fields" and "updates" that way
    // (37 refused calls in four runs), mimo-v2.6 a permission list, which
    // then read as one permission called ["access content"].
    $wantsStructure = $definition instanceof ListInputDefinition
      || $definition instanceof MapInputDefinition
      || ToolApiSchemaConverter::isMultiple($definition)
      || $dataType === 'list'
      || $dataType === 'map';
    if ($wantsStructure && is_string($argument) && preg_match('/^\s*[\[{]/', $argument)) {
      $decoded = json_decode($argument, TRUE);
      if (is_array($decoded)) {
        $argument = $decoded;
      }
    }

    if ($definition instanceof ListInputDefinition || ToolApiSchemaConverter::isMultiple($definition) || $dataType === 'list') {
      if (!is_array($argument) && $argument !== NULL && $argument !== '') {
        $argument = [$argument];
      }

      if ($definition instanceof ListInputDefinition && is_array($argument)) {
        // getItemDefinition() is on the list definition itself in every
        // Tool API version we support (1.0.0-beta12 and later).
        $itemDefinition = $definition->getItemDefinition();
        if ($itemDefinition instanceof InputDefinitionInterface) {
          foreach ($argument as $key => $value) {
            $argument[$key] = $this->upcastArgument($value, $itemDefinition);
          }
        }
      }

      return $argument;
    }

    if ($definition instanceof MapInputDefinition && is_array($argument)) {
      foreach ($definition->getPropertyDefinitions() as $propertyName => $propertyDefinition) {
        if (array_key_exists($propertyName, $argument) && $propertyDefinition instanceof InputDefinitionInterface) {
          $argument[$propertyName] = $this->upcastArgument($argument[$propertyName], $propertyDefinition);
        }
      }
      return $argument;
    }

    // A yes/no or a whole number is cast only when its meaning is plain.
    // Anything else stays as sent, and the schema check refuses it: it was
    // made FALSE ("garbage", 2, "1.0") or cut to a whole number ("1.9" to 1,
    // "1e3" to 1000), and the call went on with a value nobody sent.
    if ($dataType === 'boolean') {
      if (is_bool($argument)) {
        return $argument;
      }
      if (is_int($argument) || is_string($argument)) {
        return filter_var($argument, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $argument;
      }
      return $argument;
    }

    if ($dataType === 'integer') {
      if (is_string($argument) && preg_match('/^\s*-?\d+\s*$/', $argument)) {
        return (int) $argument;
      }
      if (is_float($argument) && floor($argument) === $argument && abs($argument) <= PHP_INT_MAX) {
        return (int) $argument;
      }
      return $argument;
    }

    if ($dataType === 'float') {
      return is_numeric($argument) ? (float) $argument : $argument;
    }

    // A number or a yes/no given to a text input is meant as its text: a
    // model sent status: 1 for "published", and the input check refused
    // it before the tool could read it.
    if ($dataType === 'string' && (is_int($argument) || is_float($argument))) {
      return (string) $argument;
    }
    if ($dataType === 'string' && is_bool($argument)) {
      return $argument ? 'true' : 'false';
    }

    return $argument;
  }

  /**
   * Whether a data type is an entity itself (not a reference to one).
   */
  private static function isEntityType(string $dataType): bool {
    return $dataType === 'entity' || str_starts_with($dataType, 'entity:');
  }

  /**
   * Tool API's entity handles, where the site's Tool API has them.
   *
   * A tool of another module may return an entity and take one (Tool
   * Belt's do). Over MCP an entity is a handle: a text Tool API keeps for
   * the user, which a later call gives back. MCP Tools' own tools take
   * and give IDs, and never get here. From the container of now: see
   * policy().
   */
  private function entityHandles(): ?object {
    return \Drupal::hasContainer() && \Drupal::hasService('tool.entity_handle_transformer')
      ? \Drupal::service('tool.entity_handle_transformer')
      : NULL;
  }

  /**
   * The entity a handle stands for, also in a list of handles.
   *
   * @param mixed $value
   *   What the client gave for an entity input.
   *
   * @return mixed
   *   The entity or entities. Something that is no text stays as it is,
   *   and Tool API's input check says what is wrong with it.
   *
   * @throws \InvalidArgumentException
   *   For a text that is no handle.
   * @throws \Throwable
   *   Tool API's own, for a handle that is unknown or has expired.
   */
  private function entitiesOfHandles(mixed $value): mixed {
    if (is_array($value)) {
      return array_map(fn(mixed $item): mixed => $this->entitiesOfHandles($item), $value);
    }
    $handles = $this->entityHandles();
    if (!is_string($value) || $handles === NULL) {
      return $value;
    }
    $resolved = $handles->resolveInput($value);
    if (is_string($resolved)) {
      throw new \InvalidArgumentException(sprintf('"%s" is not a handle. An ID alone does not say which entity is meant.', mb_substr($value, 0, 60)));
    }
    return $resolved;
  }

  /**
   * An output with its entities replaced by handles, also in a list.
   *
   * @param string $name
   *   The output's name.
   * @param mixed $value
   *   The output's value.
   * @param string[] $hints
   *   Gets a line for each handle: what it stands for, and what it is for.
   *
   * @return mixed
   *   The value, with a handle in place of each content entity.
   */
  private function handlesOfEntities(string $name, mixed $value, array &$hints): mixed {
    if (is_array($value)) {
      foreach ($value as $key => $item) {
        $value[$key] = $this->handlesOfEntities($name, $item, $hints);
      }
      return $value;
    }
    if (!$value instanceof ContentEntityInterface) {
      return $value;
    }
    $given = $this->entityHandles()?->transformOutput($name, $value);
    if ($given === NULL || !is_string($given->value)) {
      return $value;
    }
    if ($given->hint !== NULL) {
      $hints[] = $given->hint;
    }
    return $given->value;
  }

  /**
   * Normalizes values to scalars/arrays suitable for structuredContent.
   */
  private function normalizeValue(mixed $value): mixed {
    if ($value instanceof TranslatableMarkup) {
      return (string) $value;
    }

    if (is_array($value)) {
      $normalized = [];
      foreach ($value as $key => $item) {
        $normalized[$key] = $this->normalizeValue($item);
      }
      return $normalized;
    }

    if (is_object($value)) {
      if ($value instanceof \JsonSerializable) {
        return $value->jsonSerialize();
      }
      if (method_exists($value, '__toString')) {
        return (string) $value;
      }
      return get_class($value);
    }

    return $value;
  }

  /**
   * Asks the client's user before a call that needs a person's yes.
   *
   * Two kinds of call need one. A tool that declares itself destructive,
   * of MCP Tools or of another module. And a tool of MCP Tools that says so
   * for this call (AsksFirstInterface): granting a permission for trusted
   * roles only, applying a recipe no person has read.
   *
   * This method was written to leave MCP Tools' own destructive tools out,
   * "because they take a confirm flag". It named their base class without
   * importing it, so it never left one out, and only one of them has such a
   * flag. What it did is the safer rule, and is now what it says.
   *
   * Such a call runs after the client's user said yes, where the client can
   * ask. A client that cannot ask gets it run as before, unless the site
   * insists on a confirmation (access.confirm_destructive_tools): then it
   * is refused.
   *
   * Tool API also calls a write tool destructive when it declares nothing.
   * Going by that, nearly every write would be asked about, so only what
   * the tool says of itself counts here.
   *
   * @param string $pluginId
   *   The Tool API plugin ID.
   * @param array<string, mixed> $arguments
   *   The call arguments.
   * @param \Mcp\Server\Session\SessionInterface $session
   *   The MCP session, for the client's capabilities.
   * @param mixed $requestId
   *   The JSON-RPC request id, for the refusal or the declined answer.
   *
   * @return array<string, mixed>|\Mcp\Schema\JsonRpc\Response
   *   The arguments when the call may go on, or the answer that ends it.
   */
  private function maybeAskFirst(string $pluginId, array $arguments, SessionInterface $session, mixed $requestId): array|Response {
    $definition = $this->toolManager->getDefinitions()[$pluginId] ?? NULL;
    if (!$definition instanceof ToolDefinition) {
      return $arguments;
    }
    $class = $definition->getClass();
    $asksItself = is_string($class) && is_a($class, AsksFirstInterface::class, TRUE);
    $destructive = $definition->get('destructive') === TRUE
      && !(is_string($class) && is_a($class, DryRunInterface::class, TRUE) && $class::isDryRun($arguments));
    if (!$asksItself && !$destructive) {
      return $arguments;
    }

    $canAsk = class_exists(ElicitationSchema::class)
      && \Fiber::getCurrent() !== NULL
      && (new ClientGateway($session))->supportsElicitation();
    // A tool that always asks (AlwaysAsksInterface), or does for this call,
    // is not left to the site's setting: enabling a module runs code on the
    // site, and a recipe can change who may do what.
    if (!$canAsk && !$this->accessManager?->destructiveToolsNeedConfirmation() && !$this->alwaysAsks($pluginId, $class, $arguments)) {
      return $arguments;
    }

    // Ask, or refuse for want of an answer, only a session that may run the
    // tool. Any other is refused at the door, as for every tool.
    if (!$this->sessionMayRun($pluginId)) {
      return $arguments;
    }

    $toolName = McpToolsServerFactory::pluginIdToMcpName($pluginId);
    $reason = $asksItself ? $this->reasonToAsk($pluginId, $arguments) : NULL;
    if ($reason === NULL && !$destructive) {
      return $arguments;
    }
    if ($reason !== NULL) {
      $message = $reason . ' Run it?';
      $cannotAsk = $reason . ' This site runs such a call only after the user confirmed it. This client cannot ask its user, so nothing was run. No argument changes that: do not call it again. Tell the user what you wanted to run, so a person can do it or allow it.';
      $noAnswer = $reason . ' The user was asked to confirm and no answer came back, so nothing was run.';
    }
    else {
      $message = sprintf('The tool "%s" (%s, from the module %s) says it is destructive. Run it?', (string) $definition->getLabel(), $toolName, (string) $definition->getProvider());
      $shown = $this->sanitizeArguments($arguments);
      if ($shown !== []) {
        $message .= ' Arguments: ' . mb_substr(JsonText::of($shown, JSON_UNESCAPED_UNICODE), 0, 600);
      }
      $cannotAsk = "The tool '$toolName' says it is destructive, and this site runs such a tool only after the user confirmed it. This client cannot ask its user, so the tool was not run. No argument changes that: do not call it again. Tell the user what you wanted to run, so a person can do it or allow it.";
      $noAnswer = "The tool '$toolName' says it is destructive. The user was asked to confirm and no answer came back, so the tool was not run.";
    }

    if (!$canAsk) {
      // A person's approval in Drupal, where the site has the approval
      // submodule: the call waits for it, and the same call made again
      // takes it as the yes.
      // Not a call that names entities by handle: a person cannot tell
      // from here what they stand for, and a handle can be stored again.
      if (($gate = ApprovalGate::get()) !== NULL && !self::namesEntities($definition, $arguments)) {
        $why = $reason ?? ApprovalGate::plainReason($definition);
        $outcome = $gate->admit($pluginId, $arguments, $why);
        if ($outcome->approved) {
          $this->toolCallContext?->markApproved($pluginId, (int) $outcome->requestId);
          return $arguments;
        }
        $this->policy()->logRefused($definition, $this->sanitizeArguments($arguments), ToolRefusal::CONFIRMATION);
        return $this->confirmationRefusal($requestId, $toolName, $outcome->message);
      }
      $this->policy()->logRefused($definition, $this->sanitizeArguments($arguments), ToolRefusal::CONFIRMATION);
      return $this->confirmationRefusal($requestId, $toolName, $cannotAsk);
    }

    $question = self::askKey($pluginId, $arguments, $message);
    try {
      $result = (new ClientGateway($session))->elicit($message, new ElicitationSchema(
        properties: [
          'confirm' => new BooleanSchemaDefinition('Run it', 'Choose yes to run the tool.'),
        ],
        required: ['confirm'],
      ), 300, $question);
    }
    catch (\Throwable $e) {
      // The question was put and no answer came back. That is not a yes.
      $this->logger->warning('Elicitation failed for @plugin: @message', [
        '@plugin' => $pluginId,
        '@message' => $e->getMessage(),
      ]);
      $this->policy()->logRefused($definition, $this->sanitizeArguments($arguments), ToolRefusal::CONFIRMATION);
      return $this->confirmationRefusal($requestId, $toolName, $noAnswer);
    }

    // A yes is the boolean the form asks for: the text "false" or "no" was
    // taken for one, as the answer is not held to the form's schema.
    if ($result->action === ElicitAction::Accept && ($result->content['confirm'] ?? NULL) === TRUE) {
      if (!self::takeYes($session, $question, $pluginId, $arguments, $message)) {
        $this->policy()->logRefused($definition, $this->sanitizeArguments($arguments), ToolRefusal::CONFIRMATION);
        return $this->confirmationRefusal($requestId, $toolName, self::YES_WAS_USED);
      }
      // The audit lines of this call say that a person said yes.
      $this->toolCallContext?->markConfirmedByUser($pluginId);
      return $arguments;
    }

    // A person said no: a client wanted this call, and the log says so.
    $this->policy()->logRefused($definition, $this->sanitizeArguments($arguments), 'declined');
    $text = 'Declined by the user. Nothing was run.';
    return new Response($requestId, new CallToolResult(
      [new TextContent($text)],
      FALSE,
      ['success' => FALSE, 'message' => $text, 'data' => []],
    ));
  }

  /**
   * The name of a question, which a client learns only by being asked.
   *
   * On the 2026-07-28 revision a client answers by sending the call again,
   * the answer filed under the question's name. The SDK names questions by
   * their order ("elicitation_1"): a client sent the yes with its first
   * call, and no person was asked (audit of 1.0.0-beta43). Here the name is
   * a keyed hash of the call, as Drupal makes its form tokens. The other
   * revisions ask over a live session and do not use it.
   *
   * And of what the question said: an export has the same arguments each
   * time, and a yes to "1 changed" is none to 500.
   *
   * And of a random part that the site keeps until a yes takes it, so a yes
   * runs one call. The name was the same each time, and the same yes sent
   * again ran the call again, with nobody asked (found before 1.0.0-beta57).
   */
  private static function askKey(string $pluginId, array $arguments, string $message): string {
    if (!\Drupal::hasService('private_key') || !\Drupal::hasService('keyvalue.expirable')) {
      return 'confirm_' . bin2hex(random_bytes(16));
    }
    $call = self::questionId($pluginId, $arguments, $message);
    $store = \Drupal::service('keyvalue.expirable')->get(self::QUESTIONS);
    $random = self::openQuestion($store->get($call));
    if ($random === NULL) {
      // Only a new question is written. An open one was written back each
      // time, which renewed its hour, and brought it back when a yes had
      // taken it in between.
      $random = bin2hex(random_bytes(16));
      // The clock, and not the time of the request: a server over stdio is
      // one long request.
      $store->setWithExpire($call, ['random' => $random, 'until' => time() + self::QUESTION_LASTS], self::QUESTION_LASTS);
    }
    return self::questionName($call, $random);
  }

  /**
   * Uses up the yes to a question, so that it runs this call and no other.
   *
   * Only a yes that came with a call that was sent again: it is known by the
   * question's name alone. A yes over a live session was given to this very
   * call, and two calls that are the same may each get theirs.
   *
   * @return bool
   *   FALSE when another call has taken it.
   */
  private static function takeYes(SessionInterface $session, string $question, string $pluginId, array $arguments, string $message): bool {
    if (!$session->get(InputContext::class) instanceof InputContext) {
      return TRUE;
    }
    $call = self::questionId($pluginId, $arguments, $message);
    $lock = \Drupal::lock();
    if (!$lock->acquire(self::QUESTIONS . ':' . $call)) {
      return FALSE;
    }
    try {
      $store = \Drupal::service('keyvalue.expirable')->get(self::QUESTIONS);
      $random = self::openQuestion($store->get($call));
      if ($random === NULL || !hash_equals(self::questionName($call, $random), $question)) {
        return FALSE;
      }
      $store->delete($call);
      return TRUE;
    }
    finally {
      $lock->release(self::QUESTIONS . ':' . $call);
    }
  }

  /**
   * What a question is about: this call, by this user, in these words.
   */
  private static function questionId(string $pluginId, array $arguments, string $message): string {
    return hash('sha256', \Drupal::currentUser()->id() . "\0" . $pluginId . "\0" . JsonText::of($arguments) . "\0" . $message);
  }

  /**
   * The name a question goes by while it is open.
   */
  private static function questionName(string $call, string $random): string {
    return 'confirm_' . substr(hash_hmac('sha256', $call . "\0" . $random, \Drupal::service('private_key')->get() . Settings::getHashSalt()), 0, 32);
  }

  /**
   * The random part of a stored question, or NULL when it is not open.
   */
  private static function openQuestion(mixed $stored): ?string {
    return is_array($stored) && is_string($stored['random'] ?? NULL) && ($stored['until'] ?? 0) >= time() ? $stored['random'] : NULL;
  }

  /**
   * Whether this call runs only after a yes, whatever the site has set.
   */
  private function alwaysAsks(string $pluginId, mixed $class, array $arguments): bool {
    if (!is_string($class)) {
      return FALSE;
    }
    if (is_a($class, AlwaysAsksInterface::class, TRUE)) {
      return TRUE;
    }
    if (!is_a($class, AlwaysAsksForSomeInterface::class, TRUE)) {
      return FALSE;
    }
    try {
      $tool = $this->toolManager->createInstance($pluginId);
      return $tool instanceof AlwaysAsksForSomeInterface && $tool->alwaysAsks($arguments);
    }
    catch (\Throwable) {
      // The call itself will say what is wrong with the tool.
      return FALSE;
    }
  }

  /**
   * Why one of our own tools wants a yes for this call, if it does.
   */
  private function reasonToAsk(string $pluginId, array $arguments): ?string {
    try {
      $tool = $this->toolManager->createInstance($pluginId);
      return $tool instanceof AsksFirstInterface ? $tool->reasonToAsk($arguments) : NULL;
    }
    catch (\Throwable $e) {
      // The call itself will say what is wrong with the tool.
      $this->logger->warning('Could not ask @plugin whether it needs a confirmation: @message', [
        '@plugin' => $pluginId,
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * The audit line of a call that is refused here, before the policy.
   */
  private function noteRefusal(string $pluginId, array $arguments, string $reason): void {
    $definition = $this->toolManager->getDefinitions()[$pluginId] ?? NULL;
    if ($definition instanceof ToolDefinition) {
      $this->policy()->logRefused($definition, $this->sanitizeArguments($arguments), $reason);
    }
  }

  /**
   * The answer to a destructive call that could not be confirmed.
   */
  private function confirmationRefusal(mixed $requestId, string $toolName, string $message): Response {
    return new Response($requestId, new CallToolResult([new TextContent($message)], TRUE, [
      'success' => FALSE,
      'message' => $message,
      'error' => $message,
      'error_code' => 'CONFIRMATION_REQUIRED',
      'tool' => $toolName,
    ]));
  }

  /**
   * Whether this session could run a tool at all, asked before any question.
   *
   * The user of a session that may not run a tool is not asked to confirm
   * it. With the access manager this is the rule the tool list follows,
   * asked without making the tool. A handler built without one (a test,
   * another module) asks the tool itself, the way it was done before Tool
   * API's runner: that call leaves when Tool API has a way to ask without
   * an instance.
   */
  private function sessionMayRun(string $pluginId): bool {
    $definition = $this->toolManager->getDefinitions()[$pluginId] ?? NULL;
    if (!$definition instanceof ToolDefinition) {
      return FALSE;
    }
    if ($this->accessManager !== NULL) {
      return $this->accessManager->couldCall($definition);
    }
    try {
      return (bool) $this->toolManager->createInstance($pluginId)->access();
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

  /**
   * Sends an empty map as {} and not as [].
   *
   * PHP has one empty array for both; JSON does not. A client that checks
   * the result against the outputSchema rejects [] for an output declared
   * as a map, and the model gets a schema error in place of the result.
   *
   * @param array<string, mixed> $output
   *   The output values, keyed by output name.
   * @param array<string, object> $definitions
   *   The tool's output definitions.
   *
   * @return array<string, mixed>
   *   The same values, empty maps as objects.
   */
  private static function emptyMapsAsObjects(array $output, array $definitions): array {
    foreach ($definitions as $name => $definition) {
      if (($output[$name] ?? NULL) === []
        && method_exists($definition, 'getDataType')
        && (string) $definition->getDataType() === 'map') {
        $output[$name] = new \stdClass();
      }
    }
    return $output;
  }

  /**
   * Prepares arguments for validation by applying best-effort upcasting.
   *
   * @param array<string, \Drupal\tool\TypedData\InputDefinitionInterface> $inputDefinitions
   *   Tool input definitions.
   * @param array<string, mixed> $arguments
   *   Raw arguments.
   *
   * @return array<string, mixed>
   *   Normalized arguments.
   */
  private function normalizeArgumentsForValidation(array $inputDefinitions, array $arguments): array {
    $normalized = $arguments;
    foreach ($inputDefinitions as $name => $definition) {
      if (!array_key_exists($name, $normalized)) {
        continue;
      }
      // A null for an optional input means it was not given: clients in
      // typed languages send every field, and Tool API's own schema takes
      // null there. A required input is not given by a null.
      if ($normalized[$name] === NULL && !$definition->isRequired()) {
        unset($normalized[$name]);
        continue;
      }
      $normalized[$name] = $this->upcastArgument($normalized[$name], $definition);
    }

    return $normalized;
  }

  /**
   * Destructive tools that elicit a user confirmation when possible.
   *
   * The confirm_argument is the boolean flag the tool requires for the
   * destructive default; when any bypass_argument is present the call is
   * not the destructive default and no confirmation is needed.
   *
   * @var array<string, array{confirm_argument: string, bypass_arguments: list<string>, message: string}>
   */
  private const CONFIRMATION_TOOLS = [
    'mcp_delete_content' => [
      'confirm_argument' => 'confirm_delete_all',
      'bypass_arguments' => ['language'],
      'message' => 'This will permanently delete node @nid including ALL of its language versions. Proceed?',
    ],
  ];

  /**
   * Elicits a native user confirmation for a bare destructive call.
   *
   * Only runs when the installed SDK supports elicitation, the request is
   * executing inside a Fiber (streaming transports), and the client
   * advertised the elicitation capability. In every other case the
   * arguments pass through unchanged and the tool's own refusal-based
   * guardrail still applies.
   *
   * @param string $pluginId
   *   The Tool API plugin ID.
   * @param array<string, mixed> $arguments
   *   The validated call arguments.
   * @param \Mcp\Server\Session\SessionInterface $session
   *   The MCP session.
   * @param mixed $requestId
   *   The JSON-RPC request id.
   *
   * @return array<string, mixed>|\Mcp\Schema\JsonRpc\Response
   *   The (possibly confirmed) arguments, or a declined-response.
   */
  private function maybeElicitDestructiveConfirmation(string $pluginId, array $arguments, SessionInterface $session, mixed $requestId): array|Response {
    $confirmation = self::CONFIRMATION_TOOLS[$pluginId] ?? NULL;
    if ($confirmation === NULL) {
      return $this->maybeAskFirst($pluginId, $arguments, $session, $requestId);
    }
    // The flag comes from the model, so it is not the user's yes: such a
    // call, and one the flag is not for, is asked about like any other.
    if (!empty($arguments[$confirmation['confirm_argument']])) {
      return $this->maybeAskFirst($pluginId, $arguments, $session, $requestId);
    }
    foreach ($confirmation['bypass_arguments'] as $bypass) {
      if (isset($arguments[$bypass]) && $arguments[$bypass] !== '') {
        return $this->maybeAskFirst($pluginId, $arguments, $session, $requestId);
      }
    }
    if (!class_exists(ElicitationSchema::class) || \Fiber::getCurrent() === NULL) {
      return $arguments;
    }

    $gateway = new ClientGateway($session);
    if (!$gateway->supportsElicitation()) {
      return $arguments;
    }

    // Ask only a session that may run the tool. The question used to come
    // before the access check, so the user of a read-only session was asked
    // to confirm a deletion that was then refused.
    if (!$this->sessionMayRun($pluginId)) {
      return $arguments;
    }

    $message = strtr($confirmation['message'], ['@nid' => (string) ($arguments['nid'] ?? '?')]);
    // What the tool itself has to say first: what uses the page, and what
    // goes with it. The person saw the page's number and no more.
    $reason = $this->reasonToAsk($pluginId, $arguments);
    if ($reason !== NULL) {
      $message = $reason . ' ' . $message;
    }
    $question = self::askKey($pluginId, $arguments, $message);
    try {
      $result = $gateway->elicit($message, new ElicitationSchema(
        properties: [
          'confirm' => new BooleanSchemaDefinition('Confirm deletion', 'Choose yes to delete everything.'),
        ],
        required: ['confirm'],
      ), 300, $question);
    }
    catch (\Throwable $e) {
      // The question was put and no answer came back. That is not a yes, and
      // the tool's own refusal would name the flag that skips it.
      $this->logger->warning('Elicitation failed for @plugin: @message', [
        '@plugin' => $pluginId,
        '@message' => $e->getMessage(),
      ]);
      $this->noteRefusal($pluginId, $arguments, ToolRefusal::CONFIRMATION);
      return $this->confirmationRefusal($requestId, McpToolsServerFactory::pluginIdToMcpName($pluginId), 'The user was asked to confirm the deletion and no answer came back, so nothing was deleted.');
    }

    // A yes is the boolean the form asks for: the text "false" or "no" was
    // taken for one, as the answer is not held to the form's schema.
    if ($result->action === ElicitAction::Accept && ($result->content['confirm'] ?? NULL) === TRUE) {
      if (!self::takeYes($session, $question, $pluginId, $arguments, $message)) {
        $this->noteRefusal($pluginId, $arguments, ToolRefusal::CONFIRMATION);
        return $this->confirmationRefusal($requestId, McpToolsServerFactory::pluginIdToMcpName($pluginId), self::YES_WAS_USED);
      }
      $arguments[$confirmation['confirm_argument']] = TRUE;
      $this->toolCallContext?->markConfirmedByUser($pluginId);
      return $arguments;
    }
    $this->noteRefusal($pluginId, $arguments, 'declined');

    $text = 'Deletion declined by the user. Nothing was deleted.';
    return new Response($requestId, new CallToolResult(
      [new TextContent($text)],
      FALSE,
      ['success' => FALSE, 'message' => $text, 'data' => []],
    ));
  }

  /**
   * Dispatches tool execution events without blocking tool execution.
   */
  private function dispatchEvent(object $event): void {
    if ($this->eventDispatcher === NULL) {
      return;
    }

    try {
      $this->eventDispatcher->dispatch($event);
    }
    catch (\Throwable $e) {
      $this->logger->error('Failed to dispatch MCP tool event: @event | @message', [
        '@event' => $event::class,
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Redacts sensitive values from tool arguments for observability payloads.
   *
   * @param array<string, mixed> $arguments
   *   Raw tool arguments.
   *
   * @return array<string, mixed>
   *   Sanitized arguments.
   */
  private function sanitizeArguments(array $arguments): array {
    return SecretRedactor::redactOpened($arguments);
  }

  /**
   * Converts a start timestamp into a duration in milliseconds.
   */
  private function calculateDurationMs(float $startedAt): float {
    return max(0.0, (microtime(TRUE) - $startedAt) * 1000.0);
  }

  /**
   * Whether the call gives an entity input (by handle).
   */
  private static function namesEntities(ToolDefinition $definition, array $arguments): bool {
    foreach ($definition->getInputDefinitions() as $name => $inputDefinition) {
      if (($arguments[$name] ?? '') !== '' && $inputDefinition instanceof InputDefinitionInterface && self::isEntityType($inputDefinition->getDataType())) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
