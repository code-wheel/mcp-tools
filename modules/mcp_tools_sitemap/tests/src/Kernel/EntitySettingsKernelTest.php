<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_sitemap\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Entity settings keep what was not given, in every variant.
 *
 * A call with only changefreq turned indexing on and reset the priority,
 * only the first variant was written, and a bundle that does not exist
 * was "updated".
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_sitemap')]
final class EntitySettingsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'path_alias', 'simple_sitemap', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_sitemap'];

  /**
   * Two variants, one call with one setting.
   */
  public function testSettingsAreMergedIntoEveryVariant(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('simple_sitemap');
    $this->installSchema('simple_sitemap', ['simple_sitemap', 'simple_sitemap_entity_overrides']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'node', 'simple_sitemap', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $storage = $this->container->get('entity_type.manager')->getStorage('simple_sitemap');
    if (!$storage->load('second')) {
      $storage->create(['id' => 'second', 'label' => 'Second', 'type' => 'default_hreflang'])->save();
    }
    $service = $this->container->get('mcp_tools_sitemap.sitemap');

    $this->assertTrue($service->setEntitySettings('node', 'page', ['index' => FALSE, 'priority' => '0.9'])['success']);
    $this->assertTrue($service->setEntitySettings('node', 'page', ['changefreq' => 'weekly'])['success']);
    foreach (['default', 'second'] as $variant) {
      $config = $this->config("simple_sitemap.bundle_settings.$variant.node.page");
      $this->assertSame([FALSE, '0.9', 'weekly'], [$config->get('index'), $config->get('priority'), $config->get('changefreq')], "Variant $variant does not hold what was set.");
    }
    $this->assertFalse($service->setEntitySettings('node', 'no_such_type', ['index' => TRUE])['success'], 'A bundle that does not exist was updated.');
  }

  /**
   * A key the tools do not read is refused, and nothing is changed.
   *
   * setEntitySettings kept the four keys it knows and dropped the rest;
   * updateSettings ignored anything but global, enabled and label, and
   * unknown keys under global. Each said success.
   */
  public function testAKeyTheToolsDoNotReadIsRefused(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('simple_sitemap');
    $this->installSchema('simple_sitemap', ['simple_sitemap', 'simple_sitemap_entity_overrides']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'node', 'simple_sitemap', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_sitemap.sitemap');
    $before = $this->config('simple_sitemap.bundle_settings.default.node.page')->get('index');

    $result = $service->setEntitySettings('node', 'page', ['index' => !$before, 'prioirty' => '0.8']);
    $this->assertFalse($result['success'], 'A misspelled key was dropped with success.');
    $this->assertStringContainsString('not prioirty', $result['error']);
    $this->assertSame($before, $this->config('simple_sitemap.bundle_settings.default.node.page')->get('index'), 'The known key was set although the call was refused.');

    $maxLinks = $this->config('simple_sitemap.settings')->get('max_links');
    foreach ([['max_links' => 7], ['global' => ['max_link' => 7]]] as $settings) {
      $result = $service->updateSettings('default', $settings);
      $this->assertFalse($result['success'], json_encode($settings) . ' changed nothing and said success.');
    }
    $this->assertStringContainsString('global.max_link', $result['error']);
    $this->assertSame($maxLinks, $this->config('simple_sitemap.settings')->get('max_links'));
    $this->assertTrue($service->updateSettings('default', ['global' => ['max_links' => 7]])['success']);
    $this->assertSame(7, $this->config('simple_sitemap.settings')->get('max_links'));
  }

  /**
   * A global setting of the wrong kind is refused, as the form refuses it.
   *
   * The values went into Simple Sitemap's settings as they came: a word
   * where a number is read, and any text as the address every link of
   * the sitemap starts with.
   */
  public function testAGlobalSettingOfTheWrongKindIsRefused(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('simple_sitemap');
    $this->installSchema('simple_sitemap', ['simple_sitemap', 'simple_sitemap_entity_overrides']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'node', 'simple_sitemap', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_sitemap.sitemap');
    $before = $this->config('simple_sitemap.settings')->getRawData();

    $wrong = [
      ['max_links' => 'lots'],
      ['max_links' => -5],
      ['cron_generate' => 'sometimes'],
      ['cron_generate_interval' => [1]],
      ['base_url' => 'not an address'],
      ['base_url' => 'javascript:alert(1)'],
      // One wrong value: the right one beside it is not saved either.
      ['xsl' => FALSE, 'max_links' => 'lots'],
    ];
    foreach ($wrong as $global) {
      $result = $service->updateSettings('default', ['global' => $global]);
      $this->assertFalse($result['success'], 'Saved: ' . json_encode($global));
      $this->assertSame($before, $this->config('simple_sitemap.settings')->getRawData(), 'Changed by a refused call: ' . json_encode($global));
    }

    $result = $service->updateSettings('default', ['global' => ['max_links' => 500, 'base_url' => 'https://www.example.com/', 'xsl' => FALSE]]);
    $this->assertTrue($result['success'], json_encode($result));
    $config = $this->config('simple_sitemap.settings');
    $this->assertSame([500, 'https://www.example.com', FALSE], [$config->get('max_links'), $config->get('base_url'), $config->get('xsl')]);
    // No address: the site's own, as the form's empty field.
    $this->assertTrue($service->updateSettings('default', ['global' => ['base_url' => '']])['success']);
  }

  /**
   * The sitemap's writes ask "administer sitemap settings", as its pages.
   */
  public function testTheWritesAskDrupal(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('simple_sitemap');
    $this->installSchema('simple_sitemap', ['simple_sitemap', 'simple_sitemap_entity_overrides']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'node', 'simple_sitemap', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->createUser();
    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_sitemap.sitemap');
    $before = $this->config('simple_sitemap.settings')->getRawData();
    $bundleBefore = $this->config('simple_sitemap.bundle_settings.default.node.page')->getRawData();
    $calls = [
      'change the settings' => fn() => $service->updateSettings('default', ['global' => ['max_links' => 100]]),
      'change what a type puts in' => fn() => $service->setEntitySettings('node', 'page', ['index' => TRUE]),
      'generate the sitemap' => fn() => $service->regenerate(),
    ];
    foreach ($calls as $what => $call) {
      $result = $call();
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "A user without \"administer sitemap settings\" could $what: " . json_encode($result));
    }
    $this->assertSame($before, $this->config('simple_sitemap.settings')->getRawData());
    $this->assertSame($bundleBefore, $this->config('simple_sitemap.bundle_settings.default.node.page')->getRawData(), 'A refused call changed what a type puts in the sitemap.');
    $this->setCurrentUser($this->createUser(['access content', 'administer sitemap settings']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->assertTrue($service->updateSettings('default', ['global' => ['max_links' => 100]])['success']);
  }

  /**
   * "false" as text is no, and other text is refused: both were saved as yes.
   */
  public function testAYesOrNoGivenAsTextIsNotTakenAsYes(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('simple_sitemap');
    $this->installSchema('simple_sitemap', ['simple_sitemap', 'simple_sitemap_entity_overrides']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'node', 'simple_sitemap', 'mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_sitemap.sitemap');
    $this->assertTrue($service->setEntitySettings('node', 'page', ['index' => FALSE, 'include_images' => FALSE])['success']);
    foreach (['index', 'include_images'] as $key) {
      $saved = fn(): bool => (bool) $this->config('simple_sitemap.bundle_settings.default.node.page')->get($key);
      foreach (['off', 'hidden', '', NULL] as $given) {
        $result = $service->setEntitySettings('node', 'page', [$key => $given]);
        $this->assertFalse($saved(), "$key: " . json_encode($given) . ' was saved as yes.');
        $this->assertSame($given === 'off', $result['success'], "$key: " . json_encode([$given, $result]));
      }
      $this->assertTrue($service->setEntitySettings('node', 'page', [$key => 1])['success']);
      $this->assertTrue($saved());
      $this->assertTrue($service->setEntitySettings('node', 'page', [$key => 'false'])['success']);
      $this->assertFalse($saved(), "$key: \"false\" was saved as yes.");
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('simple_sitemap');
    $this->assertTrue($service->updateSettings('default', ['enabled' => FALSE])['success']);
    foreach (['false' => TRUE, 'hidden' => FALSE, '' => FALSE] as $given => $taken) {
      $result = $service->updateSettings('default', ['enabled' => $given]);
      $storage->resetCache();
      $this->assertFalse($storage->load('default')->status(), "enabled: \"$given\" turned the sitemap on.");
      $this->assertSame($taken, $result['success'], "enabled: \"$given\": " . json_encode($result));
    }
  }

}
