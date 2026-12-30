<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_redirect\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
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
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_redirect')]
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

  /**
   * Signing in, accounts and admin pages are not redirected by a tool.
   *
   * A redirect from /user/login to another site sent every sign-in there
   * (audit of 1.0.0-beta43).
   */
  public function testTheSignInPageIsNotRedirected(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'mcp_tools']);
    $this->container->get('router.builder')->rebuild();
    $this->createUser();
    $redirect = Redirect::create(['redirect_source' => 'old-page', 'redirect_redirect' => 'internal:/', 'status_code' => 301, 'language' => 'und']);
    $redirect->save();
    $this->setCurrentUser($this->createUser(['access content', 'administer redirects']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_redirect.redirect');

    foreach (['/user/login', 'user/password', '/admin/config'] as $source) {
      $result = $service->createRedirect($source, 'https://elsewhere.example/');
      $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "A redirect from $source was made: " . json_encode($result));
    }
    $service->importRedirects([['source' => '/user/login', 'destination' => 'https://elsewhere.example/']]);
    $changed = $service->updateRedirect((int) $redirect->id(), ['source' => '/user/login']);
    $this->assertSame('ACCESS_DENIED', $changed['code'] ?? NULL, json_encode($changed));
    $this->container->get('entity_type.manager')->getStorage('redirect')->resetCache();
    $this->assertCount(1, Redirect::loadMultiple());
    $this->assertSame('old-page', Redirect::load($redirect->id())->get('redirect_source')->path);

    // Any other path is redirected as before.
    $this->assertTrue($service->createRedirect('/old-news', '/')['success']);
  }

  /**
   * The sign-in page in other letters is the sign-in page, and an old file
   * address is no page of Drupal's own.
   *
   * Drupal matches paths without regard to case, and Redirect keeps its
   * sources in lower case: "User/Login" got past. And every "system."
   * route was refused, old private file addresses among them (review of
   * the audit fixes).
   */
  public function testTheGuardGoesByWhatAPathIs(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'mcp_tools']);
    $this->container->get('router.builder')->rebuild();
    $this->createUser();
    $this->setCurrentUser($this->createUser(['access content', 'administer redirects']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_redirect.redirect');

    $sneaky = $service->createRedirect('User/Login', 'https://elsewhere.example/');
    $this->assertSame('ACCESS_DENIED', $sneaky['code'] ?? NULL, 'A redirect from the sign-in page in other letters was made: ' . json_encode($sneaky));
    $old = $service->createRedirect('system/files/old-price-list.pdf', '/');
    $this->assertTrue($old['success'] ?? FALSE, 'A redirect from an old file address was refused: ' . json_encode($old));
  }

  /**
   * An import takes the status codes one redirect takes, and queries work.
   */
  public function testAnImportChecksTheCodeAndASourceKeepsItsQuery(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'redirect', 'mcp_tools']);
    $this->createUser();
    $this->setCurrentUser($this->createUser(['access content', 'administer redirects']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_redirect.redirect');
    $result = $service->importRedirects([
      ['source' => '/a', 'destination' => '/', 'status_code' => 200],
      ['source' => '/b', 'destination' => '/', 'status_code' => 302],
    ]);
    $this->assertSame(['b'], array_values(array_map(static fn($r) => $r->getSourcePathWithQuery() === '/b' ? 'b' : $r->getSourcePathWithQuery(), Redirect::loadMultiple())), json_encode($result));
    $this->assertStringContainsString('Invalid status code', json_encode($result));

    // Redirect looks a request up by its path and its query apart.
    $result = $service->createRedirect('/shop?id=7', '/');
    $this->assertTrue($result['success'], json_encode($result));
    $found = $this->container->get('redirect.repository')->findMatchingRedirect('shop', ['id' => '7'], 'en');
    $this->assertNotNull($found, 'A redirect from an address with a query never matched.');
    $this->assertTrue($service->findBySource('/shop?id=7')['data']['found']);
    $this->assertFalse($service->findBySource('/shop?id=8')['data']['found']);
    // The same path with another query is another redirect.
    $this->assertTrue($service->createRedirect('/shop?id=8', '/')['success']);
    $this->assertFalse($service->createRedirect('/shop?id=8', '/')['success']);
  }

}
