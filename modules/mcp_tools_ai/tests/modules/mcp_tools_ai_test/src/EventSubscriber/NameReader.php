<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_ai_test\EventSubscriber;

use Drupal\ai\Event\AiProviderResponseBaseEvent;
use Drupal\ai\Event\PostGenerateResponseEvent;
use Drupal\ai\Event\PostStreamingResponseEvent;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Reads every call's name after a model answers, as AI Logging does.
 *
 * At AI Logging's priority (0). A call without a name ends the run here,
 * as there, unless mcp_tools_ai answered it first.
 */
final class NameReader implements EventSubscriberInterface {

  /**
   * The names read, in order.
   *
   * @var string[]
   */
  public static array $seen = [];

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      PostGenerateResponseEvent::EVENT_NAME => 'read',
      PostStreamingResponseEvent::EVENT_NAME => 'read',
    ];
  }

  /**
   * Reads the names of the answer's calls.
   */
  public function read(AiProviderResponseBaseEvent $event): void {
    $output = $event->getOutput();
    $message = $output instanceof ChatOutput ? $output->getNormalized() : NULL;
    foreach ($message instanceof ChatMessage ? ($message->getTools() ?? []) : [] as $call) {
      self::$seen[] = $call->getName();
    }
  }

}
