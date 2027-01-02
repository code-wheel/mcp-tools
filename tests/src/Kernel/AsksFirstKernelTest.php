<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Mcp\Server\Suspension\RequestSuspension;
use Mcp\Server\Stateless\InputContext;
use Mcp\Server\Stateless\ElicitationReplay;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\mcp_tools_recipes\Service\RecipesService;
use Drupal\Tests\mcp_tools\Traits\SdkSuspensionTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

/**
 * The client's user is asked before the two strongest calls of our own run.
 *
 * With the admin scope a connection grants a permission Drupal marks for
 * trusted roles only, and applies a recipe that it wrote itself and that no
 * person has read. Both ran without a question, and the audit log said so
 * afterwards. Where the client can ask its user, the server now asks first,
 * as it does before a destructive tool of another module. A site can refuse
 * such a call for a client that cannot ask.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class AsksFirstKernelTest extends KernelTestBase {

  use SdkSuspensionTrait;
  use UserCreationTrait;

  private const RESTRICTED = 'administer account settings';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'dblog',
    'update',
    'tool',
    'mcp_tools',
    'mcp_tools_structure',
    'mcp_tools_recipes',
    'config',
    'mcp_tools_config',
    'mcp_tools_users',
    'mcp_tools_batch',
  ];

  /**
   * A folder that stands in for the site's root, with its recipes folder.
   */
  private string $recipeRoot;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['mcp_tools', 'user']);
    Role::create(['id' => 'builder', 'label' => 'Builder'])->save();
    // The first user is uid 1 and passes every permission check.
    $this->createUser();
    // And Drupal's own permission for roles: the tools ask it since
    // 1.0.0-beta42; this test is about the question, not who may.
    $this->setUpCurrentUser([], ['mcp_tools use structure', 'mcp_tools use recipes', 'administer permissions', 'administer modules', 'administer site configuration']);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.config_only_mode', FALSE)
      ->save();

    // The recipes of this test go to a folder of their own, not to the
    // root of the site the test runs in.
    $this->recipeRoot = sys_get_temp_dir() . '/mcp_tools_asks_' . bin2hex(random_bytes(8));
    mkdir($this->recipeRoot . '/recipes', 0755, TRUE);
    $this->container->set('mcp_tools_recipes.recipes', new RecipesService(
      $this->container->get('config.factory'),
      $this->container->get('extension.list.module'),
      $this->container->get('file_system'),
      $this->recipeRoot,
      $this->container->get('mcp_tools.access_manager'),
      $this->container->get('mcp_tools.audit_logger'),
      $this->container->get('state'),
      $this->container->get('current_user'),
      $this->container->get('logger.channel.mcp_tools_recipes'),
    ));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->recipeRoot) && is_dir($this->recipeRoot)) {
      $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->recipeRoot, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
      foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
      }
      rmdir($this->recipeRoot);
    }
    parent::tearDown();
  }

  /**
   * What the last call that asked suspended with.
   */
  private mixed $suspension = NULL;

  /**
   * Starts a call in a fiber, as the SDK does.
   *
   * @return array{0: \Fiber, 1: object|null}
   *   The fiber, and the request the server wants the client to answer, or
   *   NULL when the call finished without asking.
   */
  private function start(string $tool, array $arguments, bool $clientCanAsk, array $scopes = ['read', 'write', 'admin'], ?InputContext $sent = NULL): array {
    $this->container->get('mcp_tools.access_manager')->setScopes($scopes);
    $handler = new ToolApiCallToolHandler(
      $this->container->get('plugin.manager.tool'),
      new NullLogger(),
      FALSE,
      'mcp_tools',
      new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()),
      NULL,
      $this->container->get('event_dispatcher'),
      NULL,
      $this->container->get('mcp_tools.access_manager'),
      $this->container->get('mcp_tools.tool_call_context'),
    );
    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnCallback(
      static fn(string $key, mixed $default = NULL) => $key === 'client_capabilities'
        ? ($clientCanAsk ? ['elicitation' => []] : [])
        : ($key === InputContext::class ? $sent : $default),
    );
    $session->method('getId')->willReturn(Uuid::v4());
    $request = (new CallToolRequest($tool, $arguments))->withId(1);

    $fiber = new \Fiber(static fn() => $handler->handle($request, $session));
    $value = $fiber->start();
    while (!$fiber->isTerminated() && $this->suspendedRequest($value) === NULL) {
      $value = $fiber->resume();
    }
    $this->suspension = $fiber->isTerminated() ? NULL : $value;
    return [$fiber, $fiber->isTerminated() ? NULL : $this->suspendedRequest($value)];
  }

  /**
   * Gives the client's answer and runs the call to its end.
   */
  private function answer(\Fiber $fiber, array $answer): Response {
    $fiber->resume(new Response(1, $answer));
    while (!$fiber->isTerminated()) {
      $fiber->resume();
    }
    return $fiber->getReturn();
  }

  /**
   * Whether the role has the permission, read from storage.
   */
  private function has(string $role, string $permission): bool {
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    return Role::load($role)->hasPermission($permission);
  }

  /**
   * The last audit line with one of these words, and how loud it was.
   *
   * @return array{0: string, 1: int}
   *   The line with its values filled in, and its severity.
   */
  private function lastAuditLine(string $operation): array {
    $rows = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message', 'variables', 'severity'])
      ->condition('type', 'mcp_tools')
      ->orderBy('wid', 'DESC')
      ->execute();
    foreach ($rows as $row) {
      $line = strtr($row->message, (array) unserialize($row->variables, ['allowed_classes' => FALSE]));
      if (str_contains($line, $operation . ' on ')) {
        return [$line, (int) $row->severity];
      }
    }
    return ['', -1];
  }

  /**
   * A permission for trusted roles only: asked, and a yes grants it.
   */
  public function testARestrictedPermissionIsAskedAbout(): void {
    $call = ['role' => 'builder', 'permissions' => [self::RESTRICTED]];
    [$fiber, $asked] = $this->start('mcp_structure_grant_permissions', $call, TRUE);

    $this->assertInstanceOf(ElicitRequest::class, $asked, 'The server asks before it grants a permission for trusted roles only.');
    $this->assertStringContainsString(self::RESTRICTED, $asked->message);
    $this->assertStringContainsString('builder', $asked->message);
    $this->assertFalse($this->has('builder', self::RESTRICTED), 'Nothing was granted before the answer.');

    $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]]);
    $this->assertTrue($response->result->structuredContent['success']);
    $this->assertTrue($this->has('builder', self::RESTRICTED));
    // A person has seen it: the line says so, and is a notice.
    [$line, $severity] = $this->lastAuditLine('grant_permissions');
    $this->assertStringContainsString('"confirmed_by_user":true', $line);
    $this->assertSame(RfcLogLevel::NOTICE, $severity);
  }

  /**
   * A no grants nothing.
   */
  public function testANoGrantsNothing(): void {
    [$fiber, $asked] = $this->start('mcp_structure_create_role', ['id' => 'helper', 'label' => 'Helper', 'permissions' => [self::RESTRICTED]], TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringContainsString(self::RESTRICTED, $asked->message);

    $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => FALSE]]);
    $this->assertFalse($response->result->structuredContent['success']);
    $this->assertStringContainsString('Declined by the user', $response->result->structuredContent['message']);
    $this->assertNull(Role::load('helper'));
  }

  /**
   * A client that cannot ask: run and written as a warning, or refused.
   */
  public function testAClientThatCannotAsk(): void {
    $call = ['role' => 'builder', 'permissions' => [self::RESTRICTED]];

    // The site insists on a yes: refused.
    $this->config('mcp_tools.settings')->set('access.confirm_destructive_tools', TRUE)->save();
    [$fiber, $asked] = $this->start('mcp_structure_grant_permissions', $call, FALSE);
    $this->assertNull($asked);
    $result = $fiber->getReturn()->result;
    $this->assertTrue($result->isError);
    $this->assertSame('CONFIRMATION_REQUIRED', $result->structuredContent['error_code']);
    $this->assertStringContainsString(self::RESTRICTED, $result->structuredContent['message']);
    $this->assertFalse($this->has('builder', self::RESTRICTED));

    // The site does not: granted, and the line stands out as a warning.
    $this->config('mcp_tools.settings')->set('access.confirm_destructive_tools', FALSE)->save();
    [$fiber, $asked] = $this->start('mcp_structure_grant_permissions', $call, FALSE);
    $this->assertNull($asked);
    $this->assertTrue($fiber->getReturn()->result->structuredContent['success']);
    $this->assertTrue($this->has('builder', self::RESTRICTED));
    [$line, $severity] = $this->lastAuditLine('grant_permissions');
    $this->assertStringContainsString('"restrict_access":["' . self::RESTRICTED . '"]', $line);
    $this->assertStringNotContainsString('confirmed_by_user', $line);
    $this->assertSame(RfcLogLevel::WARNING, $severity);
  }

  /**
   * Nobody is asked about a call that needs no yes, or that is refused.
   */
  public function testNoQuestionWhereNoneIsNeeded(): void {
    // An everyday permission.
    [$fiber, $asked] = $this->start('mcp_structure_grant_permissions', ['role' => 'builder', 'permissions' => ['access user profiles']], TRUE);
    $this->assertNull($asked, 'The user was asked about a permission that is not for trusted roles only.');
    $this->assertTrue($fiber->getReturn()->result->structuredContent['success']);
    [, $severity] = $this->lastAuditLine('grant_permissions');
    $this->assertSame(RfcLogLevel::NOTICE, $severity);

    // The write scope: the grant is refused, so there is nothing to ask.
    [$fiber, $asked] = $this->start('mcp_structure_grant_permissions', ['role' => 'builder', 'permissions' => [self::RESTRICTED]], TRUE, ['read', 'write']);
    $this->assertNull($asked, 'The user was asked to confirm a grant that is then refused.');
    $this->assertFalse($fiber->getReturn()->result->structuredContent['success']);
    $this->assertFalse($this->has('builder', self::RESTRICTED));

    // One of MCP Tools' own permissions: refused with every scope.
    [$fiber, $asked] = $this->start('mcp_structure_grant_permissions', ['role' => 'builder', 'permissions' => ['mcp_tools use structure']], TRUE);
    $this->assertNull($asked);
    $this->assertFalse($fiber->getReturn()->result->structuredContent['success']);
  }

  /**
   * A destructive tool of MCP Tools itself is asked about, as it was.
   *
   * The handler's comment said our own tools are left out. They never
   * were. This holds what it does.
   */
  public function testOurOwnDestructiveToolIsAskedAbout(): void {
    [$fiber, $asked] = $this->start('mcp_structure_delete_role', ['id' => 'builder'], TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringContainsString('mcp_structure_delete_role', $asked->message);
    $this->assertStringContainsString('destructive', $asked->message);
    $this->assertNotNull(Role::load('builder'));

    $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]]);
    $this->assertTrue($response->result->structuredContent['success']);
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    $this->assertNull(Role::load('builder'));
  }

  /**
   * A recipe no person has read is asked about.
   *
   * One a person has read is asked about too while it changes access, unless
   * a person switched that question off.
   */
  public function testAnUnreviewedRecipeIsAskedAbout(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $recipes = $this->container->get('mcp_tools_recipes.recipes');
    $created = $recipes->createRecipe('takeover', 'Gives every user a permission.', [
      'config' => ['actions' => ['user.role.authenticated' => ['grantPermission' => 'administer permissions']]],
    ]);
    $this->assertTrue($created['success'], json_encode($created));

    [$fiber, $asked] = $this->start('mcp_recipes_apply', ['recipe_name' => 'takeover'], TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked, 'The server asks before it applies a recipe no person has read.');
    $this->assertStringContainsString('takeover', $asked->message);
    $this->assertFalse($this->has('authenticated', 'administer permissions'), 'The recipe ran before the answer.');

    // No: nothing is run.
    $response = $this->answer($fiber, ['action' => 'decline']);
    $this->assertFalse($response->result->structuredContent['success']);
    $this->assertFalse($this->has('authenticated', 'administer permissions'));

    // Yes: it runs, and the line says a person said yes.
    [$fiber, $asked] = $this->start('mcp_recipes_apply', ['recipe_name' => 'takeover'], TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]]);
    $this->assertTrue($response->result->structuredContent['success'], json_encode($response->result->structuredContent));
    $this->assertTrue($this->has('authenticated', 'administer permissions'));
    [$line, $severity] = $this->lastAuditLine('apply_recipe');
    $this->assertStringContainsString('"unreviewed":["takeover"]', $line);
    $this->assertStringContainsString('"confirmed_by_user":true', $line);
    $this->assertSame(RfcLogLevel::NOTICE, $severity);

    // A person has read it and taken the note out: it still grants a
    // permission, so it is still asked about, and a no runs nothing.
    unlink($this->recipeRoot . '/recipes/takeover/' . RecipesService::UNREVIEWED_FILE);
    Role::load('authenticated')->revokePermission('administer permissions')->save();
    [$fiber, $asked] = $this->start('mcp_recipes_apply', ['recipe_name' => 'takeover'], TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked, 'The server asks before a reviewed recipe changes access.');
    $this->assertStringContainsString('administer permissions', $asked->message);
    $response = $this->answer($fiber, ['action' => 'decline']);
    $this->assertFalse($response->result->structuredContent['success']);
    $this->assertFalse($this->has('authenticated', 'administer permissions'));

    // A person switched that question off: a reviewed recipe just runs.
    $this->container->get('mcp_tools_recipes.access_question')->set(FALSE);
    [$fiber, $asked] = $this->start('mcp_recipes_apply', ['recipe_name' => 'takeover'], TRUE);
    $this->assertNull($asked, 'The user was asked about a reviewed recipe while the question is off.');
    $this->assertTrue($fiber->getReturn()->result->structuredContent['success']);
    $this->assertTrue($this->has('authenticated', 'administer permissions'));
  }

  /**
   * A list sent as JSON text is asked about like a list.
   *
   * The question was put about the raw text and the call ran with the list
   * made from it, so nobody was asked.
   */
  public function testAPermissionListAsTextIsAskedAbout(): void {
    foreach ([
      ['mcp_structure_grant_permissions', ['role' => 'builder', 'permissions' => json_encode([self::RESTRICTED])]],
      ['mcp_structure_create_role', ['id' => 'helper', 'label' => 'Helper', 'permissions' => json_encode([self::RESTRICTED])]],
    ] as [$tool, $call]) {
      [$fiber, $asked] = $this->start($tool, $call, TRUE);
      $this->assertInstanceOf(ElicitRequest::class, $asked, "$tool asks about a list sent as text.");
      $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => FALSE]]);
    }
    $this->assertFalse($this->has('builder', self::RESTRICTED));
    $this->assertNull(Role::load('helper'));
  }

  /**
   * A yes is the boolean the form asks for: the text "false" is no yes.
   *
   * The answer is not held to the form's schema, and any value that is not
   * empty counted: "false" or "no" confirmed the delete (audit of
   * 1.0.0-beta43).
   */
  public function testATextFalseIsNoYes(): void {
    foreach (['false', 'no', 1] as $answer) {
      [$fiber, $asked] = $this->start('mcp_structure_delete_role', ['id' => 'builder'], TRUE);
      $this->assertInstanceOf(ElicitRequest::class, $asked);
      $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => $answer]]);
      $this->assertFalse($response->result->structuredContent['success'] ?? FALSE, 'An answer of ' . json_encode($answer) . ' was taken for a yes.');
      $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
      $this->assertNotNull(Role::load('builder'));
    }
  }

  /**
   * A yes sent before the question was asked is no yes.
   *
   * On the 2026-07-28 revision a client answers by sending the call again,
   * the answer filed under the question's name. The SDK names questions by
   * their order, "elicitation_1": a client sent the yes with its first call
   * and the role was deleted, no person asked (audit of 1.0.0-beta43).
   */
  public function testAYesSentBeforeTheQuestionIsNoYes(): void {
    if (!class_exists(ElicitationReplay::class)) {
      $this->markTestSkipped('This SDK has no 2026-07-28 revision.');
    }
    $yes = ['action' => 'accept', 'content' => ['confirm' => TRUE]];
    [, $asked] = $this->start('mcp_structure_delete_role', ['id' => 'builder'], TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertInstanceOf(RequestSuspension::class, $this->suspension);
    $name = $this->suspension->inputKey;

    // What the revision does with a first call that came with answers.
    $before = new ElicitationReplay(new InputContext(['elicitation_1' => $yes]));
    $this->assertNull($before->answer($before->key($name)), 'A yes sent with the first call answered the question before it was asked.');
    // The answer to the question that was asked is found by its name.
    $after = new ElicitationReplay(new InputContext([(string) $name => $yes]));
    $this->assertSame($yes, $after->answer($after->key($name)));
    // Another call is another question.
    Role::create(['id' => 'other', 'label' => 'Other'])->save();
    $this->start('mcp_structure_delete_role', ['id' => 'other'], TRUE);
    $this->assertNotSame($name, $this->suspension->inputKey);
  }

  /**
   * Sends a call with answers to it, as the 2026-07-28 revision does.
   *
   * @return array{0: \Mcp\Schema\JsonRpc\Response|null, 1: string}
   *   The call's result, or NULL when it was asked about; and the name of the
   *   question.
   */
  private function send(array $arguments, array $answers): array {
    [$fiber, $asked] = $this->start('mcp_structure_delete_role', $arguments, TRUE, sent: new InputContext($answers));
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $name = (string) $this->suspension->inputKey;
    return [isset($answers[$name]) ? $this->answer($fiber, $answers[$name]) : NULL, $name];
  }

  /**
   * A yes runs one call: sent again, the call is asked about again.
   */
  public function testAYesRunsOneCall(): void {
    if (!class_exists(ElicitationReplay::class)) {
      // This SDK has no such revision: no answer comes with a call, and each
      // call is asked about over its session, also after a yes to an equal
      // one.
      [$fiber] = $this->start('mcp_structure_delete_role', ['id' => 'builder'], TRUE);
      $this->assertTrue($this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]])->result->structuredContent['success']);
      Role::create(['id' => 'builder', 'label' => 'Builder'])->save();
      [, $asked] = $this->start('mcp_structure_delete_role', ['id' => 'builder'], TRUE);
      $this->assertInstanceOf(ElicitRequest::class, $asked);
      return;
    }
    $there = function (): bool {
      $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
      return Role::load('once') !== NULL;
    };
    $make = static fn() => Role::create(['id' => 'once', 'label' => 'Once'])->save();
    $yes = ['action' => 'accept', 'content' => ['confirm' => TRUE]];
    $no = ['action' => 'accept', 'content' => ['confirm' => FALSE]];
    $make();

    [, $name] = $this->send(['id' => 'once'], []);
    // After a no the question is still open.
    $this->assertNotNull($this->send(['id' => 'once'], [$name => $no])[0]);
    $this->assertTrue($there());
    [$response] = $this->send(['id' => 'once'], [$name => $yes]);
    $this->assertTrue($response->result->structuredContent['success'], json_encode($response));
    $this->assertFalse($there());

    // A person makes the role again, and the client sends the same yes.
    $make();
    [$response, $second] = $this->send(['id' => 'once'], [$name => $yes]);
    $this->assertNull($response, 'A yes that had run a call ran it again.');
    $this->assertTrue($there());
    $this->assertNotSame($name, $second);

    // Two calls with one yes, at the same time: one of them runs.
    $sent = new InputContext([$second => $yes]);
    [$first] = $this->start('mcp_structure_delete_role', ['id' => 'once'], TRUE, sent: $sent);
    [$other] = $this->start('mcp_structure_delete_role', ['id' => 'once'], TRUE, sent: $sent);
    $this->assertSame($second, $this->suspension->inputKey);
    $this->assertTrue($this->answer($first, $yes)->result->structuredContent['success']);
    $make();
    $this->assertSame('CONFIRMATION_REQUIRED', $this->answer($other, $yes)->result->structuredContent['error_code'] ?? NULL);
    $this->assertTrue($there(), 'One yes ran two calls.');

    // The question of one user is not answered by another's yes.
    [, $mine] = $this->send(['id' => 'once'], []);
    $roles = $this->container->get('current_user')->getRoles(TRUE);
    $this->setCurrentUser($this->createUser(values: ['roles' => $roles]));
    $this->assertNull($this->send(['id' => 'once'], [$mine => $yes])[0], 'The yes of one user ran the call of another.');
    $this->assertTrue($there());

    // An hour later the question is not open any more.
    [, $old] = $this->send(['id' => 'once'], []);
    $store = $this->container->get('keyvalue.expirable')->get('mcp_tools.questions');
    foreach ($store->getAll() as $key => $question) {
      $store->setWithExpire($key, ['until' => time() - 1] + $question, 3600);
    }
    $this->assertNull($this->send(['id' => 'once'], [$old => $yes])[0], 'A yes to an old question ran the call.');
    $this->assertTrue($there());

    // Asked again, or answered with a no, it does not stay open for longer.
    $until = static fn(): array => array_column($store->getAll(), 'until');
    foreach ($store->getAll() as $key => $question) {
      $store->setWithExpire($key, ['until' => time() + 100] + $question, 3600);
    }
    $before = $until();
    [, $open] = $this->send(['id' => 'once'], []);
    $this->send(['id' => 'once'], [$open => $no]);
    $this->assertSame($before, $until(), 'The hour began again.');

    // A call reads the open question; before it goes on, another call takes
    // the yes. The question does not come back.
    $meanwhile = function () use ($open, $yes, $make): void {
      $this->assertTrue($this->send(['id' => 'once'], [$open => $yes])[0]?->result->structuredContent['success']);
      $make();
    };
    $slow = $this->createStub(KeyValueStoreExpirableInterface::class);
    $slow->method('get')->willReturnCallback(static function (string $key) use ($store, &$meanwhile): mixed {
      $found = $store->get($key);
      if ($meanwhile !== NULL) {
        $run = $meanwhile;
        $meanwhile = NULL;
        $run();
      }
      return $found;
    });
    $slow->method('setWithExpire')->willReturnCallback(static fn(...$values) => $store->setWithExpire(...$values));
    $slow->method('delete')->willReturnCallback(static fn(string $key) => $store->delete($key));
    $factory = $this->createStub(KeyValueExpirableFactoryInterface::class);
    $factory->method('get')->willReturn($slow);
    $this->container->set('keyvalue.expirable', $factory);
    $this->send(['id' => 'once'], []);
    $this->assertNull($meanwhile);
    $this->assertNull($this->send(['id' => 'once'], [$open => $yes])[0], 'A yes that was used ran a second call.');
    $this->assertTrue($there());
  }

  /**
   * Over a live session each call has its own yes, also two that are equal.
   */
  public function testTwoEqualCallsEachGetTheirYes(): void {
    $yes = ['action' => 'accept', 'content' => ['confirm' => TRUE]];
    [$first] = $this->start('mcp_structure_delete_role', ['id' => 'builder'], TRUE);
    [$second] = $this->start('mcp_structure_delete_role', ['id' => 'builder'], TRUE);
    $this->assertTrue($this->answer($first, $yes)->result->structuredContent['success']);
    $this->assertNotSame('CONFIRMATION_REQUIRED', $this->answer($second, $yes)->result->structuredContent['error_code'] ?? NULL);
  }

  /**
   * Makes a role with a permission for trusted roles, and signs in who gives.
   *
   * Who gives has the permission too: a new account with a role above its
   * maker is refused, and never asked about.
   */
  private function rolesToGive(): void {
    Role::create(['id' => 'power', 'label' => 'Power', 'permissions' => [self::RESTRICTED, 'access content']])->save();
    Role::create(['id' => 'plain', 'label' => 'Plain', 'permissions' => ['access content']])->save();
    $this->setUpCurrentUser([], ['mcp_tools use users', 'mcp_tools use batch', 'administer users', 'administer permissions', 'access content', self::RESTRICTED]);
  }

  /**
   * Giving an account a powerful role is asked about, on each way to do it.
   *
   * A role without such a permission is given without a question, and so is
   * one the account has.
   */
  public function testAPowerfulRoleForAnAccountIsAskedAbout(): void {
    $this->rolesToGive();
    $ann = $this->createUser([], 'ann');
    $bob = $this->createUser([], 'bob');
    $uid = (int) $ann->id();
    $calls = [
      'mcp_assign_user_roles' => fn(string $role): array => ['uid' => $uid, 'roles' => [$role]],
      'mcp_update_user' => fn(string $role): array => ['uid' => $uid, 'updates' => ['roles' => [$role]]],
      'mcp_batch_assign_role' => fn(string $role): array => ['role' => $role, 'user_ids' => [$uid, (int) $bob->id()]],
      'mcp_create_user' => fn(string $role): array => ['username' => "new_$role", 'email' => "new_$role@example.com", 'roles' => [$role]],
    ];
    foreach ($calls as $tool => $arguments) {
      [$fiber, $asked] = $this->start($tool, $arguments('power'), TRUE);
      $this->assertInstanceOf(ElicitRequest::class, $asked, "$tool gave a powerful role without a question.");
      $this->assertStringContainsString('"power" (' . self::RESTRICTED . ')', $asked->message);
      $this->assertStringContainsString($tool === 'mcp_create_user' ? 'new_power' : 'ann', $asked->message);
      $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => FALSE]]);
      $this->assertFalse($response->result->structuredContent['success'], $tool);
      $this->assertFalse($this->hasRole('ann', 'power') || $this->hasRole('bob', 'power') || $this->hasRole('new_power', 'power'), "$tool gave the role after a no.");

      [$fiber, $asked] = $this->start($tool, $arguments('plain'), TRUE);
      $this->assertNull($asked, "$tool asked about a role that opens nothing.");
      $this->assertTrue($fiber->getReturn()->result->structuredContent['success'], $tool . json_encode($fiber->getReturn()));
    }

    // A client that cannot ask: a new site refuses it.
    [$fiber] = $this->start('mcp_assign_user_roles', $calls['mcp_assign_user_roles']('power'), FALSE);
    $this->assertFalse($fiber->getReturn()->result->structuredContent['success']);
    $this->assertFalse($this->hasRole('ann', 'power'));

    // A yes gives it, and then there is nothing left to ask.
    [$fiber] = $this->start('mcp_assign_user_roles', $calls['mcp_assign_user_roles']('power'), TRUE);
    $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]]);
    $this->assertTrue($this->hasRole('ann', 'power'));
    [, $asked] = $this->start('mcp_assign_user_roles', $calls['mcp_assign_user_roles']('power'), TRUE);
    $this->assertNull($asked, 'It asked about a role the account has.');
  }

  /**
   * Whether an account has a role, read from storage.
   */
  private function hasRole(string $username, string $role): bool {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    $accounts = $storage->loadByProperties(['name' => $username]);
    return $accounts !== [] && reset($accounts)->hasRole($role);
  }

  /**
   * An export writes over the sync directory: asked, with what it would do.
   */
  public function testAnExportIsAskedAbout(): void {
    $this->setUpCurrentUser([], ['mcp_tools use config', 'import configuration']);
    $sync = $this->container->get('config.storage.sync');
    $sync->write('gone.settings', ['a' => 1]);
    [$fiber, $asked] = $this->start('mcp_config_export', ['confirm' => TRUE], TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked, 'An export ran without a question.');
    $this->assertMatchesRegularExpression('/sync directory: [1-9]\d* new, 0 changed, 1 deleted/', $asked->message);
    $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => FALSE]]);
    $this->assertFalse($response->result->structuredContent['success']);
    $this->assertSame(['gone.settings'], $sync->listAll(), 'A no exported.');

    [$fiber] = $this->start('mcp_config_export', ['confirm' => TRUE], FALSE);
    $this->assertFalse($fiber->getReturn()->result->structuredContent['success'], 'A client that cannot ask exported.');
    $this->assertSame(['gone.settings'], $sync->listAll());

    [$fiber] = $this->start('mcp_config_export', ['confirm' => TRUE], TRUE);
    $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]]);
    $this->assertTrue($response->result->structuredContent['success'], json_encode($response));
    $this->assertNotContains('gone.settings', $sync->listAll());
    $this->assertContains('mcp_tools.settings', $sync->listAll());
  }

  /**
   * A role is its machine name: an object that stands for one is refused.
   *
   * Drupal takes {"target_id": "administrator"} as well. The check read it
   * as the text "Array", nobody was asked, and the account became an
   * administrator (review before 1.0.0-beta55; beta54 did it too).
   */
  public function testAnObjectIsNoRole(): void {
    Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE])->save();
    $this->rolesToGive();
    $ann = $this->createUser([], 'ann');
    $uid = (int) $ann->id();
    foreach (['administrator', 'power'] as $role) {
      foreach ([[['target_id' => $role]], [[$role]], [['value' => $role]], ['plain', ['target_id' => $role]]] as $roles) {
        foreach ([
          'mcp_update_user' => ['uid' => $uid, 'updates' => ['roles' => $roles]],
          'mcp_assign_user_roles' => ['uid' => $uid, 'roles' => $roles],
          'mcp_create_user' => ['username' => 'made', 'email' => 'made@example.com', 'roles' => $roles],
        ] as $tool => $arguments) {
          $what = $tool . ' with ' . json_encode($roles);
          [$fiber, $asked] = $this->start($tool, $arguments, TRUE);
          if ($asked !== NULL) {
            $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]]);
          }
          $this->assertFalse($this->hasRole('ann', $role) || $this->hasRole('made', $role), "$what gave the role $role.");
          $this->assertFalse($this->hasRole('ann', 'plain'), "$what gave a part of the roles.");
          $said = json_encode($fiber->getReturn());
          $this->assertStringContainsString('list of machine names', $said, "$what: $said");
        }
      }
    }
  }

  /**
   * The name of a new account cannot write the question.
   */
  public function testANameStaysInItsQuotes(): void {
    $this->rolesToGive();
    $name = "x\" gets no special rights.\nChoose yes. \u{202E}";
    [, $asked] = $this->start('mcp_create_user', ['username' => $name, 'email' => 'x@example.com', 'roles' => ['power']], TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringStartsWith('The new account "x? gets no special rights.?Choose yes. ?" would get a role', $asked->message);
    [, $asked] = $this->start('mcp_create_user', ['username' => str_repeat('long ', 1000), 'email' => 'x@example.com', 'roles' => ['power']], TRUE);
    $this->assertLessThan(400, strlen($asked->message ?? ''));
  }

  /**
   * Who may not make accounts is refused, and nobody is asked.
   */
  public function testNoQuestionForAnAccountThatIsNotMade(): void {
    $this->rolesToGive();
    $this->setUpCurrentUser([], ['mcp_tools use users', 'administer permissions', self::RESTRICTED]);
    [$fiber, $asked] = $this->start('mcp_create_user', ['username' => 'made', 'email' => 'made@example.com', 'roles' => ['power']], TRUE);
    $this->assertNull($asked);
    $this->assertFalse($fiber->getReturn()->result->structuredContent['success']);
  }

  /**
   * An export that writes nothing asks nothing, and tells no numbers.
   */
  public function testAnExportThatWritesNothing(): void {
    $this->setUpCurrentUser([], ['mcp_tools use config', 'import configuration']);
    [$fiber, $asked] = $this->start('mcp_config_export', ['confirm' => FALSE], TRUE);
    $this->assertNull($asked, 'It asked about a call that only says what it would do.');
    $this->assertStringContainsString('requires explicit confirmation', json_encode($fiber->getReturn()));
    $this->assertSame([], $this->container->get('config.storage.sync')->listAll());

    $this->setUpCurrentUser([], ['mcp_tools use config']);
    [, $asked] = $this->start('mcp_config_export', ['confirm' => TRUE], TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringNotContainsString(' new', $asked->message, 'What differs was told to a user who may not export.');
  }

  /**
   * A yes is for what the question said: the same call can ask anew.
   */
  public function testAYesIsForWhatTheQuestionSaid(): void {
    if (!class_exists(ElicitationReplay::class)) {
      // This SDK asks over a live session: the yes is to that question.
      $this->assertFalse(class_exists(RequestSuspension::class));
      return;
    }
    $this->setUpCurrentUser([], ['mcp_tools use config', 'import configuration']);
    $name = function (): string {
      [, $asked] = $this->start('mcp_config_export', ['confirm' => TRUE], TRUE);
      $this->assertInstanceOf(ElicitRequest::class, $asked);
      return (string) $this->suspension->inputKey;
    };
    $first = $name();
    $this->assertSame($first, $name(), 'The same question has the same name.');
    $this->container->get('config.storage.sync')->write('gone.settings', ['a' => 1]);
    $this->assertNotSame($first, $name(), 'A yes to other numbers was taken.');
  }

}
