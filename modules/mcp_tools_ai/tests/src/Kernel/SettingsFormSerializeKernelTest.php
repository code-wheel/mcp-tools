<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_ai\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_ai\Form\SettingsForm;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The settings form survives being serialized, as Drupal does with forms.
 *
 * Its function call manager was a private readonly property: Drupal's
 * DependencySerializationTrait runs in FormBase's scope and could not put
 * it back, so a cached form had no manager (SettingsFormsSerializeKernelTest
 * of mcp_tools shows the same for the other forms).
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_ai')]
final class SettingsFormSerializeKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'key', 'update', 'ai', 'tool', 'mcp_tools', 'mcp_tools_ai'];

  /**
   * The form, serialized and back, builds and saves as before.
   */
  public function testTheFormComesBackWhole(): void {
    $this->installEntitySchema('user');
    $this->installConfig(['mcp_tools', 'mcp_tools_ai']);
    $this->setUpCurrentUser([], [], TRUE);
    $form = $this->container->get('class_resolver')->getInstanceFromDefinition(SettingsForm::class);
    $copy = unserialize(serialize($form));
    $state = new FormState();
    $built = $copy->buildForm([], $state);
    // Submitting needs the manager: it clears the function call cache.
    $state->setValue('exposed_operations', ['read' => 'read', 'write' => 'write']);
    $copy->submitForm($built, $state);
    $this->assertSame(['read', 'write'], $this->config('mcp_tools_ai.settings')->get('exposed_operations'));
  }

}
