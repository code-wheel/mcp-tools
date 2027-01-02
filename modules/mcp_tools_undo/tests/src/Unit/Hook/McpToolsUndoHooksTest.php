<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_undo\Unit\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\mcp_tools\Service\SaveRefusedException;
use Drupal\mcp_tools_undo\Hook\McpToolsUndoHooks;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * The journal's hooks between an update of the code and the cache rebuild.
 *
 * Drupal then makes the class from its old container, without arguments.
 */
#[CoversClass(McpToolsUndoHooks::class)]
#[Group('mcp_tools_undo')]
final class McpToolsUndoHooksTest extends UnitTestCase {

  /**
   * The hooks that write a change down.
   */
  public static function changes(): array {
    return ['a new item' => ['entityInsert'], 'a change' => ['entityUpdate'], 'a delete' => ['entityDelete']];
  }

  /**
   * A tool's change that cannot be written down does not go through.
   */
  #[DataProvider('changes')]
  public function testBeforeTheCacheRebuild(string $hook): void {
    $hooks = new McpToolsUndoHooks();
    $entity = $this->createStub(ContentEntityInterface::class);
    $entity->method('getEntityTypeId')->willReturn('node');
    // A visitor's or an editor's, and cron, go on.
    $hooks->$hook($entity);
    $hooks->cron();

    $context = new McpToolCallContext();
    $context->enter();
    try {
      $hooks->$hook($entity);
      $this->fail('A tool changed content and the journal does not have it.');
    }
    catch (SaveRefusedException $e) {
      $this->assertStringContainsString('drush cr', $e->getMessage());
    }
    finally {
      $context->leave();
    }
  }

}
