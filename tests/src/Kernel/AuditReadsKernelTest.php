<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;

/**
 * What the security audit of 1.0.0-beta43 found in the base module's reads.
 *
 * The user list gave every account's mail, roles, status and last access
 * to anyone with the tool permission; the file lists named private files;
 * and the tool discovery listed admin tools to a read-scope session.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class AuditReadsKernelTest extends KernelTestBase {

  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file', 'field', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_structure'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'mcp_tools']);
    $this->createUser();
  }

  /**
   * A reader of profiles sees names, not mail, roles or status.
   */
  public function testTheUserListIsWhatTheUserMaySee(): void {
    $other = $this->createUser([], 'someone', FALSE, ['mail' => 'someone@example.com']);
    $this->setCurrentUser($this->createUser(['access user profiles']));
    $users = $this->container->get('mcp_tools.user_analysis')->getUsers(50);
    $this->assertStringNotContainsString('someone@example.com', json_encode($users), 'Another account\'s mail was listed.');
    foreach ($users['users'] as $user) {
      $this->assertArrayNotHasKey('roles', $user);
      $this->assertArrayNotHasKey('status', $user);
    }
    $this->assertContains((string) $other->id(), array_map('strval', array_column($users['users'], 'uid')));
    $this->assertNull($users['active_users']);
    $byRole = $this->container->get('mcp_tools.user_analysis')->getUsers(50, 'administrator');
    $this->assertSame('ACCESS_DENIED', $byRole['code'] ?? NULL, 'Who has a role was listed without "administer users".');
  }

  /**
   * A private file nothing makes visible is counted, not named.
   */
  public function testPrivateFilesAreNotNamed(): void {
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    $owner = $this->createUser();
    File::create(['uri' => 'private://contract.pdf', 'filename' => 'contract.pdf', 'status' => 1, 'uid' => $owner->id()])->save();
    File::create(['uri' => 'public://logo.png', 'filename' => 'logo.png', 'status' => 1, 'uid' => $owner->id()])->save();
    $this->setCurrentUser($this->createUser(['access content']));
    $summary = $this->container->get('mcp_tools.file_system')->getFilesSummary(50);
    $this->assertStringNotContainsString('contract.pdf', json_encode($summary), 'A private file was named: ' . json_encode($summary));
    $this->assertSame(1, $summary['not_shown']);
    $orphans = $this->container->get('mcp_tools.file_system')->findOrphanedFiles(50);
    $this->assertStringNotContainsString('contract.pdf', json_encode($orphans));
  }

  /**
   * The discovery lists what the session may call, as the tool list does.
   */
  public function testTheDiscoveryListsOnlyWhatMayBeCalled(): void {
    $this->setCurrentUser($this->createUser(['mcp_tools use discovery', 'mcp_tools use structure', 'mcp_tools use site_health', 'administer permissions']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $tool = $this->runTool('mcp_tools_list_available');
    $listed = json_encode($tool->getResult()->getContextValues());
    $this->assertStringNotContainsString('mcp_structure_delete_role', $listed, 'A read-scope session was shown an admin tool.');
    $this->assertStringContainsString('mcp_structure_list_roles', $listed);
  }

  /**
   * Core's Files page lists every file to "access files overview".
   *
   * A file's own access has no bypass, and an orphan has no reference to
   * see it by: orphaned private files were hidden from everyone, uid 1 too
   * (review of the audit fixes).
   */
  public function testTheFilesOverviewSeesEveryFile(): void {
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
    File::create(['uri' => 'private://old-contract.pdf', 'filename' => 'old-contract.pdf', 'status' => 1, 'uid' => $this->createUser()->id()])->save();
    $this->setCurrentUser($this->createUser(['access content', 'access files overview']));
    $orphans = $this->container->get('mcp_tools.file_system')->findOrphanedFiles(50);
    $this->assertStringContainsString('old-contract.pdf', json_encode($orphans), 'An orphaned private file was hidden from the files overview: ' . json_encode($orphans));
    $this->assertSame(0, $orphans['not_shown']);
  }

}
