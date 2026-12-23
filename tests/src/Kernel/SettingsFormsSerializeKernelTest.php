<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_jsonapi\Form\JsonApiSettingsForm;
use Drupal\mcp_tools_remote\Form\RemoteSettingsForm;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Our settings forms survive being serialized, as Drupal does with forms.
 *
 * A form is serialized with the form state when it is cached (an AJAX
 * button, a form that rebuilds). Drupal's DependencySerializationTrait
 * stores services by their id, but it runs in FormBase's scope: it sees
 * no private property of a subclass and cannot set a readonly one. Those
 * services went into the serialized form whole, or were not there after.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class SettingsFormsSerializeKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'node', 'file', 'serialization', 'jsonapi',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_remote', 'mcp_tools_jsonapi',
  ];

  /**
   * Each form, serialized and back, builds as before.
   */
  public function testTheFormsComeBackWhole(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools', 'mcp_tools_remote', 'mcp_tools_jsonapi']);
    $this->setUpCurrentUser([], [], TRUE);
    foreach ([RemoteSettingsForm::class, JsonApiSettingsForm::class] as $class) {
      $form = $this->container->get('class_resolver')->getInstanceFromDefinition($class);
      $copy = unserialize(serialize($form));
      $built = $copy->buildForm([], new FormState());
      $this->assertNotEmpty($built, $class);
    }
  }

}
