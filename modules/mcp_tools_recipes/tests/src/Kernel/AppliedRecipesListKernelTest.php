<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_recipes\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;

/**
 * The applied recipes go out as a list, as the tool's output schema says.
 *
 * The site keeps them keyed by name. Up to 1.0.0-beta36 the tool sent that
 * map as it was: a JSON object, which the JS and Python SDKs refuse as not
 * matching the schema, once a single recipe had been applied.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_recipes')]
final class AppliedRecipesListKernelTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'update', 'tool', 'mcp_tools', 'mcp_tools_recipes'];

  /**
   * Two applied recipes come back as a list of two, in JSON too.
   */
  public function testAppliedRecipesAreAList(): void {
    $service = $this->container->get('mcp_tools_recipes.recipes');
    $this->assertSame([], $service->getAppliedRecipes()['data']['recipes']);

    $this->container->get('state')->set('mcp_tools_recipes.applied', [
      'first' => ['name' => 'first', 'path' => '/recipes/first', 'applied_at' => '2026-12-01T10:00:00+00:00', 'applied_by' => 'admin'],
      'second' => ['name' => 'second', 'path' => '/recipes/second', 'applied_at' => '2026-12-01T11:00:00+00:00', 'applied_by' => 'admin'],
    ]);

    $data = $service->getAppliedRecipes()['data'];
    $this->assertTrue(array_is_list($data['recipes']), 'The applied recipes are a map, which JSON sends as an object.');
    $this->assertSame(['first', 'second'], array_column($data['recipes'], 'name'));
    $this->assertSame(2, $data['count']);
    $this->assertStringStartsWith('[', (string) json_encode($data['recipes']));
  }

}
