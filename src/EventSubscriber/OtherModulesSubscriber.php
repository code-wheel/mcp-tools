<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\EventSubscriber;

use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * A change of the other modules a site offers reaches the cached tool lists.
 *
 * Drupal AI keeps a function call per tool in a plugin cache. It was
 * cleared only when the settings form was saved, so a change by drush, a
 * config import or a recipe left an unticked module's tools listed there
 * (review of beta34, 2026-11-28).
 */
final class OtherModulesSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly \Closure $pluginCacheClearer,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ConfigEvents::SAVE => 'onSave'];
  }

  /**
   * Clears the plugin caches when access.other_modules changed.
   */
  public function onSave(ConfigCrudEvent $event): void {
    if ($event->getConfig()->getName() === 'mcp_tools.settings' && $event->isChanged('access.other_modules')) {
      ($this->pluginCacheClearer)()->clearCachedDefinitions();
    }
  }

}
