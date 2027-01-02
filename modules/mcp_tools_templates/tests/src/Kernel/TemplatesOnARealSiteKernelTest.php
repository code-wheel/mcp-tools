<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_templates\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;

/**
 * The site templates, applied to a real site.
 *
 * The module's unit tests run the service against mocks: they hold what it
 * asks of Drupal, not what Drupal then makes. Here each built-in template
 * is applied, and what its own definition names is looked for on the site.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_templates')]
final class TemplatesOnARealSiteKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'taxonomy', 'file', 'image', 'media', 'views', 'link',
    'datetime', 'options', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_templates',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term', 'file', 'media'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'media', 'views', 'mcp_tools']);
    // Drupal 11.5 moved the body's field type to a module of its own.
    if ($this->container->get('extension.list.module')->exists('text_with_summary')) {
      $this->enableModules(['text_with_summary']);
    }
    $this->createUser();
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.config_only_mode', FALSE)
      ->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * The built-in templates.
   *
   * @return array<string, array{0: string}>
   *   The template IDs.
   */
  public static function templates(): array {
    return ['blog' => ['blog'], 'portfolio' => ['portfolio'], 'business' => ['business'], 'documentation' => ['documentation']];
  }

  /**
   * What a template names is on the site after it was applied.
   */
  #[DataProvider('templates')]
  public function testATemplateMakesWhatItNames(string $id): void {
    $service = $this->container->get('mcp_tools_templates.template');
    $template = $service->getTemplate($id);
    $this->assertTrue($template['success'], json_encode($template));
    $components = $template['data']['components'];

    $result = $service->applyTemplate($id);
    // Webforms need the Webform module, which this site does not have: the
    // one kind that may fail here, and it has to say so.
    $errors = array_filter($result['data']['errors'] ?? [], static fn(array $e): bool => $e['type'] !== 'webform');
    $this->assertSame([], array_values($errors), "The template $id was applied with errors: " . json_encode($result['data']['errors'] ?? $result));
    if (!empty($components['webforms'])) {
      $this->assertStringContainsString('Webform', json_encode($result['data']['errors']));
    }
    else {
      $this->assertTrue($result['success'], json_encode($result));
    }

    foreach ($components['vocabularies'] ?? [] as $vid => $vocabulary) {
      $this->assertNotNull(Vocabulary::load($vid), "$id: no vocabulary $vid.");
    }
    foreach ($components['content_types'] ?? [] as $type => $definition) {
      $this->assertNotNull(NodeType::load($type), "$id: no content type $type.");
      foreach ($definition['fields'] ?? [] as $name => $field) {
        $config = FieldConfig::loadByName('node', $type, $name);
        $this->assertNotNull($config, "$id: the content type $type has no field $name.");
        $this->assertSame($field['type'], FieldStorageConfig::loadByName('node', $name)->getType(), "$id: $type.$name is of another type than the template says.");
        if (!empty($field['target'])) {
          [$targetType, $bundle] = explode(':', $field['target']) + [1 => NULL];
          $this->assertSame($targetType, $config->getSetting('target_type') ?? FieldStorageConfig::loadByName('node', $name)->getSetting('target_type'));
          if ($bundle !== NULL) {
            $this->assertSame([$bundle => $bundle], $config->getSetting('handler_settings')['target_bundles'] ?? NULL, "$id: $type.$name does not point at $bundle.");
          }
        }
      }
    }
    foreach ($components['media_types'] ?? [] as $type => $definition) {
      $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('media_type')->load($type), "$id: no media type $type.");
    }
    foreach ($components['views'] ?? [] as $view => $definition) {
      $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('view')->load($view), "$id: no view $view.");
    }
    // A role has the permissions the template gives it, where the site has
    // them: those of the content types this very template makes among them.
    $known = array_keys($this->container->get('user.permissions')->getPermissions());
    foreach ($components['roles'] ?? [] as $rid => $definition) {
      $role = Role::load($rid);
      $this->assertNotNull($role, "$id: no role $rid.");
      foreach (array_intersect($definition['permissions'] ?? [], $known) as $permission) {
        $this->assertTrue($role->hasPermission($permission), "$id: the role $rid was made without '$permission', which the site has.");
      }
    }

    // Applied again: everything is there, nothing is made twice, no error.
    $again = $service->applyTemplate($id);
    $this->assertSame([], $again['data']['created'], "$id: a second apply made things again.");
    $errors = array_filter($again['data']['errors'] ?? [], static fn(array $e): bool => $e['type'] !== 'webform');
    $this->assertSame([], array_values($errors));
  }

  /**
   * The preview says what an apply then makes.
   */
  #[DataProvider('templates')]
  public function testThePreviewIsWhatHappens(string $id): void {
    $service = $this->container->get('mcp_tools_templates.template');
    $preview = $service->previewTemplate($id);
    $this->assertTrue($preview['success'], json_encode($preview));
    $said = array_map(static fn(array $item): string => $item['type'] . ':' . $item['id'], $preview['data']['will_create']);
    $made = array_map(static fn(array $item): string => $item['type'] . ':' . $item['id'], $service->applyTemplate($id)['data']['created']);
    sort($said);
    sort($made);
    // Webforms cannot be made here, and the preview may not know that.
    $said = array_values(array_filter($said, static fn(string $s): bool => !str_starts_with($s, 'webform:')));
    $this->assertSame($said, $made, "$id: the preview and the apply do not agree.");
  }

  /**
   * A content type that could not get all its fields is not left half made.
   *
   * A field type the site lacks (its module is off) stops the type's
   * fields. The type stayed, with the fields made before it, the apply said
   * "run it again", and the second apply skipped the type as there.
   */
  public function testATypeIsNotLeftHalfMade(): void {
    $this->container->get('module_installer')->uninstall(['link']);
    // A new container: the scopes of the session are set again.
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $service = $this->container->get('mcp_tools_templates.template');
    $needsLink = NULL;
    foreach (array_keys(self::templates()) as $id) {
      foreach ($service->getTemplate($id)['data']['components']['content_types'] ?? [] as $type => $definition) {
        if (in_array('link', array_column($definition['fields'] ?? [], 'type'), TRUE)) {
          $needsLink = [$id, $type, array_keys($definition['fields'])];
          break 2;
        }
      }
    }
    $this->assertNotNull($needsLink, 'No template has a link field: this test no longer shows what it is for.');
    [$id, $type, $fields] = $needsLink;

    $first = $service->applyTemplate($id, ['components' => ['content_types']]);
    $this->assertFalse($first['success'], 'A content type with a field type the site lacks was made with no word.');
    $this->assertStringContainsString($type, json_encode($first['data']['errors'] ?? NULL), json_encode($first));
    $this->assertNull(NodeType::load($type), "The content type $type was left half made: a second apply skips it, and its fields never come.");

    // With the module back, a second apply makes it whole.
    $this->container->get('module_installer')->install(['link']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $second = $this->container->get('mcp_tools_templates.template')->applyTemplate($id, ['components' => ['content_types']]);
    $this->assertTrue($second['success'], json_encode($second));
    foreach ($fields as $name) {
      $this->assertNotNull(FieldConfig::loadByName('node', $type, $name), "After the second apply $type has no field $name.");
    }
  }

  /**
   * Without the admin scope nothing is made.
   */
  public function testTheAdminScope(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $result = $this->container->get('mcp_tools_templates.template')->applyTemplate('blog');
    $this->assertFalse($result['success']);
    $this->assertSame([], NodeType::loadMultiple());
    $this->assertSame([], Vocabulary::loadMultiple());
  }

  /**
   * A field that is there and is of another kind is not taken for ours.
   *
   * It was used whatever it was, and the answer said the template's own
   * field was made (audit before 1.0.0).
   */
  public function testAFieldOfAnotherKindIsNotTaken(): void {
    FieldStorageConfig::create(['field_name' => 'field_topic', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldStorageConfig::create(['field_name' => 'field_who', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'user']])->save();
    FieldStorageConfig::create(['field_name' => 'field_text', 'entity_type' => 'node', 'type' => 'string'])->save();
    $factory = $this->container->get('mcp_tools_templates.component_factory');
    $topic = ['type' => 'entity_reference', 'label' => 'Topic', 'target' => 'taxonomy_term:tags'];
    foreach (['field_topic' => $topic, 'field_who' => $topic] as $name => $field) {
      $result = $factory->createContentTypes(['story' => ['label' => 'Story', 'fields' => [$name => $field]]], TRUE);
      $this->assertSame([], $result['created'], "$name was taken as it was.");
      $this->assertStringContainsString($name, $result['errors'][0]['error'] ?? '');
      $this->assertNull(NodeType::load('story'));
    }
    // One of the same kind is shared, as before.
    $result = $factory->createContentTypes(['story' => ['label' => 'Story', 'fields' => ['field_text' => ['type' => 'string', 'label' => 'Text']]]], TRUE);
    $this->assertSame([], $result['errors']);
    $this->assertCount(1, $result['created']);
  }

  /**
   * An export shows what the account could see on the site itself.
   *
   * Content types and vocabularies went into the template of an account that
   * may open neither list.
   */
  public function testAnExportAsksDrupalsPermissions(): void {
    // Field UI defines "administer node fields".
    $this->enableModules(['field_ui']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $service = $this->container->get('mcp_tools_templates.template');

    $this->setUpCurrentUser([], []);
    foreach ([[['news'], []], [[], ['tags']]] as [$types, $vocabularies]) {
      $result = $service->exportAsTemplate('mine', $types, $vocabularies, []);
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, json_encode($result));
    }

    $this->setUpCurrentUser([], ['administer content types', 'administer node fields', 'administer taxonomy']);
    $result = $service->exportAsTemplate('mine', ['news'], ['tags'], []);
    $this->assertTrue($result['success'], json_encode($result));
  }

}
