<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;

/**
 * A refused grant says what to do next, in the words a model acts on.
 *
 * Found in the zero-to-one benchmark (2026-12-07, gpt-oss:20b, 2 of the 3
 * runs that missed a part): a model granted "create recipe content" before
 * it made the type, and was told "Did you mean: create content
 * translations, edit any basic block content?"; another asked for
 * "administer nodes", was refused, and was not told what to grant instead.
 * Neither came back to the role.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class PermissionHintsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'taxonomy', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_structure'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    Role::create(['id' => 'recipe_editor', 'label' => 'Recipe editor'])->save();
    // The first user is uid 1 and passes every permission check.
    $this->createUser();
    $this->setUpCurrentUser([], ['mcp_tools use structure', 'administer permissions']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Grants through the service the tool calls; returns the answer.
   */
  private function grant(array $permissions, string $role = 'recipe_editor'): array {
    return $this->container->get('mcp_tools_structure.role')->grantPermissions($role, $permissions);
  }

  /**
   * A permission of a type that is not there yet says to make the type.
   */
  public function testAPermissionOfATypeNotThereYetSaysToMakeIt(): void {
    $result = $this->grant(['create recipe content', 'edit any recipe content']);
    $this->assertFalse($result['success']);
    $this->assertStringContainsString("no content type 'recipe'", $result['error']);
    $this->assertStringContainsString('mcp_structure_create_content_type', $result['error']);
    $this->assertStringNotContainsString('Did you mean', $result['error'], 'It still offered names of other permissions.');

    $result = $this->grant(['create terms in cuisine']);
    $this->assertStringContainsString("no vocabulary 'cuisine'", $result['error']);

    // A name nearly right: the types there are.
    $result = $this->grant(['create pages content']);
    $this->assertStringContainsString("no content type 'pages' (there are: page)", $result['error']);

    // Words of a permission's name are no type: "any" is not a type.
    $result = $this->grant(['delete any content']);
    $this->assertStringNotContainsString("content type 'any'", $result['error']);

    // Of a type that is there, a wrong name still gets the closest names.
    $result = $this->grant(['creat page content']);
    $this->assertStringNotContainsString('no content type', $result['error']);
    $this->assertStringContainsString('Did you mean', $result['error']);

    NodeType::create(['type' => 'recipe', 'name' => 'Recipe'])->save();
    $this->container->get('user.permissions')->getPermissions();
    $this->assertTrue($this->grant(['create recipe content', 'edit any recipe content'])['success'], 'Granting failed once the type was there.');
  }

  /**
   * A refused permission for all content names the type's own instead.
   */
  public function testARefusedPermissionForAllContentNamesTheTypesOwn(): void {
    $result = $this->grant(['administer nodes']);
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('create page content', $result['error']);
    $this->assertStringContainsString('edit any page content', $result['error']);

    // For every logged-in user, not a permission refused there for all
    // (editing anyone's content).
    Role::create(['id' => 'authenticated', 'label' => 'Authenticated user'])->save();
    $result = $this->grant(['administer nodes'], 'authenticated');
    $this->assertStringContainsString('create page content', $result['error']);
    $this->assertStringNotContainsString('edit any page content', $result['error'], 'It suggested what is refused for every logged-in user.');

    // With no type yet, it says to make one first.
    NodeType::load('page')->delete();
    $result = $this->grant(['administer nodes']);
    $this->assertStringContainsString('create the type first', $result['error']);
  }

}
