<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A content type whose body field cannot be made is not left behind.
 *
 * The answer said the type was not created, and it was there: a second try
 * was told "already exists" (audit before 1.0.0).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class TypeWithoutItsBodyKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   *
   * Without text: no field type for a body.
   */
  protected static $modules = ['system', 'user', 'field', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_structure'];

  /**
   * All of it or none.
   */
  public function testTheTypeIsNotLeftWithoutItsBody(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'node', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write', 'admin'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $service = $this->container->get('mcp_tools_structure.content_type');
    $result = $service->createContentType('recipe', 'Recipe');
    $this->assertFalse($result['success'], json_encode($result));
    $this->assertNull(NodeType::load('recipe'), 'The answer said it was not made: ' . $result['error']);
    $this->assertTrue($service->createContentType('recipe', 'Recipe', ['create_body' => FALSE])['success']);
  }

}
