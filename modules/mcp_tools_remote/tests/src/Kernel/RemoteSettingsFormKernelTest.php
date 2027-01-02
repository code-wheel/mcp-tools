<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_remote\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools_remote\Form\RemoteSettingsForm;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The remote settings form: what it saves, and what Enter presses.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_remote')]
final class RemoteSettingsFormKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_remote'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'mcp_tools', 'mcp_tools_remote']);
    $this->setUpCurrentUser([], ['mcp_tools administer', 'administer permissions']);
  }

  /**
   * A line of the IP list that is no address is refused, and named.
   */
  public function testTheIpListTakesAddressesOnly(): void {
    foreach (['10.0.0.0/', '10.0.0.0/abc', '10.0.0.0/33', '10.0.0.0/255.255.255.0', '::1/129', '10.0.0/8', '0', 'localhost'] as $line) {
      $errors = $this->submitIps("127.0.0.1\n$line");
      $this->assertStringContainsString($line, implode(' ', array_map('strval', $errors)), "$line was taken.");
      $this->assertSame([], $this->config('mcp_tools_remote.settings')->get('allowed_ips'), "$line was saved.");
    }
    $good = ['127.0.0.1', '10.0.0.0/8', '0.0.0.0/0', '10.1.2.3/32', '::1', '2001:db8::/32', '::1/128'];
    $this->assertSame([], $this->submitIps(implode("\r\n", $good)));
    $this->assertSame($good, $this->config('mcp_tools_remote.settings')->get('allowed_ips'));
  }

  /**
   * Submits the form with an IP list, and gives back its errors.
   */
  private function submitIps(string $list): array {
    $state = (new FormState())->setValues(['allowed_ips' => $list]);
    $this->container->get('form_builder')->submitForm(RemoteSettingsForm::class, $state);
    return $state->getErrors();
  }

  /**
   * Enter in a text field presses the first button of the form: Save.
   */
  public function testTheFirstButtonSaves(): void {
    $this->container->get('mcp_tools_remote.api_key_manager')->createKey('one', ['read']);
    $form = $this->container->get('form_builder')->getForm(RemoteSettingsForm::class);
    $buttons = [];
    $collect = static function (array $element) use (&$collect, &$buttons): void {
      if (($element['#type'] ?? '') === 'submit') {
        $buttons[] = $element;
      }
      foreach ($element as $key => $child) {
        if (is_array($child) && !str_starts_with((string) $key, '#')) {
          $collect($child);
        }
      }
    };
    $collect($form);

    $this->assertGreaterThan(3, count($buttons), 'Create account, make key, revoke and save.');
    $first = $buttons[0];
    $this->assertSame('Save configuration', (string) $first['#value']);
    // The form's own handlers, as for the Save at the end.
    $this->assertEmpty($first['#submit'] ?? []);
    $this->assertContains('visually-hidden', $first['#attributes']['class']);
    $this->assertSame('-1', $first['#attributes']['tabindex']);
    $this->assertSame('true', $first['#attributes']['aria-hidden']);
  }

}
