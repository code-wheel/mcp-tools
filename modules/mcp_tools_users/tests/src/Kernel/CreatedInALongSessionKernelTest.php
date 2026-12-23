<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_users\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * What a tool makes late in a long session is dated when it was made.
 *
 * Drupal dates a new entity by the request time, which a STDIO session
 * kept from its start: an account made an hour in was an hour old. Nodes,
 * media and terms were given the clock one service at a time; now each
 * call starts with the request time of now (McpToolCallContext::enter(),
 * found 2026-11-28).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_users')]
final class CreatedInALongSessionKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_users'];

  /**
   * An account made an hour into a session is not an hour old.
   */
  public function testAnAccountIsDatedWhenItWasMade(): void {
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools']);
    $began = time();
    $start = $began - 3600;
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write', 'admin'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);

    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_create_user');
    foreach (['username' => 'late_arrival', 'email' => 'late@example.com'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    // From here on the request time is the session's start, an hour ago.
    $this->container->get('request_stack')->getCurrentRequest()->server->set('REQUEST_TIME', $start);
    // Drupal 10's kernel tests give the clock no request: it reads this.
    $_SERVER['REQUEST_TIME'] = $start;
    $this->assertSame($start, (int) $this->container->get('datetime.time')->getRequestTime(), 'The test did not date the session back.');
    $tool->execute();
    $this->assertTrue($tool->getResult()->isSuccess(), (string) $tool->getResult()->getMessage());
    $this->assertGreaterThanOrEqual($began, (int) $this->container->get('datetime.time')->getRequestTime(), 'The call did not start with the request time of now.');

    $found = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => 'late_arrival']);
    $made = $found ? reset($found) : FALSE;
    $this->assertNotFalse($made);
    $this->assertGreaterThanOrEqual($began, (int) $made->getCreatedTime(), 'The account is dated at the session\'s start.');
    $this->assertGreaterThanOrEqual($began, (int) $made->getChangedTime());
  }

}
