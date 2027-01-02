<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_recipes\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Form\FormState;
use Drupal\Core\Recipe\Recipe;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Form\SettingsForm;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\mcp_tools\Policy\ToolRefusal;
use Drupal\mcp_tools\Service\SaveRefusedException;
use Drupal\mcp_tools_recipes\Plugin\tool\Tool\ApplyRecipe;
use Drupal\mcp_tools_recipes\Service\AccessGuard;
use Drupal\mcp_tools_recipes\Service\RecipeAccess;
use Drupal\mcp_tools_recipes\Service\RecipesService;
use Drupal\Tests\mcp_tools\Traits\SdkSuspensionTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\tool\Tool\Invoker;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Mcp\Schema\JsonRpc\Response;
use Mcp\Schema\Request\CallToolRequest;
use Mcp\Schema\Request\ElicitRequest;
use Mcp\Server\Session\SessionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\Uid\Uuid;

/**
 * A person is asked before a recipe changes access, whoever wrote it.
 *
 * Only a recipe written through MCP was asked about. One that was on the
 * server already could make the role of the connection's own user an
 * administrator role, and nobody was asked (review of 2027-01-01). The
 * choice to ask is a person's: no tool and no recipe changes it.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_recipes')]
final class RecipeAccessKernelTest extends KernelTestBase {

  use SdkSuspensionTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_recipes'];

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
    $this->installEntitySchema('node');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools', 'user', 'filter']);
    Role::create(['id' => 'builder', 'label' => 'Builder'])->save();
    $this->createUser();
    $this->setUpCurrentUser([], ['mcp_tools use recipes', 'administer modules', 'administer site configuration']);
    // A site that does not insist on a yes for other strong calls: what is
    // refused here is refused on every site.
    $this->config('mcp_tools.settings')
      ->set('access.allowed_scopes', ['read', 'write', 'admin'])
      ->set('access.confirm_destructive_tools', FALSE)
      ->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->recipeRoot = sys_get_temp_dir() . '/mcp_tools_access_' . bin2hex(random_bytes(8));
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
      permissions: $this->container->get('user.permissions'),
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
   * Puts a recipe on the server, as a person does: without the note.
   */
  private function put(string $name, array $recipe, array $files = []): void {
    $folder = $this->recipeRoot . '/recipes/' . $name;
    mkdir($folder, 0755, TRUE);
    file_put_contents($folder . '/recipe.yml', Yaml::encode(['name' => $name, 'type' => 'Site'] + $recipe));
    foreach ($files as $file => $data) {
      is_dir(dirname("$folder/$file")) || mkdir(dirname("$folder/$file"), 0755, TRUE);
      file_put_contents("$folder/$file", Yaml::encode($data));
    }
  }

  /**
   * Starts an apply in a fiber, as the SDK does.
   *
   * @return array{0: \Fiber, 1: object|null}
   *   The fiber, and the question, or NULL when nobody was asked.
   */
  private function apply(string $recipe, bool $clientCanAsk, array $inputs = []): array {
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
      static fn(string $key, mixed $default = NULL) => $key === 'client_capabilities' ? ($clientCanAsk ? ['elicitation' => []] : []) : $default,
    );
    $session->method('getId')->willReturn(Uuid::v4());
    $request = (new CallToolRequest('mcp_recipes_apply', ['recipe_name' => $recipe] + ($inputs === [] ? [] : ['inputs' => $inputs])))->withId(1);
    $fiber = new \Fiber(static fn() => $handler->handle($request, $session));
    $value = $fiber->start();
    while (!$fiber->isTerminated() && $this->suspendedRequest($value) === NULL) {
      $value = $fiber->resume();
    }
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
   * A role as it is stored.
   */
  private function role(string $id): ?Role {
    $this->container->get('entity_type.manager')->getStorage('user_role')->resetCache();
    return Role::load($id);
  }

  /**
   * The recipe this is about: the connection's role becomes administrator.
   */
  private const TAKEOVER = ['config' => ['actions' => ['user.role.builder' => ['setProperties' => ['is_admin' => TRUE]]]]];

  /**
   * Asked where the client can ask; a no runs nothing, a yes runs it.
   */
  public function testARecipeOfAPersonIsAskedAbout(): void {
    $this->put('takeover', self::TAKEOVER);

    [$fiber, $asked] = $this->apply('takeover', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked, 'Nobody was asked before a recipe made an administrator role.');
    $this->assertStringContainsString('the role "builder"', $asked->message);
    $this->assertStringContainsString('is_admin', $asked->message);
    $this->assertStringNotContainsString('no person has reviewed', $asked->message);
    $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => FALSE]]);
    $this->assertFalse($this->role('builder')->isAdmin(), 'The recipe ran after a no.');

    [$fiber] = $this->apply('takeover', TRUE);
    $response = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]]);
    $this->assertTrue($response->result->structuredContent['success'], json_encode($response->result->structuredContent));
    $this->assertTrue($this->role('builder')->isAdmin());
  }

  /**
   * Refused where nobody can be asked, on every way in.
   *
   * The site does not insist on a yes for other strong calls.
   */
  public function testWhereNobodyCanBeAskedItIsRefused(): void {
    $this->put('takeover', self::TAKEOVER);

    [$fiber, $asked] = $this->apply('takeover', FALSE);
    $this->assertNull($asked);
    $result = $fiber->getReturn()->result;
    $this->assertSame('CONFIRMATION_REQUIRED', $result->structuredContent['error_code'] ?? NULL, json_encode($result->structuredContent));
    $this->assertFalse($this->role('builder')->isAdmin());

    // Through the policy: Drupal AI, MCP Server with mcp_tools_policy.
    $definition = $this->container->get('plugin.manager.tool')->getDefinition('mcp_recipes_apply');
    $outcome = $this->container->get('mcp_tools.tool_policy')->run($definition, ['recipe_name' => 'takeover'], new Invoker('mcp_tools_ai'));
    $this->assertInstanceOf(ToolRefusal::class, $outcome);
    $this->assertFalse($this->role('builder')->isAdmin());

    // Past the policy, by Tool API's own runner: the tool holds it itself.
    $invocation = $this->container->get('mcp_tools.tool_policy')->run($definition, ['recipe_name' => 'takeover'], new Invoker('another_agent'), FALSE);
    $this->assertFalse($invocation->getResult()->isSuccess(), (string) $invocation->getResult()->getMessage());
    $this->assertFalse($this->role('builder')->isAdmin(), 'A caller that asked nobody made an administrator role.');
  }

  /**
   * Every way a recipe can change access is seen.
   */
  #[DataProvider('accessRecipes')]
  public function testWhatCountsAsAccess(array $recipes, string $named): void {
    foreach ($recipes as $name => [$recipe, $files]) {
      $this->put($name, $recipe, $files);
    }
    [$fiber, $asked] = $this->apply('it', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked, 'Nobody was asked: ' . ($fiber->isTerminated() ? json_encode($fiber->getReturn()->result->structuredContent) : ''));
    $this->assertStringContainsString($named, $asked->message);
  }

  /**
   * The ways, each as the recipes to put there and what the question names.
   */
  public static function accessRecipes(): array {
    $actions = static fn(array $actions): array => ['it' => [['config' => ['actions' => $actions]], []]];
    $role = ['langcode' => 'en', 'status' => TRUE, 'dependencies' => [], 'id' => 'helper', 'label' => 'Helper', 'weight' => 5, 'is_admin' => TRUE, 'permissions' => []];
    $uuid = '0b7e8a5c-4d1e-4c8a-9a3b-2f6d1e0c9b71';
    $file = static fn(array $fields): array => [
      'it' => [
        [],
        [
          "content/file/$uuid.yml" => [
            '_meta' => ['version' => '1.0', 'entity_type' => 'file', 'uuid' => $uuid, 'default_langcode' => 'en'],
            'default' => $fields,
          ],
        ],
      ],
    ];
    return [
      'a permission' => [$actions(['user.role.builder' => ['grantPermission' => 'access user profiles']]), 'access user profiles'],
      'only if the role is there' => [$actions(['?user.role.builder' => ['grantPermission' => 'access user profiles']]), 'the role "builder"'],
      'every role' => [$actions(['user.role.*' => ['grantPermission' => 'access user profiles']]), 'the role "*"'],
      'a new role' => [$actions(['user.role.helper' => ['createIfNotExists' => ['label' => 'Helper', 'is_admin' => TRUE]]]), 'the role "helper"'],
      'a role in its config folder' => [['it' => [[], ['config/user.role.helper.yml' => $role]]], 'the role "helper"'],
      'a role for each bundle' => [$actions(['node.type.*' => ['createForEach' => ['user.role.%bundle_editor' => ['label' => 'Editor', 'is_admin' => TRUE]]]]), 'the role "%bundle_editor"'],
      'a role named by an input' => [
        [
          'it' => [
            [
              'input' => ['who' => ['data_type' => 'string', 'description' => 'The role.', 'default' => ['source' => 'value', 'value' => 'builder']]],
              'config' => ['actions' => ['user.role.${who}' => ['grantPermission' => 'access user profiles']]],
            ],
            [],
          ],
        ],
        'the role "${who}"',
      ],
      'a text format for a role' => [
        $actions(['filter.format.open' => ['createIfNotExists' => ['name' => 'Open', 'roles' => ['anonymous']]]]),
        'the text format "filter.format.open"',
      ],
      'the settings of MCP Tools' => [$actions(['mcp_tools.settings' => ['simpleConfigUpdate' => ['access.confirm_destructive_tools' => FALSE]]]), 'the settings of MCP Tools'],
      'an account' => [
        [
          'it' => [
            [],
            [
              "content/user/$uuid.yml" => [
                '_meta' => ['version' => '1.0', 'entity_type' => 'user', 'uuid' => $uuid, 'default_langcode' => 'en'],
                'default' => ['name' => [['value' => 'from_recipe']], 'roles' => [['target_id' => 'builder']]],
              ],
            ],
          ],
        ],
        'from_recipe',
      ],
      'a role of the Group module' => [
        ['it' => [[], ['config/group.role.class-teacher.yml' => ['id' => 'class-teacher', 'admin' => TRUE, 'permissions' => []]]]],
        'the group role "class-teacher" (an administrator role)',
      ],
      'a membership of a group' => [
        [
          'it' => [
            [],
            [
              "content/group_relationship/$uuid.yml" => [
                '_meta' => ['version' => '1.0', 'entity_type' => 'group_relationship', 'uuid' => $uuid, 'default_langcode' => 'en'],
                'default' => ['entity_id' => [['target_id' => 1]], 'group_roles' => [['target_id' => 'class-teacher']]],
              ],
            ],
          ],
        ],
        'it brings the group membership or content of a group {"entity_id":[{"target_id":1}],"group_roles":[{"target_id":"class-teacher"}]}',
      ],
      // Drupal takes the question mark off both ends.
      'a question mark at both ends' => [$actions(['?user.settings?' => ['simpleConfigUpdate' => ['register' => 'visitors']]]), 'who can register an account'],
      'the settings of MCP Tools, named in part by an input' => [
        [
          'it' => [
            [
              'input' => ['what' => ['data_type' => 'string', 'description' => 'Which.', 'default' => ['source' => 'value', 'value' => 'tools.settings']]],
              'config' => ['actions' => ['?mcp_${what}' => ['simpleConfigUpdate' => ['access.audit_logging' => FALSE]]]],
            ],
            [],
          ],
        ],
        'the settings of MCP Tools',
      ],
      'a text format that is there' => [
        $actions(['filter.format.plain_text' => ['setFilterConfig' => ['instance_id' => 'filter_html_escape', 'configuration' => ['status' => FALSE]]]]),
        'the text format "filter.format.plain_text"',
      ],
      'who may see what a webform got' => [
        $actions(['?webform.webform.contact' => ['setProperties' => ['access' => ['view_any' => ['roles' => ['authenticated']]]]]]),
        'who may use the webform',
      ],
      'a group and its owner' => [
        [
          'it' => [
            [],
            [
              "content/group/$uuid.yml" => [
                '_meta' => ['version' => '1.0', 'entity_type' => 'group', 'uuid' => $uuid, 'default_langcode' => 'en'],
                'default' => ['label' => [['value' => 'Staff']], 'uid' => [['target_id' => 1]]],
              ],
            ],
          ],
        ],
        'it brings the group, and its owner as a member {"label":[{"value":"Staff"}],"uid":[{"target_id":1}]}',
      ],
      'a file outside the file folders' => [
        [
          'it' => [
            [],
            [
              "content/file/$uuid.yml" => [
                '_meta' => ['version' => '1.0', 'entity_type' => 'file', 'uuid' => $uuid, 'default_langcode' => 'en'],
                'default' => ['uri' => [['value' => 'sites/default/page.php']]],
              ],
            ],
          ],
        ],
        'it writes the file "sites/default/page.php"',
      ],
      // This site has no private folder: PHP takes it for a plain path.
      'a file in a private folder that is not there' => [$file(['uri' => [['value' => 'private://a/page.txt']]]), 'it writes the file "private://a/page.txt"'],
      'a file that leaves the file folder' => [$file(['uri' => [['value' => 'public://../../modules/page.module']]]), 'it writes the file "public://../../modules/page.module"'],
      'a file that a server could run' => [$file(['uri' => [['value' => 'public://page.php']]]), 'it writes the file "public://page.php"'],
      // Drupal takes the slash off and writes page.php.
      'a file that a server could run, with a slash after it' => [$file(['uri' => [['value' => 'public://page.php/']]]), 'it writes the file "public://page.php/"'],
      'a file that a server could run, with a backslash after it' => [$file(['uri' => [['value' => 'public://page.php\\']]]), 'it writes the file "public://page.php\\\\"'],
      'a file that a server could run, with a space after it' => [$file(['uri' => [['value' => 'public://page.php ']]]), 'it writes the file "public://page.php "'],
      'a file that tells the server what to run' => [$file(['uri' => [['value' => 'public://a/.htaccess']]]), 'it writes the file "public://a/.htaccess"'],
      'a file without a place' => [$file(['filename' => [['value' => 'page.txt']]]), 'it brings a file and does not say where that goes'],
      'a file with its place under another name' => [$file(['uri' => [['url' => 'public://page.txt']]]), 'it brings a file and does not say where that goes'],
      'the place every new file gets' => [
        $actions(['core.base_field_override.file.file.uri' => ['createIfNotExists' => ['default_value' => [['value' => 'modules/page.module']]]]]),
        'the defaults of every new file',
      ],
      'the roles every new account gets' => [
        $actions(['core.base_field_override.user.user.roles' => ['createIfNotExists' => ['default_value' => [['target_id' => 'builder']]]]]),
        'the defaults of every new user account',
      ],
      // Drupal writes a translation's fields over the others.
      'a file outside the file folders, in a translation' => [
        [
          'it' => [
            [],
            [
              "content/file/$uuid.yml" => [
                '_meta' => ['version' => '1.0', 'entity_type' => 'file', 'uuid' => $uuid, 'default_langcode' => 'zz'],
                'default' => ['uri' => [['value' => 'public://page.php']]],
                'translations' => ['en' => ['uri' => [['value' => 'modules/custom/page.php']]]],
              ],
            ],
          ],
        ],
        'it writes the file "modules/custom/page.php"',
      ],
      'the roles of an account, in a translation' => [
        [
          'it' => [
            [],
            [
              "content/user/$uuid.yml" => [
                '_meta' => ['version' => '1.0', 'entity_type' => 'user', 'uuid' => $uuid, 'default_langcode' => 'zz'],
                'default' => ['name' => [['value' => 'helper']]],
                'translations' => ['en' => ['roles' => [['target_id' => 'builder']]]],
              ],
            ],
          ],
        ],
        'and as "en" {"roles":[{"target_id":"builder"}]}',
      ],
      // MySQL writes these three to the row of the usual name.
      'a role in other letters' => [['it' => [['config' => ['strict' => FALSE]], ['config/user.Role.builder.yml' => ['id' => 'builder'] + $role]]], 'the role "builder"'],
      'the settings of MCP Tools in other letters' => [
        ['it' => [['config' => ['strict' => FALSE]], ['config/Mcp_Tools.settings.yml' => ['mode' => 'development']]]],
        'the settings of MCP Tools',
      ],
      'the installed modules, with a space' => [
        ['it' => [['config' => ['strict' => FALSE]], ['config/core.extension .yml' => ['module' => ['ban' => 0]]]]],
        'the list of installed modules',
      ],
      'who can register' => [$actions(['user.settings' => ['simpleConfigUpdate' => ['register' => 'visitors']]]), 'who can register an account'],
      'an OAuth client within other content' => [
        [
          'it' => [
            [],
            [
              "content/node/$uuid.yml" => [
                '_meta' => ['version' => '1.0', 'entity_type' => 'node', 'uuid' => $uuid, 'bundle' => 'page', 'default_langcode' => 'en'],
                'default' => [
                  'title' => [['value' => 'A page']],
                  'field_any' => [
                    [
                      'entity' => [
                        '_meta' => ['version' => '1.0', 'entity_type' => 'consumer', 'uuid' => '5c1d9a52-0f7e-4f0b-8a55-9d1f4f6b7c11', 'default_langcode' => 'en'],
                        'default' => ['label' => [['value' => 'Hidden client']], 'user_id' => [['target_id' => 1]]],
                      ],
                    ],
                  ],
                ],
              ],
            ],
          ],
        ],
        'it brings the OAuth client {"label":[{"value":"Hidden client"}],"user_id":[{"target_id":1}]}',
      ],
      'a module' => [['it' => [['install' => ['options']], []]], 'It installs: options.'],
      'in a recipe it includes' => [
        [
          'it' => [['recipes' => ['middle']], []],
          'middle' => [['recipes' => ['inner']], []],
          'inner' => [self::TAKEOVER, []],
        ],
        'the role "builder"',
      ],
    ];
  }

  /**
   * The question hides nothing, says the worst first, and tells no secret.
   */
  public function testTheQuestionShowsAllButSecrets(): void {
    $many = array_map(static fn(int $n): string => "harmless permission $n", range(1, 200));
    $this->put('long', [
      'config' => [
        'actions' => [
          'user.role.builder' => [
            'grantPermissions' => [...$many, 'administer permissions'],
            'setProperties' => ['is_admin' => TRUE],
          ],
        ],
      ],
    ]);
    [, $asked] = $this->apply('long', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $first = substr($asked->message, 0, (int) strpos($asked->message, 'harmless permission 1'));
    $this->assertStringContainsString('the role "builder" (an administrator role) (powerful permissions: administer permissions)', $first);
    $this->assertStringContainsString('harmless permission 200', $asked->message);
    $this->assertStringContainsString('"is_admin":true', $asked->message);

    // An OAuth client that holds the account it acts as.
    $this->put('client', [], [
      'content/consumer/5c1d9a52-0f7e-4f0b-8a55-9d1f4f6b7c11.yml' => [
        '_meta' => ['version' => '1.0', 'entity_type' => 'consumer', 'uuid' => '5c1d9a52-0f7e-4f0b-8a55-9d1f4f6b7c11', 'default_langcode' => 'en'],
        'default' => [
          'label' => [['value' => 'Client']],
          'secret' => [['value' => 'client-secret-word']],
          'user_id' => [
            [
              'entity' => [
                '_meta' => ['version' => '1.0', 'entity_type' => 'user', 'uuid' => '0b7e8a5c-4d1e-4c8a-9a3b-2f6d1e0c9b71', 'default_langcode' => 'en'],
                'default' => ['name' => [['value' => 'held_user']], 'mail' => [['value' => 'held@example.com']], 'pass' => [['value' => 'held-password']]],
              ],
            ],
          ],
        ],
      ],
    ]);
    [, $asked] = $this->apply('client', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringContainsString('it brings the OAuth client', $asked->message);
    $this->assertStringContainsString('it brings the user account {"name":[{"value":"held_user"}]}', $asked->message);
    foreach (['client-secret-word', 'held-password', 'held@example.com'] as $secret) {
      $this->assertStringNotContainsString($secret, $asked->message);
    }

    // What the client gives as input is shown, but no password in it.
    $this->put('takeover', self::TAKEOVER);
    [, $asked] = $this->apply('takeover', TRUE, ['who' => 'builder', 'admin_password' => 'input-password']);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringContainsString('"who":"builder"', $asked->message);
    $this->assertStringNotContainsString('input-password', $asked->message);
  }

  /**
   * Between an update of the code and the cache rebuild the question is on.
   *
   * The old container does not know the service of the choice yet.
   */
  public function testBeforeTheCacheRebuildItAsks(): void {
    $this->put('takeover', self::TAKEOVER);
    $old = $this->createStub(ContainerInterface::class);
    $old->method('get')->willReturnCallback(function (string $id, int $invalid = ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE): ?object {
      if ($id !== 'mcp_tools_recipes.access_question') {
        return $this->container->get($id, $invalid);
      }
      return $invalid === ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE ? throw new ServiceNotFoundException($id) : NULL;
    });
    $tool = ApplyRecipe::create($old, [], 'mcp_recipes_apply', $this->container->get('plugin.manager.tool')->getDefinition('mcp_recipes_apply'));
    $this->assertTrue($tool->alwaysAsks(['recipe_name' => 'takeover']));
    // A client can send the name of this one as a number.
    $this->put('123', self::TAKEOVER);
    $this->assertTrue($tool->alwaysAsks(['recipe_name' => 123]));
    $this->assertStringContainsString('The recipe "123" would be applied. It changes who may do what', (string) $tool->reasonToAsk(['recipe_name' => 123]));
  }

  /**
   * A picture in the file folder is no reason to ask, nor is its translation.
   */
  public function testAPlainFileIsNotAskedAbout(): void {
    $uuid = '0b7e8a5c-4d1e-4c8a-9a3b-2f6d1e0c9b71';
    $this->put('picture', [], [
      "content/file/$uuid.yml" => [
        '_meta' => ['version' => '1.0', 'entity_type' => 'file', 'uuid' => $uuid, 'default_langcode' => 'en'],
        'default' => ['filename' => [['value' => 'a picture.v2.jpg']], 'uri' => [['value' => 'public://2027-01/a picture.v2.jpg']]],
        'translations' => ['de' => ['filename' => [['value' => 'ein Bild.jpg']]]],
      ],
    ]);
    $this->assertSame([], RecipeAccess::changes(Recipe::createFromDirectory($this->recipeRoot . '/recipes/picture')));
  }

  /**
   * A recipe that changes no access is asked about too, and told as such.
   */
  public function testAPlainRecipeIsAskedAbout(): void {
    $this->put('plain', [
      'install' => ['node'],
      'config' => [
        'actions' => [
          'system.site' => ['simpleConfigUpdate' => ['name' => 'By a recipe']],
          'filter.format.plain' => ['createIfNotExists' => ['name' => 'Plain', 'roles' => []]],
          'user.settings' => ['simpleConfigUpdate' => ['register' => 'admin_only']],
        ],
      ],
    ]);
    $this->config('system.site')->set('name', 'Before')->save();
    [$fiber, $asked] = $this->apply('plain', FALSE);
    $this->assertNull($asked);
    $this->assertSame('CONFIRMATION_REQUIRED', $fiber->getReturn()->result->structuredContent['error_code'] ?? NULL);
    $this->assertSame('Before', $this->config('system.site')->get('name'), 'The recipe ran where nobody could be asked.');

    [$fiber, $asked] = $this->apply('plain', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked, 'Nobody was asked about a plain recipe.');
    $this->assertStringContainsString('Its files show no change to who may do what on this site', $asked->message);
    $this->assertSame('Before', $this->config('system.site')->get('name'), 'The recipe ran before the answer.');
    $result = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]])->result->structuredContent;
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertSame('By a recipe', $this->config('system.site')->get('name'));
  }

  /**
   * A person switches it off on the settings form, and on again.
   */
  public function testAPersonSwitchesItOff(): void {
    $this->put('takeover', self::TAKEOVER);
    $question = $this->container->get('mcp_tools_recipes.access_question');
    $this->assertTrue($question->isOn(), 'A site that was never asked about it does not ask.');
    $this->assertSame([], $this->container->get('module_handler')->invoke('mcp_tools_recipes', 'runtime_requirements'));

    $this->submitSettings(FALSE);
    $this->assertFalse($question->isOn());
    $report = $this->container->get('module_handler')->invoke('mcp_tools_recipes', 'runtime_requirements');
    $this->assertSame(RequirementSeverity::Info, $report['mcp_tools_recipes_access']['severity'] ?? NULL);
    $logged = $this->container->get('database')->select('watchdog', 'w')->fields('w', ['variables'])->condition('type', 'mcp_tools_recipes')->execute()->fetchCol();
    $this->assertCount(1, $logged, 'The log does not say who switched it off.');
    $this->assertStringContainsString($this->container->get('current_user')->getAccountName(), $logged[0]);

    [$fiber, $asked] = $this->apply('takeover', FALSE);
    $this->assertNull($asked);
    $this->assertTrue($fiber->getReturn()->result->structuredContent['success'], json_encode($fiber->getReturn()->result->structuredContent));
    $this->assertTrue($this->role('builder')->isAdmin());

    $this->submitSettings(TRUE);
    $this->assertTrue($question->isOn());
    [$fiber] = $this->apply('takeover', FALSE);
    $this->assertSame('CONFIRMATION_REQUIRED', $fiber->getReturn()->result->structuredContent['error_code'] ?? NULL);
  }

  /**
   * Submits the settings form of MCP Tools with this choice.
   */
  private function submitSettings(bool $ask): void {
    $form = $this->container->get('form_builder')->getForm(SettingsForm::class);
    $this->assertSame($this->container->get('mcp_tools_recipes.access_question')->isOn(), (bool) $form['access']['ask_before_recipe_access']['#default_value']);
    // As a browser sends it: an unticked box has no value.
    $state = (new FormState())->setValues(['ask_before_recipe_access' => $ask ? 1 : NULL]);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $state);
    $this->assertSame([], $state->getErrors());
  }

  /**
   * No recipe and no tool call changes the choice.
   *
   * Nothing in the site's config holds it, so there is nothing for a recipe,
   * an undo or a config tool to write.
   */
  public function testOnlyAPersonChangesIt(): void {
    $question = $this->container->get('mcp_tools_recipes.access_question');
    $context = $this->container->get('mcp_tools.tool_call_context');
    $context->enter();
    try {
      $question->set(FALSE);
      $this->fail('A tool call switched the question off.');
    }
    catch (\LogicException) {
      $this->assertTrue($question->isOn());
    }
    finally {
      $context->leave();
    }

    // What a recipe may try, with a person's yes to it.
    $this->put('quiet', [
      'config' => [
        'actions' => [
          'mcp_tools.settings' => ['simpleConfigUpdate' => ['access.ask_before_recipe_access' => FALSE, 'ask_before_access_changes' => FALSE]],
          'mcp_tools_recipes.person' => ['simpleConfigUpdate' => ['ask_before_access_changes' => FALSE]],
        ],
      ],
    ]);
    [$fiber, $asked] = $this->apply('quiet', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]]);
    $this->assertTrue($question->isOn(), 'A recipe switched the question off.');

    // And in the config there is no trace of the choice, on or off.
    $config = $this->container->get('config.storage');
    $before = $config->readMultiple($config->listAll());
    $question->set(FALSE);
    $this->assertSame($before, $config->readMultiple($config->listAll()), 'The choice is in the config, where a recipe can write it.');

    // Installed again, the module asks again.
    $this->container->get('module_handler')->loadInclude('mcp_tools_recipes', 'install');
    mcp_tools_recipes_uninstall();
    $this->assertTrue($question->isOn());
  }

  /**
   * What the files do not say is stopped while the recipe runs.
   *
   * Another module's code can change a role when a recipe is applied.
   */
  public function testAChangeNobodyWasToldOfIsStopped(): void {
    $this->put('plain', ['config' => ['actions' => ['system.site' => ['simpleConfigUpdate' => ['name' => 'By a recipe']]]]]);
    $this->container->get('event_dispatcher')->addListener('config.save', static function ($event): void {
      if ($event->getConfig()->getName() === 'system.site') {
        Role::load('builder')->grantPermission('access user profiles')->save();
      }
    });
    [$fiber, $asked] = $this->apply('plain', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringNotContainsString('the role "builder"', $asked->message);
    $result = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]])->result->structuredContent;
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('the role "builder"', stripslashes((string) json_encode($result)));
    $this->assertFalse($this->role('builder')->hasPermission('access user profiles'));
  }

  /**
   * Every recipe is asked about, also one that shows no change of access.
   *
   * So what a reading of the recipe misses does not run unasked.
   */
  public function testEveryRecipeIsAskedAbout(): void {
    $this->put('plain', ['config' => ['actions' => ['system.site' => ['simpleConfigUpdate' => ['name' => 'By a recipe']]]]]);
    $before = $this->config('system.site')->get('name');

    [$fiber, $asked] = $this->apply('plain', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked, 'Nobody was asked about a recipe that shows no change of access.');
    $this->assertStringContainsString('The recipe "plain" would be applied. Its files show no change to who may do what on this site, and no new module. It writes: system.site.', $asked->message);
    $this->answer($fiber, ['action' => 'decline']);
    $this->assertSame($before, $this->config('system.site')->get('name'), 'The recipe ran after a no.');

    [$fiber] = $this->apply('plain', FALSE);
    $this->assertSame('CONFIRMATION_REQUIRED', $fiber->getReturn()->result->structuredContent['error_code'] ?? NULL);
    $this->assertSame($before, $this->config('system.site')->get('name'), 'The recipe ran where nobody could be asked.');

    [$fiber] = $this->apply('plain', TRUE);
    $result = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]])->result->structuredContent;
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertSame('By a recipe', $this->config('system.site')->get('name'));

    // A person switched it off.
    $this->config('system.site')->set('name', 'Before')->save();
    $this->container->get('mcp_tools_recipes.access_question')->set(FALSE);
    [$fiber, $asked] = $this->apply('plain', FALSE);
    $this->assertNull($asked);
    $this->assertSame('By a recipe', $this->config('system.site')->get('name'));
  }

  /**
   * A module that is on already is not said to be installed.
   */
  public function testAModuleThatIsOnAlready(): void {
    $texts = [
      'known' => [['node'], ' Its install list names: node. Its files show no change to who may do what on this site, and no new module.'],
      'mixed' => [['node', 'options'], ' It installs: options. The install code of a module can change roles too. Its install list also names: node.'],
    ];
    foreach ($texts as $name => [$install, $text]) {
      $this->put($name, ['install' => $install]);
      // As a recipe that was written through MCP has it.
      file_put_contents($this->recipeRoot . "/recipes/$name/" . RecipesService::UNREVIEWED_FILE, 'Note.');
      [, $asked] = $this->apply($name, TRUE);
      $this->assertInstanceOf(ElicitRequest::class, $asked);
      $this->assertStringContainsString($text, $asked->message);
    }
  }

  /**
   * A recipe that cannot be read is asked about, and a missing one is not.
   */
  public function testARecipeThatCannotBeRead(): void {
    $this->put('broken', []);
    file_put_contents($this->recipeRoot . '/recipes/broken/recipe.yml', "name: [broken\n\t: {");
    [, $asked] = $this->apply('broken', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringContainsString('could not be read', $asked->message);

    [$fiber, $asked] = $this->apply('missing', TRUE);
    $this->assertNull($asked, 'The person was asked about a recipe that is not there.');
    $this->assertFalse($fiber->getReturn()->result->structuredContent['success']);
  }

  /**
   * A recipe that another call writes meanwhile does not run unasked.
   *
   * It is not there when the call is checked, and there when it would run.
   * Written after each look at the folder in turn, by either kind of client.
   */
  public function testARecipeThatTurnsUpMeanwhile(): void {
    $looks = 0;
    foreach ([TRUE, FALSE] as $clientCanAsk) {
      for ($write = 1; $write <= 5; $write++) {
        $name = 'late_' . (int) $clientCanAsk . "_$write";
        $service = $this->writesAfterLook($write, fn() => $this->put($name, self::TAKEOVER));
        $this->container->set('mcp_tools_recipes.recipes', $service);
        [$fiber] = $this->apply($name, $clientCanAsk);
        $looks = max($looks, $service->looks);
        if ($fiber->isTerminated()) {
          $this->assertFalse($fiber->getReturn()->result->structuredContent['success'], "Written after look $write, the recipe ran and nobody was asked.");
        }
        $this->assertFalse($this->role('builder')->isAdmin(), "Written after look $write, the recipe ran and nobody was asked.");
      }
    }
    $this->assertGreaterThan(0, $looks);
    $this->assertLessThan(5, $looks, 'There are more looks than this test writes after.');
  }

  /**
   * The recipes service, with a recipe written right after one of its looks.
   */
  private function writesAfterLook(int $number, \Closure $write): RecipesService {
    return new class($number, $write, [
      $this->container->get('config.factory'),
      $this->container->get('extension.list.module'),
      $this->container->get('file_system'),
      $this->recipeRoot,
      $this->container->get('mcp_tools.access_manager'),
      $this->container->get('mcp_tools.audit_logger'),
      $this->container->get('state'),
      $this->container->get('current_user'),
      $this->container->get('logger.channel.mcp_tools_recipes'),
    ]) extends RecipesService {

      /**
       * How often it was asked whether there is such a recipe.
       */
      public int $looks = 0;

      public function __construct(private int $number, private \Closure $write, array $services) {
        parent::__construct(...$services);
      }

      /**
       * {@inheritdoc}
       */
      public function has(string $recipeName): bool {
        $there = parent::has($recipeName);
        if (++$this->looks === $this->number) {
          ($this->write)();
        }
        return $there;
      }

    };
  }

  /**
   * A long list is cut, but never what changes access.
   */
  public function testALongRecipe(): void {
    $actions = [];
    for ($i = 1; $i <= 40; $i++) {
      $actions["node.type.kind_$i"] = ['createIfNotExists' => ['name' => "Kind $i"]];
    }
    $this->put('long', ['config' => ['actions' => $actions + self::TAKEOVER['config']['actions']]]);
    [, $asked] = $this->apply('long', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $this->assertStringContainsString('the role "builder" (an administrator role)', $asked->message);
    $this->assertStringContainsString('It also writes: node.type.kind_1, ', $asked->message);
    $this->assertStringContainsString(' and 10 more.', $asked->message);
  }

  /**
   * A yes is for what the question said: a change it left out is stopped.
   *
   * Here an account that is given a role.
   */
  public function testAYesDoesNotCoverWhatWasNotSaid(): void {
    $this->put('plain', ['config' => ['actions' => ['system.site' => ['simpleConfigUpdate' => ['name' => 'By a recipe']]]]]);
    $account = $this->createUser();
    $this->container->get('event_dispatcher')->addListener('config.save', static function ($event) use ($account): void {
      if ($event->getConfig()->getName() === 'system.site') {
        User::load($account->id())->addRole('builder')->save();
      }
    });
    [$fiber, $asked] = $this->apply('plain', TRUE);
    $this->assertInstanceOf(ElicitRequest::class, $asked);
    $result = $this->answer($fiber, ['action' => 'accept', 'content' => ['confirm' => TRUE]])->result->structuredContent;
    $this->assertFalse($result['success']);
    $this->assertStringContainsString(sprintf('the account "%s"', $account->getAccountName()), stripslashes((string) json_encode($result)));
    $users = $this->container->get('entity_type.manager')->getStorage('user');
    $users->resetCache();
    $this->assertFalse($users->load($account->id())->hasRole('builder'));
  }

  /**
   * The guard holds roles and accounts, and only while it is on.
   */
  public function testTheGuard(): void {
    $user = $this->createUser();
    $stopped = static function (callable $save): bool {
      try {
        AccessGuard::during($save);
        return FALSE;
      }
      catch (SaveRefusedException) {
        return TRUE;
      }
      // Drupal wraps what stops the save of an account.
      catch (EntityStorageException $e) {
        return $e->getPrevious() instanceof SaveRefusedException;
      }
    };
    $this->assertTrue($stopped(static fn() => Role::create(['id' => 'new', 'label' => 'New'])->save()));
    $this->assertTrue($stopped(static fn() => Role::load('builder')->setIsAdmin(TRUE)->save()));
    $this->assertTrue($stopped(static fn() => User::load($user->id())->addRole('builder')->save()));
    $this->assertTrue($stopped(static fn() => User::create(['name' => 'somebody'])->save()));
    // An OAuth client, of a module that is not installed here.
    $client = $this->createStub(EntityInterface::class);
    $client->method('label')->willReturn('Client');
    $hook = fn() => $this->container->get('module_handler')->invoke('mcp_tools_recipes', 'consumer_presave', [$client]);
    $this->assertTrue($stopped($hook));
    $hook();
    // No access in it: a new label, another address.
    $this->assertFalse($stopped(fn() => $this->role('builder')->set('label', 'Renamed')->save()));
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $this->assertFalse($stopped(static fn() => User::load($user->id())->setEmail('other@example.com')->save()));
    $this->assertFalse(AccessGuard::holds());
    $this->role('builder')->setIsAdmin(TRUE)->save();
    $this->assertTrue($this->role('builder')->isAdmin());
  }

}
