<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Core\Session\UserSession;
use Symfony\Component\HttpFoundation\Request;
use Drupal\mcp_tools\Service\RateLimiter;

/**
 * Kernel tests for MCP Tools rate limiter integration.
 *
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
class RateLimiterKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mcp_tools',
    'tool',
    'user',
    'system',
    'update',
    'dblog',
  ];

  /**
   * The rate limiter service.
   *
   * @var \Drupal\mcp_tools\Service\RateLimiter
   */
  protected RateLimiter $rateLimiter;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['mcp_tools']);
    $this->rateLimiter = $this->container->get('mcp_tools.rate_limiter');
  }

  /**
   * Tests rate limiting is on for a new site (since 1.0.0-beta48).
   *
   * It was off by default until the strategy's B1 (2026-12-08): safe by
   * default, with setup's room for a site build.
   */
  public function testRateLimitingEnabledByDefault(): void {
    $status = $this->rateLimiter->getStatus();
    $this->assertTrue($status['enabled']);
    $this->assertSame(120, (int) $this->config('mcp_tools.settings')->get('rate_limiting.max_writes_per_minute'));
  }

  /**
   * The allowance: what the client may write now, in every window it counts.
   */
  public function testAllowance(): void {
    $this->config('mcp_tools.settings')->set('rate_limiting.enabled', FALSE)->save();
    $this->assertSame(PHP_INT_MAX, $this->rateLimiter->allowance(), 'Limits off still capped a part.');

    $this->config('mcp_tools.settings')
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 10)
      ->set('rate_limiting.max_writes_per_hour', 100)
      ->set('rate_limiting.max_deletes_per_hour', 4)
      ->save();
    $this->assertSame(10, $this->rateLimiter->allowance());
    $this->assertSame(4, $this->rateLimiter->allowance('delete'), 'A delete is capped by the delete limit too.');
    $this->assertTrue($this->rateLimiter->checkLimit('write', 7)['allowed']);
    $this->assertSame(3, $this->rateLimiter->allowance());
    $this->assertSame(3, $this->rateLimiter->allowance('delete'), 'A delete is capped by the writes left in the minute too.');
    $this->assertTrue($this->rateLimiter->checkLimit('write', 3)['allowed']);
    $this->assertSame(0, $this->rateLimiter->allowance());
    $this->assertFalse($this->rateLimiter->checkLimit('write', 1)['allowed']);
  }

  /**
   * Tests rate limiting can be enabled via config.
   */
  public function testEnableRateLimiting(): void {
    $config = $this->config('mcp_tools.settings');
    $config->set('rate_limiting.enabled', TRUE)->save();

    // Recreate the rate limiter to pick up new config.
    $this->rateLimiter = new RateLimiter(
      $this->container->get('config.factory'),
      $this->container->get('state'),
      $this->container->get('request_stack')
    );

    $status = $this->rateLimiter->getStatus();
    $this->assertTrue($status['enabled']);
  }

  /**
   * Tests rate limit enforcement when enabled.
   */
  public function testRateLimitEnforcement(): void {
    $config = $this->config('mcp_tools.settings');
    $config->set('rate_limiting.enabled', TRUE);
    $config->set('rate_limiting.max_writes_per_minute', 2);
    $config->save();

    $this->rateLimiter = new RateLimiter(
      $this->container->get('config.factory'),
      $this->container->get('state'),
      $this->container->get('request_stack')
    );

    // First two should succeed.
    $result1 = $this->rateLimiter->checkLimit('write');
    $this->assertTrue($result1['allowed']);

    $result2 = $this->rateLimiter->checkLimit('write');
    $this->assertTrue($result2['allowed']);

    // Third should be blocked.
    $result3 = $this->rateLimiter->checkLimit('write');
    $this->assertFalse($result3['allowed']);
    $this->assertArrayHasKey('retry_after', $result3);
  }

  /**
   * Tests status includes correct limits from config.
   */
  public function testStatusReflectsConfiguredLimits(): void {
    $config = $this->config('mcp_tools.settings');
    $config->set('rate_limiting.enabled', TRUE);
    $config->set('rate_limiting.max_writes_per_minute', 25);
    $config->set('rate_limiting.max_writes_per_hour', 400);
    $config->set('rate_limiting.max_deletes_per_hour', 40);
    $config->save();

    $this->rateLimiter = new RateLimiter(
      $this->container->get('config.factory'),
      $this->container->get('state'),
      $this->container->get('request_stack')
    );

    $status = $this->rateLimiter->getStatus();

    $this->assertEquals(25, $status['limits']['writes_per_minute']);
    $this->assertEquals(400, $status['limits']['writes_per_hour']);
    $this->assertEquals(40, $status['limits']['deletes_per_hour']);
  }

  /**
   * Tests reset limits clears state.
   */
  public function testResetLimits(): void {
    $config = $this->config('mcp_tools.settings');
    $config->set('rate_limiting.enabled', TRUE);
    $config->set('rate_limiting.max_writes_per_minute', 1);
    $config->save();

    $this->rateLimiter = new RateLimiter(
      $this->container->get('config.factory'),
      $this->container->get('state'),
      $this->container->get('request_stack')
    );

    // Use up the limit.
    $this->rateLimiter->checkLimit('write');
    $result = $this->rateLimiter->checkLimit('write');
    $this->assertFalse($result['allowed']);

    // Reset.
    $this->rateLimiter->resetLimits();

    // Should work again.
    $result = $this->rateLimiter->checkLimit('write');
    $this->assertTrue($result['allowed']);
  }

  /**
   * Tests delete operations have separate limits.
   */
  public function testDeleteSeparateLimits(): void {
    $config = $this->config('mcp_tools.settings');
    $config->set('rate_limiting.enabled', TRUE);
    $config->set('rate_limiting.max_writes_per_minute', 100);
    $config->set('rate_limiting.max_writes_per_hour', 100);
    $config->set('rate_limiting.max_deletes_per_hour', 1);
    $config->save();

    $this->rateLimiter = new RateLimiter(
      $this->container->get('config.factory'),
      $this->container->get('state'),
      $this->container->get('request_stack')
    );

    // Write should work.
    $result = $this->rateLimiter->checkLimit('write');
    $this->assertTrue($result['allowed']);

    // First delete should work.
    $result = $this->rateLimiter->checkLimit('delete');
    $this->assertTrue($result['allowed']);

    // Second delete should be blocked.
    $result = $this->rateLimiter->checkLimit('delete');
    $this->assertFalse($result['allowed']);

    // But write should still work.
    $result = $this->rateLimiter->checkLimit('write');
    $this->assertTrue($result['allowed']);
  }

  /**
   * Tests structure changes have separate limits.
   */
  public function testStructureSeparateLimits(): void {
    $config = $this->config('mcp_tools.settings');
    $config->set('rate_limiting.enabled', TRUE);
    $config->set('rate_limiting.max_writes_per_minute', 100);
    $config->set('rate_limiting.max_writes_per_hour', 100);
    $config->set('rate_limiting.max_structure_changes_per_hour', 1);
    $config->save();

    $this->rateLimiter = new RateLimiter(
      $this->container->get('config.factory'),
      $this->container->get('state'),
      $this->container->get('request_stack')
    );

    // First structure change should work.
    $result = $this->rateLimiter->checkLimit('structure');
    $this->assertTrue($result['allowed']);

    // Second should be blocked.
    $result = $this->rateLimiter->checkLimit('structure');
    $this->assertFalse($result['allowed']);
    $this->assertStringContainsString('structure', $result['error']);
  }

  /**
   * Tests read operation limits can be configured and enforced.
   */
  public function testReadLimitEnforcement(): void {
    $config = $this->config('mcp_tools.settings');
    $config->set('rate_limits.content_search.max_per_minute', 1)->save();

    $this->rateLimiter = new RateLimiter(
      $this->container->get('config.factory'),
      $this->container->get('state'),
      $this->container->get('request_stack')
    );

    $result1 = $this->rateLimiter->checkReadLimit('content_search');
    $this->assertTrue($result1['allowed']);

    $result2 = $this->rateLimiter->checkReadLimit('content_search');
    $this->assertFalse($result2['allowed']);
    $this->assertArrayHasKey('retry_after', $result2);
  }

  /**
   * A signed-in user without a client id is counted by account, not address.
   *
   * Counted by IP alone, as through MCP Server or the AI bridge, a new
   * address was a fresh limit, and two people behind one address shared one.
   */
  public function testASignedInUserIsCountedByAccount(): void {
    $this->config('mcp_tools.settings')
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 1)
      ->save();
    $limiter = $this->limiter(FALSE);
    $write = function (int $uid, string $ip, string $client = '') use ($limiter): bool {
      $this->container->get('current_user')->setAccount(new UserSession(['uid' => $uid]));
      $request = Request::create('/', 'POST', [], [], [], ['REMOTE_ADDR' => $ip]);
      if ($client !== '') {
        $request->attributes->set('mcp_tools.client_id', $client);
      }
      $this->container->get('request_stack')->push($request);
      $allowed = $limiter->checkLimit('write')['allowed'];
      $this->container->get('request_stack')->pop();
      return $allowed;
    };

    $this->assertTrue($write(5, '192.0.2.1'));
    $this->assertFalse($write(5, '192.0.2.2'), 'A new address was a fresh limit.');
    $this->assertTrue($write(6, '192.0.2.1'), 'Two users behind one address shared a limit.');
    // The server's client id still comes first.
    $this->assertTrue($write(5, '192.0.2.1', 'key-a'));
    // Anonymous stays by address.
    $this->assertTrue($write(0, '192.0.2.1'));
    $this->assertFalse($write(0, '192.0.2.1'));
    $this->assertTrue($write(0, '192.0.2.2'));
  }

  /**
   * On the command line one reset is for every user, as Drush runs as none.
   *
   * Drush gives each command a request, so a STDIO server had one too. Was
   * it counted by account, "drush mcp:reset-limits" said it had reset the
   * limits and had not.
   */
  public function testAResetOnTheCommandLineReachesTheServer(): void {
    $this->config('mcp_tools.settings')
      ->set('rate_limiting.enabled', TRUE)
      ->set('rate_limiting.max_writes_per_minute', 1)
      ->save();
    $this->container->get('request_stack')->push(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1']));
    $limiter = $this->container->get('mcp_tools.rate_limiter');
    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 5]));
    $this->assertTrue($limiter->checkLimit('write')['allowed']);
    $this->assertFalse($limiter->checkLimit('write')['allowed']);

    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 0]));
    $limiter->resetLimits();
    $this->container->get('current_user')->setAccount(new UserSession(['uid' => 5]));
    $allowed = $limiter->checkLimit('write')['allowed'];
    $this->container->get('request_stack')->pop();
    $this->assertTrue($allowed, 'The reset did not reach the server of another user.');
  }

  /**
   * The limiter, as on the command line or as behind a web server.
   */
  private function limiter(bool $commandLine): RateLimiter {
    return new class(
      $commandLine,
      $this->container->get('config.factory'),
      $this->container->get('state'),
      $this->container->get('request_stack'),
      $this->container->get('private_key'),
      $this->container->get('lock'),
      $this->container->get('keyvalue'),
      $this->container->get('current_user'),
    ) extends RateLimiter {

      public function __construct(private readonly bool $asCommandLine, mixed ...$services) {
        parent::__construct(...$services);
      }

      /**
       * {@inheritdoc}
       */
      protected function onCommandLine(): bool {
        return $this->asCommandLine;
      }

    };
  }

}
