<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\mcp_tools\Service\McpToolCallContext;
use Drupal\Tests\UnitTestCase;

#[CoversClass(McpToolCallContext::class)]
#[Group('mcp_tools')]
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

  /**
   * A call let in at the door with a person's approval: its tool takes it.
   *
   * By the tool and its arguments, however they were sent (the caller's
   * arguments at the door, the inputs as Tool API set them on the tool),
   * once, from the fiber the MCP SDK runs the tool in, and gone with the
   * outermost call.
   */
  public function testACallLetInWithAnApprovalIsTakenOnce(): void {
    $context = new McpToolCallContext();
    $context->enter();
    $context->admitApproved('mcp_structure_delete_content_type', ['id' => 'article', 'b' => ['y' => 2, 'x' => 1]], 7);
    $this->assertNull($context->takeAdmitted('mcp_structure_delete_content_type', ['id' => 'page']));
    $this->assertNull($context->takeAdmitted('mcp_structure_delete_field', ['id' => 'article', 'b' => ['x' => 1, 'y' => 2]]));
    $taken = (new \Fiber(static fn() => $context->takeAdmitted('mcp_structure_delete_content_type', ['force' => NULL, 'b' => ['x' => 1, 'y' => 2], 'id' => 'article'])));
    $taken->start();
    $this->assertSame(7, $taken->getReturn(), 'The tool, in its own fiber, did not find the approval it was let in with.');
    $this->assertNull($context->takeAdmitted('mcp_structure_delete_content_type', ['id' => 'article', 'b' => ['x' => 1, 'y' => 2]]), 'One approval let in two calls.');
    // Not taken: gone with the call. Nor is it a yes for anything else.
    $context->admitApproved('mcp_structure_delete_role', ['id' => 'builder'], 8);
    $this->assertFalse($context->wasConfirmedByUser('mcp_structure_delete_role'));
    $context->leave();
    $this->assertNull($context->takeAdmitted('mcp_structure_delete_role', ['id' => 'builder']));
  }

  /**
   * MCP Server's door holds what it let in until its POST ends.
   *
   * It is no call: each tool of the POST is a call of its own, and takes
   * its approval there.
   */
  public function testTheDoorHoldsWhatItLetIn(): void {
    $context = new McpToolCallContext();
    $context->openDoor();
    $this->assertFalse($context->isActive(), 'The door made a call of the POST.');
    $context->admitApproved('a', ['id' => 1], 1);
    $context->admitApproved('b', ['id' => 2], 2);
    $context->enter();
    $this->assertSame(1, $context->takeAdmitted('a', ['id' => 1]));
    $context->leave();
    $this->assertSame(2, $context->takeAdmitted('b', ['id' => 2]), 'The first tool of the POST took away the second one\'s approval.');
    $context->admitApproved('c', ['id' => 3], 3);
    $context->closeDoor();
    $this->assertNull($context->takeAdmitted('c', ['id' => 3]), 'What the door let in outlived its POST.');
  }

  /**
   * A call that runs on an approval says so, until it ends.
   */
  public function testACallOnAnApprovalSaysSo(): void {
    $context = new McpToolCallContext();
    $context->enter();
    $context->markApproved('t', 9);
    $this->assertSame(9, $context->approvalRequest());
    $this->assertTrue($context->wasConfirmedByUser('t'));
    $context->leave();
    $this->assertNull($context->approvalRequest());
  }

  /**
   * Arguments that cannot be told apart safely match nothing.
   */
  public function testArgumentsThatCannotBeToldApart(): void {
    $context = new McpToolCallContext();
    $context->admitApproved('t', ['o' => new \stdClass()], 1);
    $this->assertNull($context->takeAdmitted('t', ['o' => new \stdClass()]));
    $context->admitApproved('t', ['n' => INF], 2);
    $this->assertNull($context->takeAdmitted('t', ['n' => 0]));
    $this->assertNull($context->takeAdmitted('t', ['n' => INF]));
    // A map with the keys 1 and 0 is not the list of its values.
    $context->admitApproved('t', ['l' => [1 => 'a', 0 => 'b']], 3);
    $this->assertNull($context->takeAdmitted('t', ['l' => ['b', 'a']]), 'A map matched a list.');
    $this->assertSame(3, $context->takeAdmitted('t', ['l' => [1 => 'a', 0 => 'b']]));
  }

  /**
   * An entity is not compared, and a noted approval is no yes.
   */
  public function testAnEntityIsNotComparedAndANoteIsNoYes(): void {
    $context = new McpToolCallContext();
    $entity = $this->createStub(EntityInterface::class);
    $context->admitApproved('t', ['e' => $entity], 4);
    $this->assertNull($context->takeAdmitted('t', ['e' => $entity]));
    $context->enter();
    $context->noteApproval(5);
    $this->assertSame(5, $context->approvalRequest());
    $this->assertFalse($context->wasConfirmedByUser('t'), 'Noting an approval said yes to the whole tool.');
    $context->leave();
  }

  /**
   * A container rebuilt inside a call does not cut it off from its yes.
   *
   * A tool that enables a module or clears all caches rebuilds the
   * container inside the call, and the new container makes a new instance
   * of this service. The STDIO server's handler kept the old one: a yes or
   * an approval it noted there was missing from the one the tool asked,
   * and the approval queue opened a second request for a call a person had
   * approved (1.0.0-beta49's sweep).
   */
  public function testANewInstanceInsideACallJoinsIt(): void {
    $before = new McpToolCallContext();
    $before->enter();
    $before->markConfirmedByUser('mcp_config_enable_module');
    $before->admitApproved('mcp_config_enable_module', ['module' => 'telephone'], 7);
    $id = $before->getCorrelationId();

    // The container is rebuilt.
    $after = new McpToolCallContext();
    $this->assertTrue($after->isActive());
    $this->assertSame($id, $after->getCorrelationId());
    $this->assertTrue($after->wasConfirmedByUser('mcp_config_enable_module'));
    $this->assertSame(7, $after->takeAdmitted('mcp_config_enable_module', ['module' => 'telephone']));

    // Its own container's copies are emptied when it first enters the call,
    // once: the outermost enter() reached only the old container's.
    $config = $this->createMock(ConfigFactoryInterface::class);
    $config->expects($this->once())->method('reset');
    $rebuilt = new McpToolCallContext(NULL, $config);
    $rebuilt->enter();
    $rebuilt->enter();
    $rebuilt->leave();
    $rebuilt->leave();

    $before->leave();
    $this->assertFalse($after->isActive());

    // One made with no call running keeps nothing of the last.
    $later = new McpToolCallContext();
    $this->assertNull($later->getCorrelationId());
    $this->assertFalse($later->wasConfirmedByUser('mcp_config_enable_module'));
  }

}
