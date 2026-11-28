<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_oauth\EventSubscriber;

use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\mcp_tools_oauth\Cimd\CimdClients;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * A change of the setting ends the clients it no longer takes.
 *
 * And a change of the scopes reaches every client made here at once, not
 * when its document is next fetched.
 *
 * Every save of any configuration reaches this. The clients service is
 * made only for a save of this module's setting that changes it while it
 * was on: before that no client was made here.
 */
final class CimdSettingsSubscriber implements EventSubscriberInterface {

  /**
   * Constructs the subscriber.
   *
   * @param \Closure(): \Drupal\mcp_tools_oauth\Cimd\CimdClients $clients
   *   Gives the clients service.
   */
  public function __construct(
    private readonly \Closure $clients,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ConfigEvents::SAVE => 'onSave'];
  }

  /**
   * Removes the clients the setting now refuses; gives the rest its scopes.
   */
  public function onSave(ConfigCrudEvent $event): void {
    $config = $event->getConfig();
    // Only while it was on can a client have been made here.
    if ($config->getName() === 'mcp_tools_oauth.settings' && $event->isChanged('cimd') && !empty($config->getOriginal('cimd.enabled', FALSE))) {
      $clients = ($this->clients)();
      if ($clients instanceof CimdClients) {
        $clients->removeNotAccepted();
        if ($config->get('cimd.scopes') !== $config->getOriginal('cimd.scopes')) {
          $clients->applyScopes();
        }
      }
    }
  }

}
