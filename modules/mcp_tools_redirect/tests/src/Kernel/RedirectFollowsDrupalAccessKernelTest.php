<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_redirect\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\redirect\Entity\Redirect;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The redirect tools ask Drupal whether the user may "administer redirects".
 *
 * They asked the connection's scope and "mcp_tools use redirect" only: a
 * role with the tool permission made, changed and deleted redirects it may
 * not touch on the site.
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\Group('mcp_tools_redirect')]
final class RedirectFollowsDrupalAccessKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'link', 'views', 'path_alias', 'redirect',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_redirect',
  ];

  /**
   * Without the permission every write is refused; with it, it goes.
   */
  public function testTheWritesAskDrupal(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'mcp_tools']);
    $this->createUser();
    $redirect = Redirect::create(['redirect_source' => 'old-page', 'redirect_redirect' => 'internal:/', 'status_code' => 301, 'language' => 'und']);
    $redirect->save();
    $id = (int) $redirect->id();
    $service = $this->container->get('mcp_tools_redirect.redirect');

    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $calls = [
      'create' => fn() => $service->createRedirect('/taken', '/'),
      'change' => fn() => $service->updateRedirect($id, ['destination' => '/elsewhere']),
      'delete' => fn() => $service->deleteRedirect($id),
      'import' => fn() => $service->importRedirects([['source' => '/also-taken', 'destination' => '/']]),
    ];
    foreach ($calls as $what => $call) {
      $result = $call();
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "A user without \"administer redirects\" could $what a redirect: " . json_encode($result));
    }
    $this->assertCount(1, Redirect::loadMultiple());
    $this->assertSame('internal:/', Redirect::load($id)->get('redirect_redirect')->uri);

    $this->setCurrentUser($this->createUser(['access content', 'administer redirects']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    foreach ($calls as $what => $call) {
      $result = $call();
      $this->assertTrue($result['success'] ?? FALSE, "A user with \"administer redirects\" could not $what a redirect: " . json_encode($result));
    }
  }

}
