<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_oauth\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\consumers\Entity\Consumer;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_oauth\Form\OAuthSettingsForm;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;

/**
 * A site maps its OAuth scopes to ours on a form, not with drush.
 *
 * The map was config only: a drush line in the README. The form lists the
 * site's Simple OAuth scopes for write and for admin, and saves their
 * names, as the token check reads them.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_oauth')]
final class OAuthSettingsFormKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'file', 'image', 'options', 'serialization', 'path_alias',
    'consumers', 'simple_oauth', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_remote', 'mcp_tools_oauth',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // CI builds a site without Simple OAuth, and a kernel test cannot boot
    // with a module that is not there: skip before the boot. The test
    // sites of the harness have it, so it runs there.
    if (!class_exists(Oauth2Scope::class)) {
      $this->markTestSkipped('Needs simple_oauth in the codebase (the test sites have it).');
    }
    parent::setUp();
  }

  /**
   * The form lists the scopes, saves the chosen names, and survives a cache.
   */
  public function testTheFormMapsTheScopes(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('consumer');
    $this->installConfig(['system', 'user', 'simple_oauth', 'mcp_tools', 'mcp_tools_remote', 'mcp_tools_oauth']);
    $this->setUpCurrentUser([], [], TRUE);
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    foreach (['site:edit', 'site:admin'] as $name) {
      Oauth2Scope::create([
        'name' => $name,
        'description' => "The $name scope",
        'grant_types' => ['client_credentials' => ['status' => TRUE, 'description' => $name]],
        'umbrella' => FALSE,
        'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
        'granularity_configuration' => ['role' => 'editor'],
      ])->save();
    }

    Consumer::create(['client_id' => 'agent', 'label' => 'Agent', 'grant_types' => ['client_credentials']])->save();
    $form = $this->container->get('class_resolver')->getInstanceFromDefinition(OAuthSettingsForm::class);
    // A cached form is serialized: it has to come back with its services.
    $form = unserialize(serialize($form));
    $state = new FormState();
    $built = $form->buildForm([], $state);
    $this->assertSame(['site:edit', 'site:admin'], array_keys($built['write']['#options']));
    $this->assertSame(['site:edit', 'site:admin'], array_keys($built['admin']['#options']));
    $this->assertSame(['agent'], array_keys($built['clients']['#options']));

    $state->setValue('write', ['site:edit' => 'site:edit', 'site:admin' => 0]);
    $state->setValue('admin', ['site:edit' => 0, 'site:admin' => 'site:admin']);
    $state->setValue('clients', ['agent' => 'agent']);
    $form->submitForm($built, $state);
    $saved = $this->config('mcp_tools_oauth.settings')->get('scopes');
    $this->assertSame(['site:edit'], $saved['write']);
    $this->assertSame(['site:admin'], $saved['admin']);
    $this->assertSame(['agent'], $this->config('mcp_tools_oauth.settings')->get('clients'));

    // The route is there, for a person with our admin permission.
    $route = $this->container->get('router.route_provider')->getRouteByName('mcp_tools_oauth.settings');
    $this->assertSame('mcp_tools administer', $route->getRequirement('_permission'));
  }

}
