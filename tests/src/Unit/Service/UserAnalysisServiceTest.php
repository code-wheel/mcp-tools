<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit\Service;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\mcp_tools\Service\UserAnalysisService;
use Drupal\Tests\UnitTestCase;
use Drupal\user\PermissionHandlerInterface;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;

#[CoversClass(UserAnalysisService::class)]
#[Group('mcp_tools')]
final class UserAnalysisServiceTest extends UnitTestCase {

  public function testGetPermissionsGroupsByProvider(): void {
    $permissionHandler = $this->createStub(PermissionHandlerInterface::class);
    $permissionHandler->method('getPermissions')->willReturn([
      'foo permission' => ['provider' => 'foo', 'title' => 'Foo'],
      'bar permission' => ['provider' => 'bar', 'title' => 'Bar', 'restrict access' => TRUE],
      'unknown provider' => ['title' => 'Unknown'],
    ]);

    $service = new UserAnalysisService(
      $this->createStub(EntityTypeManagerInterface::class),
      $permissionHandler,
      $this->createStub(AccountProxyInterface::class),
    );

    $result = $service->getPermissions();
    $this->assertSame(3, $result['total_permissions']);
    $this->assertSame(3, $result['providers']);
    $this->assertArrayHasKey('bar', $result['by_provider']);
    $this->assertTrue($result['by_provider']['bar'][0]['restrict_access']);
  }

  /**
   * A permission says what it is once, in plain text, and can be asked for.
   *
   * On a site with 61 modules the list was 43,302 characters, a third of a
   * small model's context, from one call. Markup, empty descriptions and a
   * false restrict_access on nearly every one were most of what it
   * repeated. A search or a module gives the slice a task needs; with
   * neither, the whole list, as before.
   */
  public function testPermissionsArePlainAndCanBeAskedForBySlice(): void {
    $permissionHandler = $this->createStub(PermissionHandlerInterface::class);
    $permissionHandler->method('getPermissions')->willReturn([
      'create article content' => ['provider' => 'node', 'title' => '<em class="placeholder">Article</em>: Create new content'],
      'administer nodes' => ['provider' => 'node', 'title' => 'Administer content', 'description' => 'Promote, change ownership, edit revisions, and perform other tasks across all content types.', 'restrict access' => TRUE],
      'administer blocks' => ['provider' => 'block', 'title' => 'Administer blocks'],
    ]);
    $service = new UserAnalysisService($this->createStub(EntityTypeManagerInterface::class), $permissionHandler, $this->createStub(AccountProxyInterface::class));

    $all = $service->getPermissions();
    $this->assertSame(['name' => 'create article content', 'title' => 'Article: Create new content'], $all['by_provider']['node'][0]);
    // A title that only says the name again is left out (75 of 257).
    $this->assertSame(['name' => 'administer blocks'], $all['by_provider']['block'][0]);
    $this->assertTrue($all['by_provider']['node'][1]['restrict_access']);
    $this->assertSame(3, $all['total_permissions']);

    $article = $service->getPermissions('ARTICLE');
    $this->assertSame(['node'], array_keys($article['by_provider']));
    $this->assertSame(['create article content'], array_column($article['by_provider']['node'], 'name'));
    $this->assertSame(1, $article['matching']);
    $this->assertSame(3, $article['total_permissions']);

    $block = $service->getPermissions(NULL, 'block');
    $this->assertSame(['block'], array_keys($block['by_provider']));

    $unknown = $service->getPermissions(NULL, 'no_such_module');
    $this->assertStringContainsString('no_such_module', $unknown['error']);
    $this->assertStringContainsString('block, node', $unknown['error']);
  }

