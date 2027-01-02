<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_approval\Kernel;

use Drupal\mcp_tools\Service\WhereUsed;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\mcp_tools\Service\AdminRoles;
use Drupal\mcp_tools\Service\ControlledAccounts;
use Drupal\mcp_tools_approval\Controller\ApprovalListController;
use Drupal\mcp_tools_approval\Form\DecideApprovalForm;
use Drupal\mcp_tools_approval\Service\ApprovalQueue;
use Drupal\node\Entity\NodeType;
use Drupal\tool\Tool\Invoker;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Server\Session\SessionInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

/**
 * A strong call that nobody could confirm waits for a person's approval.
 *
 * A new site refuses a strong call where nobody can be asked, and many
 * clients cannot ask their user. With this submodule the call waits
 * instead: a person approves it in Drupal, and the same call made again
 * runs, once (as Site Agent does for its own calls).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_approval')]
final class ApprovalQueueKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_structure', 'mcp_tools_approval', 'foreign_tool_test', 'approval_test_tools', 'mcp_tools_users'];

  /**
   * The user the calls run as.
   */
  private UserInterface $requester;

  /**
   * A person who may approve.
   */
  private UserInterface $approver;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installSchema('mcp_tools_approval', ['mcp_tools_approval']);
    $this->installConfig(['mcp_tools', 'user']);
    Role::create(['id' => 'builder', 'label' => 'Builder'])->save();
    Role::create(['id' => 'other', 'label' => 'Other'])->save();
    // uid 1 is neither of the two below.
    $this->createUser();
    $this->approver = $this->createUser(['approve mcp tool calls']);
    $this->requester = $this->setUpCurrentUser([], ['mcp_tools use structure', 'administer permissions', 'administer content types']);
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.read_only_mode', FALSE)
      ->set('access.config_only_mode', FALSE)
      ->set('access.confirm_destructive_tools', TRUE)
      ->save();
  }

  /**
   * One call through our server, from a client that cannot ask its user.
   *
   * @return array{0: bool, 1: string}
   *   Whether it ran, and what it said.
   */
  private function call(string $tool, array $arguments, bool $allTools = FALSE): array {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $handler = new ToolApiCallToolHandler(
      $this->container->get('plugin.manager.tool'),
      new NullLogger(),
      $allTools,
      'mcp_tools',
      new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()),
      NULL,
      $this->container->get('event_dispatcher'),
      NULL,
      $this->container->get('mcp_tools.access_manager'),
      $this->container->get('mcp_tools.tool_call_context'),
    );
    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnCallback(static fn(string $key, mixed $default = NULL) => $key === 'client_capabilities' ? [] : $default);
    $session->method('getId')->willReturn(Uuid::v4());
    $response = $handler->handle((new CallToolRequest($tool, $arguments))->withId(1), $session);
    $result = $response->result;
    $text = '';
    foreach ($result->content ?? [] as $content) {
      $text .= $content->text ?? '';
    }
    return [!($result->isError ?? FALSE) && ($result->structuredContent['success'] ?? TRUE) !== FALSE, $text];
  }

  /**
   * Whether the role is there, read from storage.
   */
  private function exists(string $role): bool {
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    return Role::load($role) !== NULL;
  }

  /**
   * The request's row.
   */
  private function row(int $id): array {
    return $this->container->get('mcp_tools_approval.gate')->load($id) ?? [];
  }

  /**
   * A person approves on the admin form.
   */
  private function approveOnTheForm(int $id, string $op = 'approve'): void {
    $current = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->approver);
    $state = (new FormState())->addBuildInfo('args', [(string) $id, $op]);
    $this->container->get('form_builder')->submitForm(DecideApprovalForm::class, $state);
    $this->assertSame([], $state->getErrors());
    $this->setCurrentUser($current);
  }

  /**
   * The call waits; approved, the same call runs, once.
   */
  public function testACallWaitsAndRunsOnceApproved(): void {
    [$ran, $said] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertFalse($ran, $said);
    $this->assertStringContainsString('approval request #1', $said);
    $this->assertStringContainsString('same call again', $said);
    $this->assertTrue($this->exists('builder'), 'The call ran before anyone approved it.');
    $this->assertSame('pending', $this->row(1)['status']);

    // Asked again before a decision: still the same request.
    [$ran, $said] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertFalse($ran);
    $this->assertStringContainsString('still waits as approval request #1', $said);

    $this->approveOnTheForm(1);
    $this->assertSame('approved', $this->row(1)['status']);
    $this->assertSame((int) $this->approver->id(), (int) $this->row(1)['decided_by']);

    [$ran, $said] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertTrue($ran, 'The approved call did not run: ' . $said);
    $this->assertFalse($this->exists('builder'));
    $this->assertSame('used', $this->row(1)['status']);
    // The tool's audit line says a person approved it in Drupal, and which
    // request, not that the client's user said yes.
    $lines = $this->container->get('database')->select('watchdog', 'w')->fields('w', ['variables'])->condition('variables', '%approved_in_drupal%', 'LIKE')->execute()->fetchCol();
    $this->assertNotEmpty($lines, 'No audit line says the call ran on an approval.');
    $this->assertStringNotContainsString('confirmed_by_user', implode(' ', $lines));

    // Once: the same call again is a new request.
    Role::create(['id' => 'builder', 'label' => 'Builder'])->save();
    [$ran, $said] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertFalse($ran, 'One approval ran two calls.');
    $this->assertStringContainsString('approval request #2', $said);
    $this->assertTrue($this->exists('builder'));
  }

  /**
   * Only the same call, by the same user, takes the approval.
   */
  public function testOnlyTheSameCallByTheSameUser(): void {
    $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->approveOnTheForm(1);

    [$ran] = $this->call('mcp_structure_delete_role', ['id' => 'other']);
    $this->assertFalse($ran, 'Another call took the approval of the first.');
    $this->assertTrue($this->exists('other'));

    $this->setCurrentUser($this->createUser(['mcp_tools use structure', 'administer permissions']));
    [$ran] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertFalse($ran, 'Another user took the approval.');
    $this->assertTrue($this->exists('builder'));

    $this->setCurrentUser($this->requester);
    [$ran, $said] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertTrue($ran, $said);
  }

  /**
   * A denial stands; an approval runs out.
   */
  public function testADenialStandsAndAnApprovalRunsOut(): void {
    $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->approveOnTheForm(1, 'deny');
    [$ran, $said] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertFalse($ran);
    $this->assertStringContainsString('denied', $said);
    $this->assertStringNotContainsString($this->approver->getAccountName(), $said, 'The agent was told who denied it.');
    $this->assertTrue($this->exists('builder'));

    $this->call('mcp_structure_delete_role', ['id' => 'other']);
    $this->approveOnTheForm(2);
    // A day later.
    $this->container->get('database')->update('mcp_tools_approval')->fields(['expires' => time() - 1])->condition('id', 2)->execute();
    [$ran, $said] = $this->call('mcp_structure_delete_role', ['id' => 'other']);
    $this->assertFalse($ran, 'An approval that ran out was taken.');
    $this->assertStringContainsString('approval request #3', $said);
    $this->assertTrue($this->exists('other'));
  }

  /**
   * The same on the way through the policy (Drupal AI, MCP Server).
   */
  public function testTheSameThroughThePolicy(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('mcp_structure_delete_role');
    $policy = $this->container->get('mcp_tools.tool_policy');
    $outcome = $policy->run($definition, ['id' => 'builder'], new Invoker('mcp_tools_ai'));
    $this->assertInstanceOf(ToolRefusal::class, $outcome);
    $this->assertStringContainsString('approval request #1', $outcome->message);
    $this->assertTrue($this->exists('builder'));

    $this->approveOnTheForm(1);
    $outcome = $this->container->get('mcp_tools.tool_policy')->run($definition, ['id' => 'builder'], new Invoker('mcp_tools_ai'));
    $this->assertNotInstanceOf(ToolRefusal::class, $outcome, $outcome instanceof ToolRefusal ? $outcome->message : '');
    $this->assertFalse($this->exists('builder'));
  }

  /**
   * The same call is one request, whichever way it comes in.
   *
   * An approval is for the reason a person read, so each way in has to word
   * it alike: two wordings gave up each other's request.
   */
  public function testOneRequestOnEveryWayIn(): void {
    $ways = [
      'our server' => fn(): string => $this->call('mcp_structure_delete_role', ['id' => 'builder'])[1],
      'the policy' => fn(): string => $this->container->get('mcp_tools.tool_policy')->run($this->container->get('plugin.manager.tool')->getDefinition('mcp_structure_delete_role'), ['id' => 'builder'], new Invoker('mcp_tools_ai'))->message,
      'the tool' => fn(): string => (string) $this->container->get('tool.runner')->run('mcp_structure_delete_role', ['id' => 'builder'], [], new Invoker('mcp_server'))->getResult()->getMessage(),
    ];
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    foreach ([...$ways, ...array_reverse($ways)] as $way => $call) {
      $this->assertStringContainsString('approval request #1', $call(), "By $way.");
    }
    foreach ($ways as $way => $call) {
      $this->assertStringContainsString('approval request #1', $call(), "By $way, after the others.");
    }
    $this->assertSame('pending', $this->row(1)['status']);
    $this->assertSame([], $this->row(2));
  }

  /**
   * Only a person with the permission decides, and no secret is kept.
   */
  public function testWhoDecidesAndWhatIsKept(): void {
    $access = $this->container->get('access_manager');
    $this->assertFalse($access->checkNamedRoute('mcp_tools_approval.list', [], $this->requester), 'The connection\'s own user reached the approvals.');
    $this->assertTrue($access->checkNamedRoute('mcp_tools_approval.list', [], $this->approver));
    $this->assertFalse($access->checkNamedRoute('mcp_tools_approval.decide', ['request' => 1, 'op' => 'approve'], $this->requester));

    $gate = $this->container->get('mcp_tools_approval.gate');
    $outcome = $gate->admit('mcp_structure_delete_role', ['id' => 'builder', 'password' => 'hunter2'], 'Why.');
    $row = $gate->load((int) $outcome->requestId);
    $this->assertStringNotContainsString('hunter2', (string) $row['arguments'], 'A secret of the arguments was kept.');
    $this->assertStringContainsString('builder', (string) $row['arguments']);
    $this->assertSame(64, strlen((string) $row['call_hash']));
  }

  /**
   * MCP Server's order: the door first, then its bridge runs the tool.
   *
   * mcp_tools_policy checks the door (the policy's admit()) before MCP
   * Server's bridge runs the tool, whose own check then takes the approval
   * the door let the call in with.
   */
  public function testTheDoorThenTheTool(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    // The door holds what it lets in until its POST is done.
    $this->container->get('mcp_tools.tool_call_context')->openDoor();
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('mcp_structure_delete_role');
    $this->assertNotNull($this->container->get('mcp_tools.tool_policy')->admit($definition, ['id' => 'builder']));
    $this->approveOnTheForm(1);
    $this->assertNull($this->container->get('mcp_tools.tool_policy')->admit($definition, ['id' => 'builder']), 'The door did not take the approval.');
    // MCP Server checks every call of a batch at the door before it runs
    // any: another call to the same tool is not confirmed by this one's
    // approval.
    $this->assertNotNull($this->container->get('mcp_tools.tool_policy')->admit($definition, ['id' => 'other']), 'Another call of the batch went in on the approval of the first.');
    // The tool's own check takes only the approval of its own call.
    $other = $this->container->get('tool.runner')->run('mcp_structure_delete_role', ['id' => 'other'], [], new Invoker('mcp_server'));
    $this->assertFalse($other->hasExecuted() && $other->getResult()->isSuccess(), 'Another call took the approval the door let the first in with.');
    $this->assertTrue($this->exists('other'));
    $ran = $this->container->get('tool.runner')->run('mcp_structure_delete_role', ['id' => 'builder'], [], new Invoker('mcp_server'));
    $this->assertTrue($ran->hasExecuted() && $ran->getResult()->isSuccess(), 'The tool refused a call the door let in: ' . $ran->getResult()->getMessage());
    $this->assertFalse($this->exists('builder'));
    // The tool took the approval it was let in with.
    $this->assertNull($this->container->get('mcp_tools.tool_call_context')->takeAdmitted('mcp_structure_delete_role', ['id' => 'builder']));
    $this->container->get('mcp_tools.tool_call_context')->closeDoor();
  }

  /**
   * A tool with an optional input, through the policy.
   *
   * Tool API gives the tool every input, its defaults filled in; the caller
   * sent only some. The approval, and the yes the door found, are for what
   * the caller sent, so the tool's own check must read that too.
   */
  public function testAToolWithADefaultThroughThePolicy(): void {
    $this->installEntitySchema('node');
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('mcp_structure_delete_content_type');
    $outcome = $this->container->get('mcp_tools.tool_policy')->run($definition, ['id' => 'article'], new Invoker('mcp_tools_ai'));
    $this->assertInstanceOf(ToolRefusal::class, $outcome);
    $this->assertStringContainsString('approval request #1', $outcome->message);

    $this->approveOnTheForm(1);
    $outcome = $this->container->get('mcp_tools.tool_policy')->run($definition, ['id' => 'article'], new Invoker('mcp_tools_ai'));
    $this->assertNotInstanceOf(ToolRefusal::class, $outcome, $outcome instanceof ToolRefusal ? $outcome->message : '');
    $this->assertTrue($outcome->hasExecuted() && $outcome->getResult()->isSuccess(), 'The tool refused the approved call: ' . $outcome->getResult()->getMessage());
    $this->container->get('entity_type.manager')->getStorage('node_type')->resetCache();
    $this->assertNull(NodeType::load('article'));
    $this->assertNull($this->row(2) ?: NULL, 'The tool opened a second request for the call the door let in.');
  }

  /**
   * An account the connection can log in as does not decide.
   *
   * A connection that made an account knows its password (or set its
   * address): an agent could log in there and approve its own call.
   */
  public function testAnAccountTheAgentCanLogInAsDoesNotDecide(): void {
    $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    ControlledAccounts::add((int) $this->approver->id());
    $current = $this->container->get('current_user')->getAccount();
    $this->setCurrentUser($this->approver);
    $state = (new FormState())->addBuildInfo('args', ['1', 'approve']);
    $this->container->get('form_builder')->submitForm(DecideApprovalForm::class, $state);
    $this->setCurrentUser($current);
    $this->assertSame('pending', $this->row(1)['status'], 'An account the agent can log in as approved a call.');
    $errors = array_map('strval', $this->container->get('messenger')->messagesByType('error'));
    $this->assertStringContainsString('can log in as it', implode(' ', $errors));
    [$ran] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertFalse($ran);
    $this->assertTrue($this->exists('builder'));
  }

  /**
   * The person reads the call as it will run, but for its secrets.
   */
  public function testWhatThePersonReads(): void {
    // The page dates the requests by the site's formats.
    $this->installConfig(['system']);
    $gate = $this->container->get('mcp_tools_approval.gate');
    $long = str_repeat('€', 30000);
    $outcome = $gate->admit('mcp_structure_delete_role', [
      'id' => 'builder',
      'password' => 'hunter2',
      'key' => 'nid',
      'field_mapping' => ['pass_x' => 'field_body', 'private_note' => 'shown'],
      'note' => "left\u{202E}right",
      'long' => $long,
    ], 'Why.');
    $shown = (string) $gate->load((int) $outcome->requestId)['arguments'];
    $this->assertStringNotContainsString('hunter2', $shown);
    $this->assertStringContainsString('"password": "[hidden secret: 7 bytes]"', $shown);
    $this->assertStringContainsString('"key": "nid"', $shown, 'A value the person approves was hidden.');
    $this->assertStringContainsString('"pass_x": "field_body"', $shown, 'A key the caller chose hid its value.');
    $this->assertStringContainsString('"private_note": "shown"', $shown);
    $this->assertStringContainsString('left\\u{202E}right', $shown, 'A character that reverses text was not shown by its code.');
    $this->assertStringNotContainsString("\u{202E}", $shown);
    $this->assertStringContainsString($long, $shown, 'The person did not get the whole call.');

    // What cannot be shown whole does not wait: nothing is approved unseen.
    $big = $gate->admit('mcp_structure_delete_role', ['id' => 'other', 'csv' => str_repeat('x', ApprovalQueue::SHOWN_BYTES)], 'Why.');
    $this->assertNull($big->requestId);
    $this->assertStringContainsString('too large', $big->message);
    $deep = 'v';
    for ($i = 0; $i < 70; $i++) {
      $deep = [$deep];
    }
    $this->assertNull($gate->admit('mcp_structure_delete_role', ['id' => 'other', 'd' => $deep], 'Why.')->requestId);
    $object = $gate->admit('mcp_structure_delete_role', ['id' => 'other', 'o' => new \stdClass()], 'Why.');
    $this->assertNull($object->requestId);
    $this->assertStringContainsString('cannot wait', $object->message);

    // The page escapes what the agent wrote.
    $gate->admit('mcp_structure_delete_role', ['id' => '<script>alert(1)</script>'], 'Why <img src=x onerror=alert(2)>.');
    $build = ApprovalListController::create($this->container)->list();
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    $this->assertStringNotContainsString('<img src=x', $html);
    $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
  }

  /**
   * A null for an input with a default, through the policy.
   *
   * Tool API keeps a marker for an input set to NULL and reads it as the
   * default: the caller sent nothing for it, and the approval is for that.
   */
  public function testAnExplicitNullThroughThePolicy(): void {
    $this->installEntitySchema('node');
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('mcp_structure_delete_content_type');
    $policy = $this->container->get('mcp_tools.tool_policy');
    $this->assertInstanceOf(ToolRefusal::class, $policy->run($definition, ['id' => 'article', 'force' => NULL], new Invoker('mcp_tools_ai')));
    $this->approveOnTheForm(1);
    $outcome = $policy->run($definition, ['id' => 'article', 'force' => NULL], new Invoker('mcp_tools_ai'));
    $this->assertNotInstanceOf(ToolRefusal::class, $outcome, $outcome instanceof ToolRefusal ? $outcome->message : '');
    $this->assertTrue($outcome->hasExecuted() && $outcome->getResult()->isSuccess(), 'The tool refused the approved call: ' . $outcome->getResult()->getMessage());
    $this->assertNull($this->row(2) ?: NULL, 'The tool opened a second request for the call the door let in.');
  }

  /**
   * One request per call, and a denial stands over an approval.
   */
  public function testOneRequestPerCallAndADenialWins(): void {
    $gate = $this->container->get('mcp_tools_approval.gate');
    $gate->admit('mcp_structure_delete_role', ['id' => 'builder'], 'Why.');
    $this->approveOnTheForm(1);
    // Two calls of one POST: the first takes the approval, the second
    // waits; the door refuses the POST and gives the approval back.
    $this->assertTrue($gate->admit('mcp_structure_delete_role', ['id' => 'builder'], 'Why.')->approved);
    $this->assertSame(2, $gate->admit('mcp_structure_delete_role', ['id' => 'builder'], 'Why.')->requestId);
    $gate->giveBack(1);
    $this->assertSame('approved', $this->row(1)['status']);
    $this->assertSame('expired', $this->row(2)['status'], 'A second request of the same call kept waiting beside its approval.');
    $taken = $gate->admit('mcp_structure_delete_role', ['id' => 'builder'], 'Why.');
    $this->assertTrue($taken->approved, 'The approval given back was shadowed.');
    $this->assertSame(1, $taken->requestId);

    // A denial and an approval of the same call: the denial stands.
    $gate->admit('mcp_structure_delete_role', ['id' => 'other'], 'Why.');
    $this->approveOnTheForm(3);
    $row = $this->row(3);
    unset($row['id']);
    $this->container->get('database')->insert('mcp_tools_approval')->fields(['status' => 'denied'] + $row)->execute();
    $outcome = $gate->admit('mcp_structure_delete_role', ['id' => 'other'], 'Why.');
    $this->assertFalse($outcome->approved, 'An approval was taken past a denial of the same call.');
    $this->assertStringContainsString('denied', $outcome->message);
  }

  /**
   * One user cannot fill the list.
   */
  public function testThePendingCap(): void {
    $gate = $this->container->get('mcp_tools_approval.gate');
    for ($i = 1; $i <= ApprovalQueue::PENDING_PER_USER; $i++) {
      $this->assertSame($i, $gate->admit('mcp_structure_delete_role', ['id' => "r$i"], 'Why.')->requestId);
    }
    $over = $gate->admit('mcp_structure_delete_role', ['id' => 'one_more'], 'Why.');
    $this->assertNull($over->requestId, 'More requests waited than one user may have.');
    $this->assertStringContainsString('the most there may be', $over->message);
  }

  /**
   * One API key does not fill the list for the others.
   */
  public function testThePendingCapIsEachKeysOwn(): void {
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $gate = $this->container->get('mcp_tools_approval.gate');
    $request->attributes->set('mcp_tools.client_id', 'remote_key:a');
    for ($i = 1; $i <= ApprovalQueue::PENDING_PER_USER; $i++) {
      $gate->admit('mcp_structure_delete_role', ['id' => "r$i"], 'Why.');
    }
    $this->assertNull($gate->admit('mcp_structure_delete_role', ['id' => 'one_more'], 'Why.')->requestId);
    $request->attributes->set('mcp_tools.client_id', 'remote_key:b');
    $this->assertNotNull($gate->admit('mcp_structure_delete_role', ['id' => 'one_more'], 'Why.')->requestId, 'Another key had no room left.');
  }

  /**
   * Over HTTP the client's key binds the approval.
   */
  public function testTheClientBindsTheApproval(): void {
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->attributes->set('mcp_tools.client_id', 'key-a');
    $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->approveOnTheForm(1);
    $request->attributes->set('mcp_tools.client_id', 'key-b');
    [$ran] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertFalse($ran, 'Another client of the same user took the approval.');
    $this->assertTrue($this->exists('builder'));
    $request->attributes->set('mcp_tools.client_id', 'key-a');
    [$ran, $said] = $this->call('mcp_structure_delete_role', ['id' => 'builder']);
    $this->assertTrue($ran, $said);
  }

  /**
   * An approval goes back when nothing ran, and only then.
   */
  public function testAnApprovalGoesBackOnlyWhenNothingRan(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $policy = $this->container->get('mcp_tools.tool_policy');
    $role = $this->container->get('plugin.manager.tool')->getDefinition('mcp_structure_delete_role');

    // Tool API refuses the input before the tool: it goes back.
    $policy->run($role, ['id' => 'builder', 'no_such_input' => 1], new Invoker('mcp_tools_ai'));
    $this->approveOnTheForm(1);
    $outcome = $policy->run($role, ['id' => 'builder', 'no_such_input' => 1], new Invoker('mcp_tools_ai'));
    $this->assertFalse($outcome instanceof ToolRefusal || $outcome->hasExecuted(), 'Tool API ran a call with an input the tool does not have, or it was refused: ' . ($outcome instanceof ToolRefusal ? "$outcome->reason: $outcome->message" : 'it ran'));
    $this->assertSame('approved', $this->row(1)['status'], 'A call Tool API refused before the tool spent its approval.');

    // The tool ran and failed: it is spent.
    $policy->run($role, ['id' => 'no_such_role'], new Invoker('mcp_tools_ai'));
    $this->approveOnTheForm(2);
    $outcome = $policy->run($role, ['id' => 'no_such_role'], new Invoker('mcp_tools_ai'));
    $this->assertTrue(!$outcome instanceof ToolRefusal && $outcome->hasExecuted(), 'The tool did not run.');
    $this->assertSame('used', $this->row(2)['status'], 'A call that ran got its approval back.');

    // Refused by a step after the yes (the write limit): it goes back.
    $delete = $this->container->get('plugin.manager.tool')->getDefinition('foreign_test_delete');
    $write = $this->container->get('plugin.manager.tool')->getDefinition('foreign_test_write');
    $state = $this->container->get('state');
    $state->set('foreign_tool_test.wrote', TRUE);
    $policy->run($delete, [], new Invoker('mcp_tools_ai'));
    $this->approveOnTheForm(3);
    // Fresh counters: a new site has limits on, so the calls above counted.
    $this->container->get('mcp_tools.rate_limiter')->resetLimits();
    $this->config('mcp_tools.settings')->set('rate_limiting.enabled', TRUE)->set('rate_limiting.max_writes_per_minute', 1)->save();
    $this->assertNotInstanceOf(ToolRefusal::class, $policy->run($write, [], new Invoker('mcp_tools_ai')));
    $state->set('foreign_tool_test.wrote', TRUE);
    $limited = $policy->run($delete, [], new Invoker('mcp_tools_ai'));
    $this->assertInstanceOf(ToolRefusal::class, $limited);
    $this->assertSame(ToolRefusal::LIMIT, $limited->reason);
    $this->assertSame('approved', $this->row(3)['status'], 'A call the limit refused spent its approval.');
    $this->container->get('mcp_tools.rate_limiter')->resetLimits();
    $ran = $policy->run($delete, [], new Invoker('mcp_tools_ai'));
    $this->assertNotInstanceOf(ToolRefusal::class, $ran, $ran instanceof ToolRefusal ? $ran->message : '');
    $this->assertSame('used', $this->row(3)['status']);
  }

  /**
   * Cron takes away what ended, when no call comes.
   */
  public function testCronPrunes(): void {
    $gate = $this->container->get('mcp_tools_approval.gate');
    $old = (int) $gate->admit('mcp_structure_delete_role', ['id' => 'builder'], 'Why.')->requestId;
    $this->container->get('database')->update('mcp_tools_approval')
      ->fields(['status' => 'used', 'created' => time() - (ApprovalQueue::KEEP_DAYS + 1) * 86400])
      ->condition('id', $old)->execute();
    $this->container->get('module_handler')->invoke('mcp_tools_approval', 'cron');
    $this->assertNull($gate->load($old), 'Cron left an ended request beyond the days it is kept.');
  }

  /**
   * A role that approves is not given through MCP, and the pages take a
   * browser login only.
   *
   * An agent that registered an account on the site, and activated it
   * through MCP, would otherwise give it the approver role and approve its
   * own calls; with a bearer token it would not need a browser at all.
   */
  public function testTheApproverRoleAndThePages(): void {
    Role::create(['id' => 'approver', 'label' => 'Approver'])->grantPermission('approve mcp tool calls')->save();
    $this->assertTrue(AdminRoles::isAdmin($this->container->get('entity_type.manager'), 'approver'));
    $this->assertTrue($this->container->get('mcp_tools_users.user')->isRoleBlocked('approver'), 'The approver role can be given through MCP.');
    $this->assertFalse(AdminRoles::isAdmin($this->container->get('entity_type.manager'), 'builder'));
    $routes = $this->container->get('router.route_provider');
    foreach (['mcp_tools_approval.list', 'mcp_tools_approval.decide'] as $name) {
      $this->assertSame(['cookie'], $routes->getRouteByName($name)->getOption('_auth'), "$name takes another login than a browser's.");
    }
  }

  /**
   * A call that carries an entity does not wait: a person cannot check it.
   */
  public function testACallWithAnEntityDoesNotWait(): void {
    // Through our server, by handle.
    $this->container->get('state')->delete('approval_test_tools.ran');
    [$ran, $said] = $this->call('approval_test_delete_entity', ['entity' => 'handle:0f0e0d0c'], TRUE);
    $this->assertFalse($ran);
    $this->assertStringNotContainsString('approval request', $said, 'A call that names an entity by handle waited for a person.');
    $this->assertNull($this->row(1) ?: NULL);
    $this->assertFalse((bool) $this->container->get('state')->get('approval_test_tools.ran'));
    // Through the gate, as an entity.
    $outcome = $this->container->get('mcp_tools_approval.gate')->admit('mcp_structure_delete_role', ['role' => Role::load('builder')], 'Why.');
    $this->assertNull($outcome->requestId);
    $this->assertStringContainsString('cannot wait', $outcome->message);
  }

  /**
   * Secrets by other spellings are hidden, whole, and not much of them.
   */
  public function testSecretsByOtherSpellings(): void {
    $gate = $this->container->get('mcp_tools_approval.gate');
    $outcome = $gate->admit('mcp_structure_delete_role', [
      'id' => 'builder',
      'accessToken' => 'tok-1',
      'clientSecret' => 'cs-2',
      'x-api-key' => 'xk-3',
      'password_confirm' => 'pc-4',
      'aws_secret_access_key' => 'aws-5',
      'api_key' => ['sk-6', 'sk-7'],
      'token' => TRUE,
      'pass_x' => 'field_body',
      'note' => "a\u{061C}b\u{E0041}c\u{3164}d\u{00AD}e",
    ], "Why \u{202E}reversed.");
    $row = $gate->load((int) $outcome->requestId);
    $shown = (string) $row['arguments'];
    foreach (['tok-1', 'cs-2', 'xk-3', 'pc-4', 'aws-5', 'sk-6', 'sk-7'] as $secret) {
      $this->assertStringNotContainsString($secret, $shown, "The secret $secret was kept and shown.");
    }
    $this->assertStringContainsString('"token": true', $shown, 'A boolean was hidden as a secret.');
    $this->assertStringContainsString('"pass_x": "field_body"', $shown);
    $this->assertStringContainsString('a\\u{061C}b\\u{E0041}c\\u{3164}d\\u{00AD}e', $shown);
    $this->assertStringContainsString('\\u{202E}', (string) $row['reason'], 'The reason showed a character that reverses text.');
    // Much hidden is a call a person would approve unseen.
    $hiding = $gate->admit('mcp_structure_delete_role', ['id' => 'other', 'token' => str_repeat('a', ApprovalQueue::HIDDEN_BYTES + 1)], 'Why.');
    $this->assertNull($hiding->requestId, 'A call that hides more than a secret waited for a person.');
  }

  /**
   * Our server gives back an approval Tool API refused before the tool.
   */
  public function testOurServerGivesAnApprovalBack(): void {
    $state = $this->container->get('state');
    // An optional entity left empty: our server drops it from the values
    // the policy runs with, so the arguments it was approved by differ.
    $this->call('approval_test_guarded_delete', ['name' => 'x', 'near' => ''], TRUE);
    $this->approveOnTheForm(1);
    // The tool's own access check, which Tool API asks before the tool
    // runs, says no: nothing ran.
    $state->set('approval_test_tools.forbid', TRUE);
    [$ran] = $this->call('approval_test_guarded_delete', ['name' => 'x', 'near' => ''], TRUE);
    $this->assertFalse($ran);
    $this->assertFalse((bool) $state->get('approval_test_tools.ran'));
    $this->assertSame('approved', $this->row(1)['status'], 'A call Tool API refused before the tool spent its approval.');
    $gaveBack = $this->container->get('database')->select('watchdog', 'w')->fields('w', ['variables'])->condition('variables', '%give_back_approval%', 'LIKE')->execute()->fetchCol();
    $this->assertNotEmpty($gaveBack, 'The approval was never taken, so nothing was given back.');
    $state->delete('approval_test_tools.forbid');
    [$ran, $said] = $this->call('approval_test_guarded_delete', ['name' => 'x', 'near' => ''], TRUE);
    $this->assertTrue($ran, $said);
    $this->assertSame('used', $this->row(1)['status']);
  }

  /**
   * The approval a tool took is a yes for that call, not for the tool.
   */
  public function testAnApprovalIsForItsCallAlone(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $context = $this->container->get('mcp_tools.tool_call_context');
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('mcp_structure_delete_role');
    $policy = $this->container->get('mcp_tools.tool_policy');
    $policy->admit($definition, ['id' => 'builder']);
    $this->approveOnTheForm(1);
    // One call around both, as a caller that holds its own may have.
    $context->enter();
    $context->openDoor();
    $this->assertNull($policy->admit($definition, ['id' => 'builder']));
    $ran = $this->container->get('tool.runner')->run('mcp_structure_delete_role', ['id' => 'builder'], [], new Invoker('mcp_server'));
    $this->assertTrue($ran->hasExecuted() && $ran->getResult()->isSuccess(), (string) $ran->getResult()->getMessage());
    $other = $this->container->get('tool.runner')->run('mcp_structure_delete_role', ['id' => 'other'], [], new Invoker('mcp_server'));
    $context->closeDoor();
    $context->leave();
    $this->assertFalse($other->hasExecuted() && $other->getResult()->isSuccess(), 'One approval let another call of the tool run.');
    $this->assertTrue($this->exists('other'));
  }

  /**
   * A tool of another module: an input refusal does not give it back.
   */
  public function testAnotherModulesToolKeepsItsApprovalSpentOnInput(): void {
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $policy = $this->container->get('mcp_tools.tool_policy');
    $delete = $this->container->get('plugin.manager.tool')->getDefinition('foreign_test_delete');
    $policy->run($delete, ['no_such_input' => 1], new Invoker('mcp_tools_ai'));
    $this->approveOnTheForm(1);
    $outcome = $policy->run($delete, ['no_such_input' => 1], new Invoker('mcp_tools_ai'));
    $this->assertFalse($outcome instanceof ToolRefusal || $outcome->hasExecuted());
    $this->assertSame('used', $this->row(1)['status'], 'A tool of another module got its approval back on an input failure.');
  }

  /**
   * Anonymous callers are bound by their address too.
   */
  public function testAnonymousCallersByAddress(): void {
    $this->setCurrentUser(User::getAnonymousUser());
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $gate = $this->container->get('mcp_tools_approval.gate');
    $request->server->set('REMOTE_ADDR', '192.0.2.1');
    $gate->admit('mcp_structure_delete_role', ['id' => 'builder'], 'Why.');
    $this->approveOnTheForm(1);
    $this->setCurrentUser(User::getAnonymousUser());
    $request->server->set('REMOTE_ADDR', '192.0.2.2');
    $this->assertFalse($gate->admit('mcp_structure_delete_role', ['id' => 'builder'], 'Why.')->approved, 'Another anonymous caller took the approval.');
    $request->server->set('REMOTE_ADDR', '192.0.2.1');
    $this->assertTrue($gate->admit('mcp_structure_delete_role', ['id' => 'builder'], 'Why.')->approved);
  }

  /**
   * An approval is for what the person read: other facts wait again.
   */
  public function testAnApprovalIsForWhatWasRead(): void {
    $gate = $this->container->get('mcp_tools_approval.gate');
    $this->assertSame(1, $gate->admit('mcp_config_export', ['confirm' => TRUE], '1 changed.')->requestId);
    $this->approveOnTheForm(1);
    $outcome = $gate->admit('mcp_config_export', ['confirm' => TRUE], '500 changed.');
    $this->assertFalse($outcome->approved, 'A person approved 1 change, and 500 were let through.');
    $this->assertSame(2, $outcome->requestId);
    $this->assertSame('expired', $this->row(1)['status']);
    $this->assertStringContainsString('500 changed.', $this->row(2)['reason']);

    // One that still waits shows what is true now, and a denial stands.
    $this->assertSame(3, $gate->admit('mcp_config_export', ['confirm' => TRUE], '501 changed.')->requestId);
    $this->assertSame('expired', $this->row(2)['status']);
    $this->approveOnTheForm(3);
    $this->assertTrue($gate->admit('mcp_config_export', ['confirm' => TRUE], '501 changed.')->approved);
    $this->assertSame(4, $gate->admit('mcp_config_export', ['confirm' => TRUE], '1 changed.')->requestId);
    $this->approveOnTheForm(4, 'deny');
    $this->assertStringContainsString('denied this call', $gate->admit('mcp_config_export', ['confirm' => TRUE], '2 changed.')->message);
  }

  /**
   * A reason that is too long says so, and what is cut off still counts.
   *
   * It was cut at 4000 characters without a word: a person approved a recipe
   * and could not know that its worst change came after that.
   */
  public function testALongReasonSaysThatItIsCut(): void {
    $gate = $this->container->get('mcp_tools_approval.gate');
    $admit = static fn(string $why) => $gate->admit('mcp_recipes_apply', ['recipe_name' => 'long'], $why);
    // What was cut before is there to read.
    $this->assertSame(1, $admit(str_repeat('a', 5000) . ' the role "builder" (an administrator role)')->requestId);
    $this->assertStringEndsWith('the role "builder" (an administrator role)', $this->row(1)['reason']);

    $long = str_repeat('é', 20000);
    $this->assertSame(2, $admit($long . ' the role "a"')->requestId);
    $this->assertStringContainsString('This is not all: 8013 more characters do not fit here', $this->row(2)['reason']);
    $this->approveOnTheForm(2);
    $this->assertFalse($admit($long . ' the role "b"')->approved, 'The change after the cut was another one than the person approved.');
    $this->assertSame('expired', $this->row(2)['status']);
    $this->approveOnTheForm(3);
    $this->assertTrue($admit($long . ' the role "b"')->approved);

    // Characters that cannot be seen are spelled out, and the text still fits
    // a text column of MySQL.
    $this->assertSame(4, $admit(str_repeat("\u{E0100}", 20000))->requestId);
    $this->assertLessThan(65535, strlen($this->row(4)['reason']));
  }

  /**
   * An approval outlasts a minute in which nothing can be looked up.
   *
   * The question before a delete is a search with a limit of its own. Past
   * it the reason read otherwise, and each of many approved deletes gave up
   * its approval and waited again.
   */
  public function testAnApprovalOutlastsALimitedLookup(): void {
    $gate = $this->container->get('mcp_tools_approval.gate');
    $facts = "This deletes 'A page' (node 5). 2 pieces of content use it.";
    $limited = "This deletes 'A page' (node 5). " . WhereUsed::NOT_NOW;
    $admit = static fn(string $why) => $gate->admit('mcp_delete_content', ['nid' => 5], $why);

    // Nothing to read is nothing to approve: no request is made of it.
    $outcome = $admit($limited);
    $this->assertFalse($outcome->approved);
    $this->assertNull($outcome->requestId);
    $this->assertStringContainsString('again in a minute', $outcome->message);
    $this->assertSame(1, $admit($facts)->requestId);
    $admit($limited);
    $this->assertSame('pending', $this->row(1)['status']);

    $this->approveOnTheForm(1);
    $this->assertFalse($admit($limited)->approved, 'It ran, and nobody knew what uses the page by now.');
    $this->assertSame('approved', $this->row(1)['status']);
    $this->assertTrue($admit($facts)->approved);

    // The sentence in a title is a title.
    $this->assertSame(2, $gate->admit('mcp_delete_content', ['nid' => 6], "This deletes '" . WhereUsed::NOT_NOW . "' (node 6).")->requestId);
  }

}
