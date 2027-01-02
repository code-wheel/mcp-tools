<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_undo;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityListBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * The tool calls that changed something, newest first, with an undo.
 */
class McpToolCallListBuilder extends EntityListBuilder {

  /**
   * {@inheritdoc}
   */
  protected $limit = 50;

  public function __construct(EntityTypeInterface $entity_type, EntityStorageInterface $storage, protected DateFormatterInterface $dateFormatter) {
    parent::__construct($entity_type, $storage);
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static($entity_type, $container->get('entity_type.manager')->getStorage($entity_type->id()), $container->get('date.formatter'));
  }

  /**
   * {@inheritdoc}
   */
  protected function getEntityIds() {
    return $this->getStorage()->getQuery()->accessCheck(TRUE)->sort('created', 'DESC')->sort('id', 'DESC')->pager($this->limit)->execute();
  }

  /**
   * {@inheritdoc}
   */
  public function buildHeader(): array {
    return [
      'time' => $this->t('Time'),
      'user' => $this->t('User'),
      'summary' => $this->t('What it changed'),
      'state' => $this->t('State'),
    ] + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity): array {
    $owner = $entity->get('uid')->entity;
    return [
      'time' => $this->dateFormatter->format((int) $entity->get('created')->value, 'short'),
      'user' => $owner ? $owner->getDisplayName() : $this->t('Anonymous'),
      'summary' => (string) $entity->get('summary')->value,
      'state' => $entity->get('state')->value === 'undone' ? $this->t('Undone') : $this->t('Applied'),
    ] + parent::buildRow($entity);
  }

  /**
   * {@inheritdoc}
   */
  protected function getDefaultOperations(EntityInterface $entity, ?CacheableMetadata $cacheability = NULL): array {
    $operations = [];
    if ($entity->access('undo')) {
      $operations['undo'] = [
        'title' => $this->t('Undo'),
        'weight' => 0,
        'url' => Url::fromRoute('entity.mcp_tool_call.undo_form', ['mcp_tool_call' => $entity->id()]),
      ];
    }
    return $operations;
  }

  /**
   * {@inheritdoc}
   */
  public function render(): array {
    $build = parent::render();
    $build['table']['#empty'] = $this->t('No tool call has changed anything yet. Only calls made while MCP Tools - Undo is on are kept.');
    return $build;
  }

}