  public function testAnalyzePermissionIncludesAdminRoles(): void {
    $admin = $this->createStub(RoleInterface::class);
    $admin->method('id')->willReturn('administrator');
    $admin->method('label')->willReturn('Administrator');
    $admin->method('isAdmin')->willReturn(TRUE);
    $admin->method('hasPermission')->willReturn(FALSE);

    $editor = $this->createStub(RoleInterface::class);
    $editor->method('id')->willReturn('editor');
    $editor->method('label')->willReturn('Editor');
    $editor->method('isAdmin')->willReturn(FALSE);
    $editor->method('hasPermission')->willReturnCallback(static fn(string $perm): bool => $perm === 'access content');

    $roleStorage = $this->createStub(EntityStorageInterface::class);
    $roleStorage->method('loadMultiple')->willReturn([$admin, $editor]);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('user_role')->willReturn($roleStorage);

    $service = new UserAnalysisService(
      $entityTypeManager,
      $this->createStub(PermissionHandlerInterface::class),
      $this->createStub(AccountProxyInterface::class),
    );

    $result = $service->analyzePermission('access content');
    $this->assertSame(2, $result['roles_with_permission']);
    $ids = array_column($result['roles'], 'id');
    $this->assertContains('administrator', $ids);
    $this->assertContains('editor', $ids);
  }

  public function testGetUsersReturnsCountsAndUserList(): void {
    $totalQuery = $this->createStub(QueryInterface::class);
    $totalQuery->method('accessCheck')->willReturnSelf();
    $totalQuery->method('condition')->willReturnSelf();
    $totalQuery->method('count')->willReturnSelf();
    $totalQuery->method('execute')->willReturn(10);

    $activeQuery = $this->createStub(QueryInterface::class);
    $activeQuery->method('accessCheck')->willReturnSelf();
    $activeQuery->method('condition')->willReturnSelf();
    $activeQuery->method('count')->willReturnSelf();
    $activeQuery->method('execute')->willReturn(7);

    $listQuery = $this->createStub(QueryInterface::class);
    $listQuery->method('accessCheck')->willReturnSelf();
    $listQuery->method('condition')->willReturnSelf();
    $listQuery->method('sort')->willReturnSelf();
    $listQuery->method('range')->willReturnSelf();
    $listQuery->method('execute')->willReturn([2, 3]);

    $userStorage = $this->createMock(EntityStorageInterface::class);
    $userStorage->method('getQuery')->willReturnOnConsecutiveCalls($totalQuery, $activeQuery, $listQuery);

    $user1 = $this->createStub(UserInterface::class);
    $user1->method('id')->willReturn(2);
    $user1->method('getAccountName')->willReturn('alice');
    $user1->method('getEmail')->willReturn('alice@example.com');
    $user1->method('isActive')->willReturn(TRUE);
    $user1->method('getRoles')->willReturn(['editor']);
    $user1->method('getCreatedTime')->willReturn(1700000000);
    $user1->method('getLastAccessedTime')->willReturn(0);

    $user2 = $this->createStub(UserInterface::class);
    $user2->method('id')->willReturn(3);
    $user2->method('getAccountName')->willReturn('bob');
    $user2->method('getEmail')->willReturn('bob@example.com');
    $user2->method('isActive')->willReturn(FALSE);
    $user2->method('getRoles')->willReturn(['author']);
    $user2->method('getCreatedTime')->willReturn(1700000001);
    $user2->method('getLastAccessedTime')->willReturn(1700000100);

    $userStorage->method('loadMultiple')->with([2, 3])->willReturn([$user1, $user2]);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('user')->willReturn($userStorage);

    $service = new UserAnalysisService(
      $entityTypeManager,
      $this->createStub(PermissionHandlerInterface::class),
      $this->createStub(AccountProxyInterface::class),
    );

    $result = $service->getUsers(50, NULL);
    $this->assertSame(10, $result['total_users']);
    $this->assertSame(7, $result['active_users']);
    $this->assertSame(3, $result['blocked_users']);
    $this->assertSame(2, $result['returned']);
    $this->assertCount(2, $result['users']);
  }

}
