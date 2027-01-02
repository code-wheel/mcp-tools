<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\mcp_tools\Hook\McpToolsHooks;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\mcp_tools\Service\SaveRefusedException;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * The hooks between an update of the code and the cache rebuild.
 *
 * Drupal then makes the class from its old container, without arguments,
 * and every save on the site runs its presave hook.
 */
#[CoversClass(McpToolsHooks::class)]
#[Group('mcp_tools')]
final class McpToolsHooksTest extends UnitTestCase {

  /**
   * A visitor's save goes on; a tool's, which cannot be checked, does not.
   */
  public function testBeforeTheCacheRebuild(): void {
    $hooks = new McpToolsHooks();
    $entity = $this->createStub(EntityInterface::class);
    $hooks->entityPresave($entity);
    $hooks->modulesUninstalled(['some_module']);

    $context = new McpToolCallContext();
    $context->enter();
    try {
      $hooks->entityPresave($entity);
      $this->fail('A tool saved without the save guard.');
    }
    catch (SaveRefusedException $e) {
      $this->assertStringContainsString('drush cr', $e->getMessage());
    }
    finally {
      $context->leave();
    }
    // And after the call, saves go on.
    $hooks->entityPresave($entity);
  }

}
