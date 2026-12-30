<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_translate\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;
use Drupal\views\Entity\View;

/**
 * The text in configuration gets a language version.
 *
 * The site name, a menu's title, a content type's label and a field's
 * label are configuration. A site in two languages shows them in two, and
 * no tool reached them (lead 2 of the second look, 2026-11-28). This is
 * what Drupal's Configuration Translation does: the text of one language
 * is kept beside the configuration, which itself does not change.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_translate')]
final class TranslateConfigKernelTest extends KernelTestBase {

  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language', 'content_translation', 'locale',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_translate',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('locale', ['locales_source', 'locales_target', 'locales_location', 'locale_file']);
    $this->installConfig(['system', 'language', 'locale', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('system.site')->set('name', 'My site')->set('slogan', 'Good things')->save();
  }

  /**
   * A session of a user who may translate configuration.
   */
  private function asTranslator(bool $withConfigTranslation = TRUE): void {
    if ($withConfigTranslation) {
      $this->enableModules(['config_translation']);
    }
    // The first user is uid 1 and passes every permission check.
    $this->createUser();
    $this->setUpCurrentUser([], $withConfigTranslation ? ['mcp_tools use translation', 'translate configuration'] : ['mcp_tools use translation']);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls a tool: whether it worked, what it said, and its data.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function call(string $id, array $input): array {
    $tool = $this->runTool($id, $input);
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * The French text of one configuration, beside the one stored.
   */
  private function french(string $name, string $key): mixed {
    return $this->container->get('language_manager')->getLanguageConfigOverride('fr', $name)->get($key);
  }

  /**
   * The site name is read, translated, and the translation taken back.
   */
  public function testTheSiteNameIsTranslated(): void {
    $this->asTranslator();
    [$ok, $said, $data] = $this->call('mcp_translate_get_config', ['name' => 'system.site', 'language' => 'fr']);
    $this->assertTrue($ok, $said);
    $this->assertSame('My site', $data['strings']['name']['source'] ?? NULL);
    $this->assertNull($data['strings']['name']['translation']);
    $this->assertArrayNotHasKey('mail', $data['strings'], 'An address is not text to translate.');

    [$ok, $said] = $this->call('mcp_translate_config', ['name' => 'system.site', 'language' => 'fr', 'values' => ['name' => 'Mon site', 'slogan' => 'De bonnes choses']]);
    $this->assertTrue($ok, $said);
    $this->assertSame('Mon site', $this->french('system.site', 'name'));
    $this->assertSame('My site', $this->container->get('config.factory')->getEditable('system.site')->get('name'), 'The configuration itself changed.');

    [, , $data] = $this->call('mcp_translate_get_config', ['name' => 'system.site', 'language' => 'fr']);
    $this->assertSame('Mon site', $data['strings']['name']['translation'] ?? NULL);

    // An empty text takes one translation back; the other stays.
    [$ok, $said] = $this->call('mcp_translate_config', ['name' => 'system.site', 'language' => 'fr', 'values' => ['slogan' => '']]);
    $this->assertTrue($ok, $said);
    $this->assertNull($this->french('system.site', 'slogan'));
    $this->assertSame('Mon site', $this->french('system.site', 'name'));
  }

  /**
   * What cannot work is refused, with the way on, and nothing is kept.
   */
  public function testWhatCannotWorkIsRefused(): void {
    $this->asTranslator();
    $base = ['name' => 'system.site', 'language' => 'fr'];

    [$ok, $said] = $this->call('mcp_translate_config', ['values' => ['mail' => 'x@example.com']] + $base);
    $this->assertFalse($ok, 'A key that is not text was "translated".');
    $this->assertStringContainsString('name', $said, 'The keys that can be translated were not named.');

    [$ok] = $this->call('mcp_translate_config', ['language' => 'de', 'values' => ['name' => 'Meine Seite']] + $base);
    $this->assertFalse($ok, 'A language the site does not have was taken.');

    [$ok] = $this->call('mcp_translate_config', ['language' => 'en', 'values' => ['name' => 'Mine']] + $base);
    $this->assertFalse($ok, 'The language the configuration is written in was "translated".');

    [$ok, $said] = $this->call('mcp_translate_config', ['name' => 'system.nope', 'values' => ['name' => 'x']] + $base);
    $this->assertFalse($ok);

    $this->assertNull($this->french('system.site', 'name'), 'A refused call kept a translation.');
  }

  /**
   * Drupal's own gate: the module, and its permission, to read and to write.
   *
   * Drupal shows these texts (account emails among them) only to whom may
   * translate them. The read had no gate (cloud review, 2026-11-28).
   */
  public function testTheModuleAndThePermissionDecide(): void {
    $this->asTranslator(FALSE);
    [$ok, $said] = $this->call('mcp_translate_config', ['name' => 'system.site', 'language' => 'fr', 'values' => ['name' => 'Mon site']]);
    $this->assertFalse($ok, 'Configuration was translated on a site without Configuration Translation.');
    $this->assertStringContainsString('config_translation', $said);
    [$ok, , $data] = $this->call('mcp_translate_get_config', ['name' => 'system.site', 'language' => 'fr']);
    $this->assertFalse($ok, 'The texts were read on a site without Configuration Translation.');
    $this->assertArrayNotHasKey('strings', $data);

    $this->enableModules(['config_translation']);
    $this->setUpCurrentUser([], ['mcp_tools use translation']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    [$ok, $said] = $this->call('mcp_translate_config', ['name' => 'system.site', 'language' => 'fr', 'values' => ['name' => 'Mon site']]);
    $this->assertFalse($ok, 'A user without "translate configuration" translated it: ' . $said);
    $this->assertNull($this->french('system.site', 'name'));
    [$ok, $said, $data] = $this->call('mcp_translate_get_config', ['name' => 'system.site', 'language' => 'fr']);
    $this->assertFalse($ok, 'A user without "translate configuration" read the texts.');
    $this->assertStringContainsString('translate configuration', $said);
    $this->assertArrayNotHasKey('strings', $data);
  }

  /**
   * A text in a format the user may not use is not theirs to translate.
   *
   * Drupal's form locks it. The tool kept the words alone, and Drupal gave
   * them out in the format of the original: a script in a view's header
   * (audit before 1.0.0).
   */
  public function testATextInAFormatIsHeldToTheFormat(): void {
    $this->enableModules(['views']);
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full HTML'])->save();
    View::create([
      'id' => 'list',
      'label' => 'List',
      'base_table' => 'node_field_data',
      'display' => [
        'default' => [
          'id' => 'default',
          'display_title' => 'Default',
          'display_plugin' => 'default',
          'position' => 0,
          'display_options' => [
            'header' => [
              'area' => [
                'id' => 'area',
                'table' => 'views',
                'field' => 'area',
                'plugin_id' => 'text',
                'content' => ['value' => '<p>Ours</p>', 'format' => 'full_html'],
              ],
            ],
          ],
        ],
      ],
    ])->save();
    $text = 'display.default.display_options.header.area.content';
    $this->asTranslator();
    [$ok, $said] = $this->call('mcp_translate_config', ['name' => 'views.view.list', 'language' => 'fr', 'values' => ["$text.value" => '<script>alert(1)</script>']]);
    $this->assertNull($this->french('views.view.list', "$text.value"), 'A text was written for a format its user may not use: ' . $said);
    $this->assertFalse($ok);
    $this->assertStringContainsString('full_html', $said);

    // The view's name has no format.
    [$ok, $said] = $this->call('mcp_translate_config', ['name' => 'views.view.list', 'language' => 'fr', 'values' => ['label' => 'Liste']]);
    $this->assertTrue($ok, $said);

    // With the format, the words are kept with it, as Drupal keeps them: a
    // later change of the original's format does not take them along.
    $this->setUpCurrentUser([], ['mcp_tools use translation', 'translate configuration', 'use text format full_html']);
    [$ok, $said] = $this->call('mcp_translate_config', ['name' => 'views.view.list', 'language' => 'fr', 'values' => ["$text.value" => '<p>À nous</p>']]);
    $this->assertTrue($ok, $said);
    $this->assertSame(['value' => '<p>À nous</p>', 'format' => 'full_html'], $this->french('views.view.list', $text));

    // Taken back, nothing of it stays.
    [$ok, $said] = $this->call('mcp_translate_config', ['name' => 'views.view.list', 'language' => 'fr', 'values' => ["$text.value" => '', 'label' => '']]);
    $this->assertTrue($ok, $said);
    $this->assertTrue($this->container->get('language_manager')->getLanguageConfigOverride('fr', 'views.view.list')->isNew());
  }

}
