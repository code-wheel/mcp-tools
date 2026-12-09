<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ai\EventSubscriber;

use Drupal\ai\Event\AiProviderResponseBaseEvent;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PostStreamingResponseEvent;
use Drupal\ai\OperationType\Chat\ChatInput;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutput;
use Drupal\ai\OperationType\Chat\Tools\ToolsFunctionOutputInterface;
use Drupal\ai\OperationType\Chat\Tools\ToolsInputInterface;
use Drupal\mcp_tools\Mcp\ToolApiGateway;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Answers a model's call of a function its agent does not have.
 *
 * Drupal AI 1.5 and 1.6 end the agent's whole run there. Its OpenAI-style
 * providers (Ollama's among them) make the call without a name, and the
 * first reader of the name throws ("Typed property
 * ToolsFunctionOutput::$name must not be accessed before initialization");
 * a streamed answer keeps the name, and AI Agents throws "Function with
 * name ... not found". Local models do it now and then, most often by
 * calling a tool by the name the gateway's find gave (gpt-oss:20b, 30 of
 * 72 tasks in job 34, 2026-11-27). Reported: Drupal AI #3583760.
 *
 * Such a call becomes one the agent can run. An agent with the gateway's
 * run function runs the name as a tool through it, with the rules of that
 * function: what the model meant, and nothing the agent could not do. Any
 * other gets mcp_tools_missing_function, which tells the model nothing ran.
 *
 * Only a call of a function the request offered is left as it is. Drupal
 * AI finds a function call by name among all of the site's, so a streamed
 * call of another agent's function, or of an action the agent was not
 * given, ran as the current user; it is answered now too.
 */
final class MissingFunctionCallSubscriber implements EventSubscriberInterface {

  /**
   * The function call that answers the rest.
   */
  public const ANSWER = 'mcp_tools_missing_function';

  public function __construct(
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Before anything reads a call's name: Drupal AI's own subscribers run
    // at 20 and 10, AI Logging and AI Agents' status at 0.
    return [
      PostGenerateResponseEvent::EVENT_NAME => ['answerMissingFunctions', 1000],
      PostStreamingResponseEvent::EVENT_NAME => ['answerMissingFunctions', 1000],
    ];
  }

  /**
   * Puts a call the agent can run in place of each one it cannot.
   */
  public function answerMissingFunctions(AiProviderResponseBaseEvent $event): void {
    $input = $event->getInput();
    $output = $event->getOutput();
    if (!$input instanceof ChatInput || !$output instanceof ChatOutput) {
      return;
    }
    $offered = $input->getChatTools();
    $message = $output->getNormalized();
    if ($offered === NULL || !$message instanceof ChatMessage || !$message->getTools()) {
      return;
    }
    $calls = [];
    $changed = FALSE;
    foreach (array_values($message->getTools()) as $position => $call) {
      $name = self::name($call);
      if ($name !== NULL && $offered->getFunctionByName($name) !== NULL) {
        $calls[] = $call;
        continue;
      }
      $calls[] = $this->answer($call, $name ?? self::rawName($output->getRawOutput(), $position, $call->getToolId()), $offered);
      $changed = TRUE;
    }
    if ($changed) {
      $message->setTools($calls);
    }
  }

  /**
   * The call to put in place of one the agent cannot run.
   */
  private function answer(ToolsFunctionOutputInterface $call, string $name, ToolsInputInterface $offered): ToolsFunctionOutput {
    $run = $offered->getFunctionByName(ToolApiGateway::EXECUTE_TOOL);
    if ($run !== NULL && $name !== '') {
      $this->logger->info('A model called @name, which its agent does not have; it went through @run.', [
        '@name' => $name,
        '@run' => ToolApiGateway::EXECUTE_TOOL,
      ]);
      return new ToolsFunctionOutput($run, $call->getToolId(), [
        'tool_name' => $name,
        'arguments' => self::arguments($call),
      ]);
    }
    $this->logger->info('A model called @name, which its agent does not have; it was told so.', [
      '@name' => $name === '' ? '(no name)' : $name,
    ]);
    $answer = new ToolsFunctionOutput(NULL, $call->getToolId(), ['function_name' => $name]);
    $answer->setName(self::ANSWER);
    return $answer;
  }

  /**
   * The call's name, or NULL when Drupal AI made it without one.
   */
  private static function name(ToolsFunctionOutputInterface $call): ?string {
    try {
      return $call->getName();
    }
    catch (\Error) {
      return NULL;
    }
  }

  /**
   * The name the model used, from the provider's raw answer.
   *
   * Drupal AI's OpenAI-style provider makes one call of each raw tool call,
   * in order, so the call's position finds it even where a server repeats
   * or leaves out the ids; the id must agree. '' when the raw answer has
   * another shape: that call is answered, not run.
   */
  private static function rawName(mixed $raw, int $position, string $id): string {
    $tool_call = is_array($raw) ? ($raw['choices'][0]['message']['tool_calls'][$position] ?? NULL) : NULL;
    if (is_array($tool_call) && (string) ($tool_call['id'] ?? '') === $id && is_string($tool_call['function']['name'] ?? NULL)) {
      return $tool_call['function']['name'];
    }
    return '';
  }

  /**
   * The call's arguments, by name.
   */
  private static function arguments(ToolsFunctionOutputInterface $call): array {
    $arguments = [];
    foreach ($call->getArguments() as $argument) {
      $arguments[$argument->getName()] = $argument->getValue();
    }
    return $arguments;
  }

}
