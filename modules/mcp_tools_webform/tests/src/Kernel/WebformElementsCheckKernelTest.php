<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_webform\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;

/**
 * Elements are checked by Webform's own validator before a save.
 *
 * The tool refused an element with no type, and nothing more. It removed
 * an element from a webform with results, whose data then no longer
 * showed: Webform's own source editor refuses that, with its elements
 * validator, and names the ways on.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_webform')]
final class WebformElementsCheckKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'path', 'path_alias', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!$this->container->get('extension.list.module')->exists('webform')) {
      $this->markTestSkipped('Needs webform in the codebase (the test sites have it).');
    }
    $this->enableModules(['webform', 'mcp_tools_webform']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'webform', 'mcp_tools']);
  }

  /**
   * With results no element goes; without results one can.
   */
  #[IgnoreDeprecations]
  public function testAnElementWithDataIsNotRemoved(): void {
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $webform = Webform::create(['id' => 'contact_us', 'title' => 'Contact us']);
    $webform->setElements([
      'email' => ['#type' => 'email', '#title' => 'Email'],
      'note' => ['#type' => 'textarea', '#title' => 'Note'],
    ]);
    $webform->save();
    WebformSubmission::create(['webform_id' => 'contact_us', 'data' => ['email' => 'a@example.com']])->save();

    $service = $this->container->get('mcp_tools_webform.webform');
    $result = $service->updateWebform('contact_us', ['remove_elements' => ['email']]);
    $this->assertFalse($result['success'] ?? TRUE, 'An element that holds submitted data was removed: ' . json_encode($result));
    $this->assertArrayHasKey('email', Webform::load('contact_us')->getElementsDecoded());

    $this->assertStringContainsString('Webform UI', $result['error']);
    // The list of ways on reads as sentences, not run together.
    $this->assertStringNotContainsString('results.Delete', $result['error']);

    $empty = Webform::create(['id' => 'survey', 'title' => 'Survey']);
    $empty->setElements(['age' => ['#type' => 'number', '#title' => 'Age'], 'city' => ['#type' => 'textfield', '#title' => 'City']]);
    $empty->save();
    $result = $service->updateWebform('survey', ['remove_elements' => ['city']]);
    $this->assertTrue($result['success'] ?? FALSE, json_encode($result));
    $this->assertArrayNotHasKey('city', Webform::load('survey')->getElementsDecoded());
  }


  /**
   * Config-only mode does not set submissions to be purged.
   */
  #[IgnoreDeprecations]
  public function testPurgeIsNotSetInConfigOnlyMode(): void {
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $this->config('mcp_tools.settings')->set('access.config_only_mode', TRUE)->set('access.config_only_allowed_write_kinds', ['config'])->save();
    foreach (['answered', 'unanswered'] as $id) {
      $webform = Webform::create(['id' => $id, 'title' => $id]);
      $webform->setElements(['note' => ['#type' => 'textarea', '#title' => 'Note']]);
      $webform->save();
    }
    WebformSubmission::create(['webform_id' => 'answered', 'data' => ['note' => 'Kept']])->save();
    $service = $this->container->get('mcp_tools_webform.webform');

    $purge = ['settings' => ['purge' => 'all', 'purge_days' => 1]];
    $result = $service->updateWebform('answered', $purge);
    $this->assertFalse($result['success'] ?? TRUE, json_encode($result));
    $this->assertSame('none', Webform::load('answered')->getSetting('purge'));
    $this->assertFalse($service->deleteWebform('answered')['success'] ?? TRUE);
    // With no submissions, nothing is at stake.
    $this->assertTrue($service->updateWebform('unanswered', $purge)['success'] ?? FALSE);
  }

  /**
   * Fields inside a fieldset are part of the form, private ones are not.
   *
   * Only the top level was given, and one who may only fill the form in saw
   * the fields kept from them (audit before 1.0.0).
   */
  public function testNestedElementsAreGivenAndPrivateOnesKept(): void {
    $this->config('mcp_tools.settings')->set('access.entity_access', TRUE)->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $webform = Webform::create(['id' => 'order', 'title' => 'Order']);
    $webform->setElements([
      'who' => [
        '#type' => 'fieldset',
        '#title' => 'Who',
        'email' => ['#type' => 'email', '#title' => 'Email', '#required' => TRUE],
        'score' => ['#type' => 'textfield', '#title' => 'Risk score', '#private' => TRUE, '#default_value' => 'high'],
      ],
    ]);
    $webform->save();
    $service = $this->container->get('mcp_tools_webform.webform');
    $elements = $service->getWebform('order')['data']['elements'];
    $this->assertSame('fieldset', $elements['who']['type']);
    $this->assertSame('Email', $elements['who']['elements']['email']['title'] ?? NULL, json_encode($elements));
    $this->assertTrue($elements['who']['elements']['email']['required']);
    $this->assertSame('high', $elements['who']['elements']['score']['default_value']);

    // One who may fill it in: the form without the private field.
    $this->setCurrentUser($this->createUser(['access content']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read']);
    $result = $service->getWebform('order');
    if ($result['success']) {
      $this->assertSame('Email', $result['data']['elements']['who']['elements']['email']['title'] ?? NULL);
      $this->assertStringNotContainsString('score', json_encode($result));
    }
    $this->assertTrue($result['success'], json_encode($result));
  }

}
