<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * What the structure tools kept, counted and logged less than they did.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class StructureReviewKernelTest extends KernelTestBase {

  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'taxonomy', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_structure',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    $this->createUser();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
  }

  /**
   * A term by its name.
   */
  private function term(string $name): Term {
    $terms = $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->loadByProperties(['name' => $name]);
    return reset($terms);
  }

  /**
   * The audit lines that name an operation.
   */
  private function logged(string $operation): int {
    return (int) $this->container->get('database')->select('watchdog', 'w')
      ->condition('type', 'mcp_tools')
      ->condition('variables', '%' . $operation . '%', 'LIKE')
      ->countQuery()->execute()->fetchField();
  }

  /**
   * A setup keeps a term's description and weight, and logs each move.
   */
  public function testSetupTaxonomyKeepsWhatItWasGiven(): void {
    $result = $this->runTool('mcp_structure_setup_taxonomy', [
      'id' => 'topics',
      'label' => 'Topics',
      'terms' => [
        ['name' => 'News', 'description' => 'What is new', 'weight' => 5],
        ['name' => 'Local', 'parent' => 'News'],
      ],
    ])->getResult();
    $this->assertTrue($result->isSuccess(), (string) $result->getMessage());
    $this->assertSame('What is new', $this->term('News')->get('description')->value);
    $this->assertSame(5, (int) $this->term('News')->getWeight());
    $this->assertSame('News', $this->term('Local')->get('parent')->entity?->label());
    $this->assertGreaterThan(0, $this->logged('update_term'), 'The move under a parent left no audit line.');
  }

  /**
   * The list counts the content its user may see.
   */
  public function testTheTypeListCountsWhatTheUserMaySee(): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    Node::create(['type' => 'page', 'title' => 'Shown', 'status' => 1, 'uid' => 1])->save();
    Node::create(['type' => 'page', 'title' => 'Hidden', 'status' => 0, 'uid' => 1])->save();
    $this->config('mcp_tools.settings')->set('access.entity_access', TRUE)->save();
    $this->setUpCurrentUser([], ['access content']);
    $result = $this->container->get('mcp_tools_structure.content_type')->listContentTypes();
    $this->assertSame(1, $result['data']['types'][0]['content_count'], json_encode($result));
  }

  /**
   * The two tools that set a field's place on a display.
   *
   * @return array<string, array{0: string, 1: string}>
   *   The tool and the config a save of it writes.
   */
  public static function displayTools(): array {
    return [
      'display' => ['mcp_structure_set_field_display', 'core.entity_view_display.'],
      'widget' => ['mcp_structure_set_field_widget', 'core.entity_form_display.'],
    ];
  }

  /**
   * A save that fails leaves an audit line.
   */
  #[DataProvider('displayTools')]
  public function testAFailedDisplaySaveIsLogged(string $tool, string $config): void {
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'type' => 'string'])->save();
    FieldConfig::create(['field_name' => 'field_note', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'Note'])->save();
    $this->container->get('event_dispatcher')->addListener(ConfigEvents::SAVE, static function (ConfigCrudEvent $event) use ($config): void {
      if (str_starts_with($event->getConfig()->getName(), $config)) {
        throw new \RuntimeException('The disk is full.');
      }
    }, 1000);
    $result = $this->runTool($tool, ['bundle' => 'page', 'field_name' => 'field_note', 'weight' => 3])->getResult();
    $this->assertFalse($result->isSuccess(), (string) $result->getMessage());
    $this->assertGreaterThan(0, $this->logged($tool === 'mcp_structure_set_field_widget' ? 'set_field_widget' : 'set_field_display'), 'A failed save left no audit line.');
  }

}
