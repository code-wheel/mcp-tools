<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Command;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\mcp_tools\Command\McpToolsCommandBase;
use Drupal\mcp_tools\Command\McpToolsStyle;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\mcp_tools_remote\Service\ExecutionAccount;
use Drupal\tool\Tool\ToolDefinition;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\PermissionHandlerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Sets up a dedicated execution user and role.
 */
#[AsCommand(name: 'mcp-tools:remote-setup', description: 'Sets up a dedicated execution user and role.', aliases: ['mcp-tools-remote:setup'])]
class RemoteSetupCommand extends McpToolsCommandBase {

  public function __construct(
    #[Autowire(service: 'entity_type.manager')]
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'config.factory')]
    protected readonly ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'user.permissions')]
    protected readonly ?PermissionHandlerInterface $permissionHandler = NULL,
    #[Autowire(service: 'plugin.manager.tool')]
    protected readonly ?PluginManagerInterface $toolManager = NULL,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('username', NULL, InputOption::VALUE_OPTIONAL, 'Username for the execution user (default: mcp_tools_remote)', 'mcp_tools_remote');
    $this->addOption('role', NULL, InputOption::VALUE_OPTIONAL, 'Role machine name to create/assign (default: mcp_tools_remote_executor)', 'mcp_tools_remote_executor');
    $this->addOption('categories', NULL, InputOption::VALUE_OPTIONAL, 'Comma-separated MCP Tools categories to grant (default: site_health,content,config,structure,views,blocks,menus,users,media)', 'site_health,content,config,structure,views,blocks,menus,users,media');
    $this->addOption('allow-uid1', NULL, InputOption::VALUE_NONE, 'Allow using uid 1 as the execution user (not recommended)');
    $this->setHelp(self::examples(['mcp-tools:remote-setup' => 'Create a dedicated remote execution user and configure settings']));
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $this->setupRemote($input->getOptions(), $this->io($input, $output));
    return self::SUCCESS;
  }

  /**
   * Makes the role and the user, and points the remote endpoint at them.
   *
   * @param array<string, mixed> $options
   *   The command's options.
   * @param \Drupal\mcp_tools\Command\McpToolsStyle $io
   *   The style to print with.
   */
  protected function setupRemote(array $options, McpToolsStyle $io): void {
    $username = trim((string) ($options['username'] ?? 'mcp_tools_remote'));
    if ($username === '') {
      $username = 'mcp_tools_remote';
    }

    $roleId = trim((string) ($options['role'] ?? 'mcp_tools_remote_executor'));
    if ($roleId === '') {
      $roleId = 'mcp_tools_remote_executor';
    }

    $categories = array_filter(array_map('trim', explode(',', (string) ($options['categories'] ?? ''))));
    if (empty($categories)) {
      $categories = ['site_health', 'content', 'config', 'structure', 'views', 'blocks', 'menus', 'users', 'media'];
    }

    $allowUid1 = (bool) ($options['allow-uid1'] ?? $options['allow_uid1'] ?? FALSE);

    // Look at the account before anything is made or granted.
    $existing = $this->entityTypeManager->getStorage('user')->loadByProperties(['name' => $username]);
    /** @var \Drupal\user\Entity\User|null $user */
    $user = $existing ? reset($existing) : NULL;
    if ($user && (int) $user->id() === 1) {
      if (!$allowUid1) {
        $io->error('Refusing to use uid 1 for remote execution. Re-run with --allow-uid1 to override.');
        return;
      }
    }
    elseif (($refusal = ExecutionAccount::refusal($user, $roleId)) !== NULL) {
      $io->error($refusal);
      return;
    }

    // Ensure role exists and has MCP Tools category permissions.
    $role = $this->entityTypeManager->getStorage('user_role')->load($roleId);
    if (!$role) {
      $role = Role::create([
        'id' => $roleId,
        'label' => 'MCP Tools Remote Executor',
      ]);
    }

    $permissions = [];
    foreach ($categories as $category) {
      if ($category === '') {
        continue;
      }
      $permissions[] = 'mcp_tools use ' . $category;
    }
    // Always allow discovery so clients can list categories/tools meaningfully.
    $permissions[] = 'mcp_tools use discovery';
    // Where tools follow Drupal's entity access (new sites), the account
    // also needs Drupal's own permissions for what its categories do.
    $permissions = array_merge($permissions, $this->drupalPermissionsFor($categories, $io));
    $permissions = array_values(array_unique($permissions));

    foreach ($permissions as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();

    if (!$user) {
      $user = User::create([
        'name' => $username,
        'mail' => $username . '@example.invalid',
        'status' => 1,
      ]);
      $user->save();
    }

    $uid = (int) $user->id();
    $user->addRole($roleId);
    $user->save();

    // Set remote execution UID in config.
    $this->configFactory->getEditable('mcp_tools_remote.settings')
      ->set('uid', $uid)
      ->set('allow_uid1', $uid === 1 ? $allowUid1 : FALSE)
      ->save();

    $io->success('Remote execution user configured.');
    $io->writeln('Execution user: ' . $username . ' (uid: ' . $uid . ')');
    $io->writeln('Role: ' . $roleId);
    $io->writeln('Granted categories: ' . implode(', ', $categories));
    $io->writeln('');
    $io->writeln('Next steps:');
    $io->writeln('  1) Configure IP allowlist at /admin/config/services/mcp-tools/remote');
    $io->writeln('  2) Create an API key: drush mcp-tools:remote-key-create --label="Remote" --scopes=read --ttl=86400');
    $io->writeln('  3) Enable the endpoint in the UI (or config) and keep keys read-only unless necessary');
  }

  /**
   * Drupal's permissions an account needs for these categories.
   *
   * Content: create, edit and delete each content type there is now. Media:
   * the same for media. Users is not granted here: editing other accounts
   * takes "administer users", which a person gives knowingly.
   *
   * @param string[] $categories
   *   The categories granted.
   * @param \Drupal\mcp_tools\Command\McpToolsStyle $io
   *   The style to print with.
   *
   * @return string[]
   *   The permissions that exist on this site.
   */
  protected function drupalPermissionsFor(array $categories, McpToolsStyle $io): array {
    $wanted = [];
    if (in_array('content', $categories, TRUE)) {
      $wanted[] = 'access content';
      $wanted[] = 'view own unpublished content';
      foreach (array_keys($this->entityTypeManager->getStorage('node_type')->loadMultiple()) as $type) {
        array_push($wanted, "create $type content", "edit any $type content", "delete any $type content");
      }
    }
    if (in_array('media', $categories, TRUE)) {
      array_push($wanted, 'view media', 'create media', 'update any media', 'delete any media');
    }
    if (in_array('users', $categories, TRUE)) {
      $io->note('The users tools edit other accounts. With entity access on, that takes "administer users": grant it to the role yourself if this account should do that.');
    }
    // Named, not granted: some open far more than the reads that ask them.
    $reads = [];
    // By name: discovery gives the order of the files on the disk.
    $definitions = $this->toolManager?->getDefinitions() ?? [];
    ksort($definitions);
    foreach ($definitions as $id => $definition) {
      $class = $definition instanceof ToolDefinition && McpToolsToolBase::owns($definition) ? $definition->getClass() : NULL;
      if ($class !== NULL && $class::drupalPermissions() !== [] && in_array($class::mcpCategory(), $categories, TRUE)) {
        $reads['"' . implode('" or "', $class::drupalPermissions()) . '"'][] = $id;
      }
    }
    if ($reads !== []) {
      ksort($reads);
      $io->note("With entity access on, these read tools also need one of Drupal's own permissions. Grant the role those this account should have:\n" . implode("\n", array_map(static fn(string $permission, array $tools): string => "$permission: " . implode(', ', $tools), array_keys($reads), $reads)));
    }
    $known = $this->permissionHandler?->getPermissions() ?? [];
    return array_values(array_filter($wanted, static fn(string $permission): bool => isset($known[$permission])));
  }

}
