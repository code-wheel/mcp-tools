<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_recipes\Service;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Psr\Log\LoggerInterface;

/**
 * The site's choice: is a person asked before a recipe is applied?
 *
 * On until a person switches it off on the settings form. It is not config,
 * and that is the point: a recipe, an undo and the configuration tools write
 * config, so as config a client could switch the question off and then apply
 * the recipe it is about. No tool writes here.
 */
final class AccessQuestion {

  /**
   * The key-value collection of this choice.
   */
  private const COLLECTION = 'mcp_tools_recipes.person';

  /**
   * Its key.
   */
  private const KEY = 'ask_before_access_changes';

  public function __construct(
    private readonly KeyValueFactoryInterface $keyValue,
    private readonly AccountProxyInterface $currentUser,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Whether a person is asked. Only a stored FALSE says no.
   */
  public function isOn(): bool {
    return $this->keyValue->get(self::COLLECTION)->get(self::KEY) !== FALSE;
  }

  /**
   * Keeps a person's choice, and says in the log who made it.
   *
   * @throws \LogicException
   *   From inside a tool call: the choice is not a client's to make.
   */
  public function set(bool $on): void {
    if (McpToolCallContext::isRunning()) {
      throw new \LogicException('Whether a person is asked before a recipe is applied is chosen by a person, on the settings form of MCP Tools. No tool call changes it.');
    }
    if ($on === $this->isOn()) {
      return;
    }
    $this->keyValue->get(self::COLLECTION)->set(self::KEY, $on);
    $this->logger->notice('@name switched the question before a recipe is applied @state.', [
      '@name' => $this->currentUser->getDisplayName(),
      '@state' => $on ? 'on' : 'off',
    ]);
  }

  /**
   * Forgets the choice, when the module is uninstalled.
   */
  public function clear(): void {
    $this->keyValue->get(self::COLLECTION)->deleteAll();
  }

}
