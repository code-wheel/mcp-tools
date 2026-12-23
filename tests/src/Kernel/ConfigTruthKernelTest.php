<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\StorageInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * What the config tools say is what the site uses.
 *
 * The status said "no changes", with success, when the comparison with the
 * sync directory failed. A config value that settings.php sets was not
 * said: the stored value came back as if the site used it.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class ConfigTruthKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
  }

  /**
   * Runs a tool: whether it worked, what it said, and its data.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function call(string $id, array $input = []): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach ($input as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * A comparison that failed is a failure, not "no changes".
   */
  public function testAFailedComparisonIsNotNoChanges(): void {
    $sync = $this->createStub(StorageInterface::class);
    $sync->method('listAll')->willThrowException(new \RuntimeException('The sync directory cannot be read.'));
    $sync->method('getAllCollectionNames')->willReturn([]);
    $sync->method('createCollection')->willReturnSelf();
    $sync->method('getCollectionName')->willReturn(StorageInterface::DEFAULT_COLLECTION);
    $this->container->set('config.storage.sync', $sync);

    [$ok, $message, $data] = $this->call('mcp_tools_get_config_status');
    $this->assertFalse($ok, 'A failed comparison read as success: ' . json_encode($data));
    $this->assertStringContainsString('cannot be read', $message);
  }

  /**
   * A key settings.php sets is named, and its value is not given.
   */
  public function testAnOverrideIsSaid(): void {
    $GLOBALS['config']['system.site']['name'] = 'Set in settings.php';
    $this->container->get('config.factory')->reset('system.site');

    [$ok, $message, $data] = $this->call('mcp_tools_get_config', ['name' => 'system.site']);
    $this->assertTrue($ok, $message);
    $this->assertSame(['name'], $data['overridden'] ?? NULL, 'An overridden key was not said: ' . json_encode($data));
    $this->assertStringContainsString('settings.php', $message);
    // The stored value is what the tool gives; the override may hold a
    // secret, so its value is not given.
    $this->assertStringNotContainsString('Set in settings.php', json_encode($data) . $message);

    [$ok, $message, $data] = $this->call('mcp_tools_get_config', ['name' => 'system.performance']);
    $this->assertTrue($ok, $message);
    $this->assertEmpty($data['overridden'] ?? NULL, json_encode($data['overridden'] ?? NULL));
  }

}
