<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Service;

use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\Tests\UnitTestCase;

#[\PHPUnit\Framework\Attributes\CoversClass(\Drupal\mcp_tools\Service\McpToolCallContext::class)]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools')]
final class McpToolCallContextTest extends UnitTestCase {

  public function testContextTracksNestedExecution(): void {
    $context = new McpToolCallContext();
    $this->assertFalse($context->isActive());
    $this->assertNull($context->getCorrelationId());

    $context->enter();
    $this->assertTrue($context->isActive());
    $correlationId = $context->getCorrelationId();
    $this->assertNotNull($correlationId);
    $this->assertSame($correlationId, $context->getCorrelationId());

    $context->enter();
    $this->assertTrue($context->isActive());
    $this->assertSame($correlationId, $context->getCorrelationId());

    $context->leave();
    $this->assertTrue($context->isActive());
    $this->assertSame($correlationId, $context->getCorrelationId());

    $context->leave();
    $this->assertFalse($context->isActive());
    $this->assertNull($context->getCorrelationId());

    // Extra leaves should not underflow.
    $context->leave();
    $this->assertFalse($context->isActive());
    $this->assertNull($context->getCorrelationId());
  }

  public function testMultipleEnterLeaveCyclesGenerateNewCorrelationIds(): void {
    $context = new McpToolCallContext();

    // First cycle.
    $context->enter();
    $firstCorrelationId = $context->getCorrelationId();
    $this->assertNotNull($firstCorrelationId);
    $context->leave();
    $this->assertNull($context->getCorrelationId());

    // Second cycle should generate a new correlation ID.
    $context->enter();
    $secondCorrelationId = $context->getCorrelationId();
    $this->assertNotNull($secondCorrelationId);
    $this->assertNotSame($firstCorrelationId, $secondCorrelationId);
    $context->leave();
  }

  public function testCorrelationIdFormatIsHex(): void {
    $context = new McpToolCallContext();

    $context->enter();
    $correlationId = $context->getCorrelationId();
    $this->assertNotNull($correlationId);
    // Should be 16 hex characters (8 bytes = 16 hex chars).
    $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $correlationId);
    $context->leave();
  }

  public function testLeaveDoesNothingWhenNotActive(): void {
    $context = new McpToolCallContext();

    // Multiple leaves when not active should be safe.
    $context->leave();
    $context->leave();
    $context->leave();

    $this->assertFalse($context->isActive());
    $this->assertNull($context->getCorrelationId());
  }

  public function testDeepNesting(): void {
    $context = new McpToolCallContext();

    // Deep nesting should work.
    for ($i = 0; $i < 10; $i++) {
      $context->enter();
    }
    $this->assertTrue($context->isActive());
    $correlationId = $context->getCorrelationId();

    // All leaves should maintain same correlation until last.
    for ($i = 0; $i < 9; $i++) {
      $context->leave();
      $this->assertTrue($context->isActive());
      $this->assertSame($correlationId, $context->getCorrelationId());
    }

    // Final leave should deactivate.
    $context->leave();
    $this->assertFalse($context->isActive());
    $this->assertNull($context->getCorrelationId());
  }

  /**
   * A yes is for the call that asked it, and for the tool it was asked of.
   *
   * One flag for the process was a yes for every call in it: a call the
   * STDIO server ran in another fiber while the asked one waited, and a
   * tool that a confirmed tool called (audit of 1.0.0-beta43).
   */
  public function testAYesIsForTheCallAndTheToolThatAsked(): void {
    $context = new McpToolCallContext();
    $context->enter();
    $asked = new \Fiber(function () use ($context): array {
      $context->markConfirmedByUser('mcp_structure_delete_role');
      \Fiber::suspend();
      return [
        $context->wasConfirmedByUser('mcp_structure_delete_role'),
        $context->wasConfirmedByUser('mcp_structure_delete_content_type'),
        $context->wasConfirmedByUser(),
      ];
    });
    $asked->start();
    // Another call, run while the asked one waits.
    $other = new \Fiber(static fn(): array => [
      $context->wasConfirmedByUser('mcp_structure_delete_role'),
      $context->wasConfirmedByUser(),
    ]);
    $other->start();
    $this->assertSame([FALSE, FALSE], $other->getReturn(), 'A call in another fiber took the yes of the call that asked.');
    $asked->resume();
    $this->assertSame([TRUE, FALSE, TRUE], $asked->getReturn(), 'The yes for one tool was a yes for another tool of the call.');

    // A yes for the whole call, as a test or a person on the site gives it.
    $context->markConfirmedByUser();
    $this->assertTrue($context->wasConfirmedByUser('mcp_structure_delete_content_type'));
    $context->leave();
    $this->assertFalse($context->wasConfirmedByUser());
  }

}
