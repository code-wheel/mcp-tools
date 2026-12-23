<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote\Functional;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;

/**
 * The remote endpoint's settings form, in a real browser session.
 *
 * The form had unit tests with mocked services only, so it was never
 * rendered or saved in a test.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_remote')]
final class RemoteSettingsFormTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'mcp_tools',
    'mcp_tools_remote',
    'tool',
    'dblog',
    'update',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The saved settings, read fresh.
   */
  private function settings(): ImmutableConfig {
    $factory = $this->container->get('config.factory');
    $factory->reset('mcp_tools_remote.settings');
    return $factory->get('mcp_tools_remote.settings');
  }

  /**
   * Only an administrator of MCP Tools reaches the form.
   */
  public function testFormNeedsThePermission(): void {
    $this->drupalLogin($this->drupalCreateUser(['access administration pages']));
    $this->drupalGet('/admin/config/services/mcp-tools/remote');
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * The form refuses an endpoint without a user, and saves what was entered.
   */
  public function testFormSavesWhatWasEntered(): void {
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'mcp_tools administer']));
    $this->drupalGet('/admin/config/services/mcp-tools/remote');
    $this->assertSession()->statusCodeEquals(200);

    $this->submitForm(['enabled' => TRUE], 'Save configuration');
    $this->assertSession()->pageTextContains('An execution user is required when the endpoint is enabled.');
    $this->assertFalse($this->settings()->get('enabled'));

    // The account every key runs as is set by one who may make a key and an
    // account: "mcp_tools administer" alone made it (audit of
    // 1.0.0-beta43).
    $this->submitForm([], 'Create MCP Executor Account');
    $this->assertSession()->pageTextContains('Creating the executor account needs the permissions "administer permissions" and "administer users".');
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => 'mcp_executor']));
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'mcp_tools administer', 'administer permissions', 'administer users']));
    $this->drupalGet('/admin/config/services/mcp-tools/remote');

    // The button makes a dedicated account. Its role may use the tools of
    // some categories and may not administer MCP Tools.
    $this->submitForm([], 'Create MCP Executor Account');
    $found = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => 'mcp_executor']);
    $account = $found ? reset($found) : FALSE;
    $this->assertNotFalse($account);
    $uid = (int) $account->id();
    $this->assertSame($uid, (int) $this->settings()->get('uid'));
    $role = Role::load('mcp_executor');
    $this->assertNotNull($role);
    $this->assertTrue($role->hasPermission('mcp_tools use site_health'));
    $this->assertFalse($role->hasPermission('mcp_tools use structure'));
    $this->assertFalse($role->hasPermission('mcp_tools administer'));

    // Saving the form keeps that user. The form read the user from a place
    // in the submitted values where it never is, so every save set the user
    // back to none and the endpoint could not be enabled here at all.
    $this->submitForm(['server_name' => 'Renamed'], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSame('Renamed', $this->settings()->get('server_name'));
    $this->assertSame($uid, (int) $this->settings()->get('uid'), 'Saving the form keeps the execution user.');

    $this->submitForm([
      'enabled' => TRUE,
      'allowed_ips' => "10.0.0.0/8\n\n 192.168.1.5 \n",
      'allowed_origins' => "example.com\n*.example.org",
      'server_name' => 'Test server',
      'pagination_limit' => 25,
    ], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');

    $settings = $this->settings();
    $this->assertTrue($settings->get('enabled'));
    $this->assertSame($uid, (int) $settings->get('uid'));
    $this->assertFalse($settings->get('allow_uid1'));
    $this->assertSame(['10.0.0.0/8', '192.168.1.5'], $settings->get('allowed_ips'));
    $this->assertSame(['example.com', '*.example.org'], $settings->get('allowed_origins'));
    $this->assertSame('Test server', $settings->get('server_name'));
    $this->assertSame(25, $settings->get('pagination_limit'));

    // "uid 1 is allowed" is not "run as uid 1": with the override on and
    // another user set, the box is not ticked and a save keeps the user.
    $this->container->get('config.factory')->getEditable('mcp_tools_remote.settings')->set('allow_uid1', TRUE)->save();
    $this->drupalGet('/admin/config/services/mcp-tools/remote');
    $this->assertSession()->checkboxNotChecked('execution_user_wrapper[use_uid1]');
    $this->submitForm([], 'Save configuration');
    $this->assertSame($uid, (int) $this->settings()->get('uid'), 'The execution user is not switched to uid 1.');

    // The site admin runs the tools only when the box for it is ticked.
    $this->submitForm(['execution_user_wrapper[use_uid1]' => TRUE], 'Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
    $this->assertSame(1, (int) $this->settings()->get('uid'));
    $this->assertTrue($this->settings()->get('allow_uid1'));
  }

  /**
   * A key is made on the page, shown once, kept nowhere, and revoked there.
   *
   * Keys were made with drush only, so a site builder without a shell had
   * no way to connect a client over HTTP (2026-11-28). The key is the
   * password of a connection: it must not stay in the form cache or in the
   * session, where messages wait.
   */
  public function testAKeyIsMadeShownOnceAndRevoked(): void {
    // A key runs as the execution user: making one here needs the right to
    // give any permission too (review of beta34, 2026-11-28).
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'mcp_tools administer', 'administer permissions']));
    $this->drupalGet('/admin/config/services/mcp-tools/remote');
    // The site allows read and write as it comes: admin is not offered.
    $this->assertSession()->fieldExists('new_key[scopes][write]');
    $this->assertSession()->fieldNotExists('new_key[scopes][admin]');

    $this->submitForm(['new_key[label]' => '', 'new_key[scopes][read]' => FALSE], 'Make the key');
    $this->assertSession()->pageTextContains('Give the key a label.');
    $this->assertSession()->pageTextContains('Tick at least one scope.');
    // Keys are in State, written by the site: this process reads it anew.
    $this->container->get('state')->resetCache();
    $managed = $this->container->get('mcp_tools_remote.api_key_manager');
    $this->assertSame([], $managed->listKeys());

    // The page kept the unticked read from the try above.
    $this->submitForm(['new_key[label]' => 'Laptop', 'new_key[scopes][read]' => TRUE, 'new_key[scopes][write]' => TRUE], 'Make the key');
    $this->assertSession()->pageTextContains('The key Laptop is made. Copy it now: it is not shown again.');
    $this->assertSame(1, preg_match('/mcp_tools\\.[0-9a-f]{12}\\.[A-Za-z0-9_-]{20,}/', $this->getSession()->getPage()->getContent(), $found));
    $key = $found[0];
    $url = $this->buildUrl('/_mcp_tools');
    $this->assertSession()->responseContains(htmlspecialchars('claude mcp add --transport http drupal ' . $url . ' --header "Authorization: Bearer ' . $key . '"', ENT_QUOTES));

    $this->container->get('state')->resetCache();
    $valid = $managed->validate($key);
    $this->assertNotNull($valid, 'The key shown does not work.');
    $this->assertEqualsCanonicalizing(['read', 'write'], $valid['scopes']);

    // Kept nowhere: not in the form cache, not in a session. Read in PHP:
    // the values are serialized blobs, and LIKE over them missed a key that
    // was there (SQLite).
    $database = $this->container->get('database');
    $this->assertTrue($database->schema()->tableExists('sessions'));
    foreach (['key_value_expire' => 'value', 'sessions' => 'session'] as $table => $column) {
      // Drupal makes the form cache's table when it first writes there.
      if (!$database->schema()->tableExists($table)) {
        continue;
      }
      foreach ($database->select($table, 't')->fields('t', [$column])->execute()->fetchCol() as $value) {
        $this->assertStringNotContainsString($key, (string) $value, "The key is stored in $table.");
      }
    }
    $this->drupalGet('/admin/config/services/mcp-tools/remote');
    $this->assertSession()->responseNotContains($key);
    $this->assertSession()->pageTextContains('Laptop');

    // The page sent again (a reload, a second click) makes no second key.
    $this->submitForm(['new_key[label]' => 'laptop'], 'Make the key');
    $this->assertSession()->pageTextContains('A key named laptop is there already.');
    $this->container->get('state')->resetCache();
    $this->assertCount(1, $managed->listKeys());

    // A Revoke of a key that is gone does nothing else. Drupal takes the
    // first button then: "Create MCP Executor Account" made an account.
    $managed->revokeKey($valid['key_id']);
    $this->submitForm([], 'Revoke');
    $this->assertSession()->pageTextContains('That key is gone already. Nothing was done.');
    $this->assertSame([], $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => 'mcp_executor']), 'A Revoke of a key that was gone made the executor account.');

    $this->drupalGet('/admin/config/services/mcp-tools/remote');
    $this->submitForm(['new_key[label]' => 'Desk'], 'Make the key');
    $this->assertSame(1, preg_match('/mcp_tools\\.[0-9a-f]{12}\\.[A-Za-z0-9_-]{20,}/', $this->getSession()->getPage()->getContent(), $found));
    $this->drupalGet('/admin/config/services/mcp-tools/remote');
    $this->submitForm([], 'Revoke');
    $this->assertSession()->pageTextContains('is revoked');
    $this->container->get('state')->resetCache();
    $this->assertNull($managed->validate($found[0]), 'A revoked key still works.');
    $this->assertSession()->pageTextContains('No keys found.');
  }

  /**
   * An administrator of MCP Tools alone cannot make a key here.
   *
   * The page lets them run tools as uid 1; a key from it would have given
   * them uid 1 over HTTP without a shell (review of beta34, 2026-11-28).
   */
  public function testMakingAKeyNeedsTheRightToGivePermissions(): void {
    $this->drupalLogin($this->drupalCreateUser(['access administration pages', 'mcp_tools administer']));
    $this->drupalGet('/admin/config/services/mcp-tools/remote');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldNotExists('new_key[label]');
    $this->assertSession()->buttonNotExists('Make the key');
    $this->assertSession()->pageTextContains('Making a key here also needs the permission "Administer permissions"');
  }
}
