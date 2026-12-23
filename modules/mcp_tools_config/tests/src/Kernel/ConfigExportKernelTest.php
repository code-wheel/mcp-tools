<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_config\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Site\Settings;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;

/**
 * The export is what drush config:export writes.
 *
 * The raw active storage was copied: the site's config_exclude_modules
 * (and config_split, config_ignore) were not applied, and translations
 * (language collections) were never written.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_config')]
final class ConfigExportKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_config'];

  /**
   * An excluded module's config stays out of the sync directory.
   */
  public function testTheSitesExportRulesHold(): void {
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'dblog', 'mcp_tools']);
    $this->setSetting('config_exclude_modules', ['dblog']);
    // Not about who may: see ActsAsSiteAdminTrait.
    $this->actAsSiteAdmin();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->config('system.site')->set('name', 'Exported')->save();

    $result = $this->container->get('mcp_tools_config.config_management')->exportConfig();
    $this->assertTrue($result['success'], json_encode($result));
    $sync = $this->container->get('config.storage.sync');
    $this->assertSame('Exported', $sync->read('system.site')['name'] ?? NULL);
    $this->assertFalse($sync->exists('dblog.settings'), 'The config of an excluded module was exported.');
  }

  /**
   * A diff reads config by its name, inside the sync directory only.
   *
   * The sync storage reads "<directory>/<name>.yml", and a name with "../"
   * read any YAML file the web server could (audit of 1.0.0-beta43).
   */
  public function testADiffNameStaysInTheSyncDirectory(): void {
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'mcp_tools']);
    // Not about who may: see ActsAsSiteAdminTrait.
    $this->actAsSiteAdmin();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    // The sync directory as the site names it: the storage's own
    // getFilePath() is not on the wrapper Drupal 11.5 puts around it.
    $syncDir = (string) Settings::get('config_sync_directory');
    if (!is_dir($syncDir)) {
      mkdir($syncDir, 0775, TRUE);
    }
    file_put_contents(dirname($syncDir) . '/outside.yml', "token: not-for-you\n");
    $result = $this->container->get('mcp_tools_config.config_management')->getConfigDiff('../outside');
    $this->assertFalse($result['success'] ?? TRUE, 'A file outside the sync directory was read: ' . json_encode($result));
    $this->assertStringNotContainsString('not-for-you', json_encode($result));
  }

}
