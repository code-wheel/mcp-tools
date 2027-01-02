<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_cron\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;

/**
 * One item that fails does not hold up the items behind it.
 *
 * A failed item was put back at once, and the queue gave it out again as
 * the next item: the run tried the one bad item ten times, did none of the
 * good ones behind it, and said that every item failed. Drupal's cron
 * leaves a failed item claimed for its lease and goes on to the next.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_cron')]
final class QueueWithABadItemKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_cron', 'mcp_tools_queue_test'];

  /**
   * The good items behind a bad one are done in the same run.
   */
  public function testTheItemsBehindABadOneAreDone(): void {
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $queue = $this->container->get('queue')->get('mcp_tools_queue_test_poison');
    $queue->createQueue();
    foreach (['poison', 'one', 'two', 'three'] as $data) {
      $queue->createItem($data);
    }

    // Not about who may: see ActsAsSiteAdminTrait.
    $this->actAsSiteAdmin();
    $result = $this->container->get('mcp_tools_cron.cron_service')->runQueue('mcp_tools_queue_test_poison');
    $tried = $this->container->get('state')->get('mcp_tools_queue_test.tried', []);
    $this->assertSame(['poison', 'one', 'two', 'three'], $tried, 'The run did not try each item once: ' . json_encode($result));
    $this->assertSame([3, 1], [$result['processed'], $result['failed']], json_encode($result));
    $this->assertTrue($result['success']);
    // The bad item is still in the queue, for a later run.
    $this->assertSame(1, (int) $queue->numberOfItems());
    $this->assertSame(1, $result['remaining']);
    // And it is not left claimed: the next run gets it at once.
    $this->assertSame('poison', $queue->claimItem()->data ?? NULL, 'The failed item was left claimed for its lease.');
  }

  /**
   * A run where every item failed leaves a line in the audit log.
   */
  public function testARunWhereAllFailedIsLogged(): void {
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $queue = $this->container->get('queue')->get('mcp_tools_queue_test_poison');
    $queue->createQueue();
    $queue->createItem('poison');
    $this->actAsSiteAdmin();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);

    $call = $this->container->get('tool.runner')->run('mcp_cron_run_queue', ['queue' => 'mcp_tools_queue_test_poison']);
    $this->assertFalse($call->getResult()->isSuccess());
    $lines = implode("\n", $this->container->get('database')->select('watchdog', 'w')->fields('w', ['variables'])->condition('type', 'mcp_tools')->execute()->fetchCol());
    $this->assertStringContainsString('mcp_cron_run_queue', $lines, 'A run where everything failed left no audit line.');
  }

}
