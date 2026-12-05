<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Traits;

use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;

/**
 * Makes the current user one who may do anything on the site.
 *
 * The tools ask Drupal's own access since 1.0.0-beta42 (EntityAccess): a
 * kernel test that is about what a tool does, not about who may, runs as a
 * user of an admin role. Not user 1, so that nothing here leans on the
 * super user.
 */
trait ActsAsSiteAdminTrait {

  /**
   * Sets an admin of the site as the current user.
   */
  protected function actAsSiteAdmin(): void {
    if (!$this->container->get('database')->schema()->tableExists('users_field_data')) {
      $this->installEntitySchema('user');
    }
    if (Role::load('site_admin') === NULL) {
      Role::create(['id' => 'site_admin', 'label' => 'Site admin', 'is_admin' => TRUE])->save();
    }
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    // User 1 first, where there is none: the admin of the test is not it.
    if ($storage->load(1) === NULL) {
      User::create(['uid' => 1, 'name' => 'first', 'status' => 1])->save();
    }
    $admin = User::create(['name' => 'site_admin_' . $this->randomMachineName(), 'status' => 1, 'roles' => ['site_admin']]);
    $admin->save();
    $this->container->get('current_user')->setAccount($admin);
  }

}
