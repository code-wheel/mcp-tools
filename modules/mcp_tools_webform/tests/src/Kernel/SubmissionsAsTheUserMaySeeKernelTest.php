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
 * Submissions are read as the user may see them: rows and elements.
 *
 * Webform hides an element marked private from anyone who may not view
 * every submission, and an element can be shown to some roles only. The
 * tool gave every element of every submission it listed: a user who may
 * read their own submissions read the private note on them too.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_webform')]
final class SubmissionsAsTheUserMaySeeKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'path', 'path_alias', 'dblog', 'update', 'tool', 'mcp_tools'];

  /**
   * The owner reads their own submission without the private element.
   */
  #[IgnoreDeprecations]
  public function testPrivateElementsAndOtherPeoplesSubmissions(): void {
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
    // User 1 is not one of the two below.
    $this->createUser();

    $webform = Webform::create(['id' => 'contact_us', 'title' => 'Contact us']);
    $webform->setElements([
      'name' => ['#type' => 'textfield', '#title' => 'Name'],
      'staff_note' => ['#type' => 'textarea', '#title' => 'Staff note', '#private' => TRUE],
      'for_admins' => ['#type' => 'textfield', '#title' => 'For admins', '#access_view_roles' => ['administrator']],
    ]);
    $webform->save();
    $owner = $this->createUser(['access content', 'view own webform submission']);
    $other = $this->createUser(['access content', 'view own webform submission']);
    WebformSubmission::create(['webform_id' => 'contact_us', 'uid' => $owner->id(), 'data' => ['name' => 'Ann', 'staff_note' => 'Owes us money', 'for_admins' => 'Flagged']])->save();
    WebformSubmission::create(['webform_id' => 'contact_us', 'uid' => $other->id(), 'data' => ['name' => 'Bob', 'staff_note' => 'Fine', 'for_admins' => 'No']])->save();

    $this->setCurrentUser($owner);
    $result = $this->container->get('mcp_tools_webform.webform')->getSubmissions('contact_us');
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertCount(1, $result['data']['submissions'], 'Another user\'s submission was listed: ' . json_encode($result['data']));
    $data = $result['data']['submissions'][0]['data'];
    $this->assertSame('Ann', $data['name'] ?? NULL);
    $this->assertArrayNotHasKey('staff_note', $data, 'A private element went to a user who may not view every submission.');
    $this->assertArrayNotHasKey('for_admins', $data, 'An element for some roles went to a user without them.');
    $this->assertSame(1, $result['data']['total']);

    // Who may view every submission reads every element but those for
    // other roles: "view any webform submission" alone, as Webform asks.
    $this->setCurrentUser($this->createUser(['access content', 'view any webform submission']));
    $all = $this->container->get('mcp_tools_webform.webform')->getSubmissions('contact_us');
    $this->assertCount(2, $all['data']['submissions']);
    $this->assertArrayHasKey('staff_note', $all['data']['submissions'][0]['data']);
    $this->assertArrayNotHasKey('for_admins', $all['data']['submissions'][0]['data']);
  }

  /**
   * A write goes only where the user may make it in Drupal.
   *
   * The webform tools checked the connection's scope and nothing of the
   * entity: a user who may only read their own submissions deleted another
   * person's, and deleted, changed or made a webform.
   */
  #[IgnoreDeprecations]
  public function testWritesAskDrupalsAccess(): void {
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
    $this->assertTrue((bool) $this->config('mcp_tools.settings')->get('access.entity_access'), 'A new site no longer has entity access on: this test no longer shows what it is for.');
    $this->createUser();
    $webform = Webform::create(['id' => 'contact_us', 'title' => 'Contact us']);
    $webform->setElements(['name' => ['#type' => 'textfield', '#title' => 'Name']]);
    $webform->save();
    $other = $this->createUser(['access content', 'view own webform submission']);
    $submission = WebformSubmission::create(['webform_id' => 'contact_us', 'uid' => $other->id(), 'data' => ['name' => 'Bob']]);
    $submission->save();

    $this->setCurrentUser($this->createUser(['access content', 'view own webform submission']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $service = $this->container->get('mcp_tools_webform.webform');

    $deleted = $service->deleteSubmission((int) $submission->id());
    $this->assertSame('ACCESS_DENIED', $deleted['code'] ?? NULL, 'Another person\'s submission was deleted by a user who may not: ' . json_encode($deleted));
    $this->assertNotNull(WebformSubmission::load($submission->id()));

    $this->assertSame('ACCESS_DENIED', $service->updateWebform('contact_us', ['title' => 'Taken'])['code'] ?? NULL, 'A webform was changed by a user who may not.');
    $this->assertSame('Contact us', Webform::load('contact_us')->label());
    $this->assertSame('ACCESS_DENIED', $service->deleteWebform('contact_us')['code'] ?? NULL, 'A webform was deleted by a user who may not.');
    $this->assertNotNull(Webform::load('contact_us'));
    $this->assertSame('ACCESS_DENIED', $service->createWebform('new_form', 'New')['code'] ?? NULL, 'A webform was made by a user who may not.');
    $this->assertNull(Webform::load('new_form'));

    // Who may, can.
    $this->setCurrentUser($this->createUser(['access content', 'administer webform', 'delete any webform submission']));
    $this->assertTrue($service->deleteSubmission((int) $submission->id())['success']);
    $this->assertTrue($service->createWebform('new_form', 'New')['success']);
  }

  /**
   * Elements given as properties are Webform's source, Twig more so.
   *
   * Webform's source editor needs "edit webform source", and a Twig
   * template "edit webform twig". The tools asked create or update access
   * only: a user who may make webforms put any element type and any
   * property in, a Twig template among them (review of 2026-12-02).
   */
  #[IgnoreDeprecations]
  public function testElementsAreSourceAndTwigIsMore(): void {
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
    $this->createUser();
    $webform = Webform::create(['id' => 'contact_us', 'title' => 'Contact us']);
    $webform->setElements(['name' => ['#type' => 'textfield', '#title' => 'Name'], 'spare' => ['#type' => 'textfield', '#title' => 'Spare']]);
    $webform->save();
    $service = $this->container->get('mcp_tools_webform.webform');
    $field = ['email' => ['#type' => 'email', '#title' => 'Email']];
    $twig = ['sum' => ['#type' => 'webform_computed_twig', '#title' => 'Sum', '#template' => '{{ data.name }}']];

    $this->setCurrentUser($this->createUser(['access content', 'create webform', 'edit any webform']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $made = $service->createWebform('with_fields', 'With fields', $field);
    $this->assertSame('ACCESS_DENIED', $made['code'] ?? NULL, 'Elements went in without "edit webform source": ' . json_encode($made));
    $this->assertStringContainsString('edit webform source', $made['error']);
    $this->assertNull(Webform::load('with_fields'));
    $this->assertSame('ACCESS_DENIED', $service->updateWebform('contact_us', ['set_elements' => $field])['code'] ?? NULL);
    // A webform with no elements given, and an element taken away: not
    // source, as in Webform's UI.
    $this->assertTrue($service->createWebform('bare', 'Bare')['success']);
    $this->assertTrue($service->updateWebform('contact_us', ['remove_elements' => ['spare']])['success']);

    $this->setCurrentUser($this->createUser(['access content', 'create webform', 'edit any webform', 'edit webform source']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $sum = $service->createWebform('with_twig', 'With Twig', $twig);
    $this->assertSame('ACCESS_DENIED', $sum['code'] ?? NULL, 'A Twig template went in without "edit webform twig": ' . json_encode($sum));
    $this->assertStringContainsString('edit webform twig', $sum['error']);
    $this->assertTrue($service->createWebform('with_fields', 'With fields', $field)['success']);

    $this->setCurrentUser($this->createUser(['access content', 'create webform', 'edit any webform', 'edit webform source', 'edit webform twig']));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $this->assertTrue($service->createWebform('with_twig', 'With Twig', $twig)['success']);
  }

  /**
   * A webform the user may not open is not listed or read.
   *
   * Drupal's access to the form was not asked: a form for some roles was
   * listed, and read element by element, by anyone (audit of
   * 1.0.0-beta43).
   */
  public function testAFormTheUserMayNotOpen(): void {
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
    $this->createUser();
    $open = Webform::create(['id' => 'contact_us', 'title' => 'Contact us']);
    $open->setElements(['name' => ['#type' => 'textfield', '#title' => 'Name']]);
    $open->save();
    $staff = Webform::create(['id' => 'staff_survey', 'title' => 'Staff survey']);
    $staff->setElements(['salary' => ['#type' => 'textfield', '#title' => 'Your salary']]);
    $rules = $staff->getAccessRules();
    $rules['create'] = ['roles' => ['administrator'], 'users' => [], 'permissions' => []];
    $staff->setAccessRules($rules);
    $staff->save();

    $this->setCurrentUser($this->createUser(['access content']));
    $service = $this->container->get('mcp_tools_webform.webform');
    $list = $service->listWebforms();
    $ids = array_column($list['data']['webforms'], 'id');
    $this->assertNotContains('staff_survey', $ids, 'A form for some roles was listed: ' . json_encode($list));
    $this->assertContains('contact_us', $ids);
    $this->assertSame(1, $list['data']['not_shown']);
    $read = $service->getWebform('staff_survey');
    $this->assertSame('ACCESS_DENIED', $read['code'] ?? NULL, json_encode($read));
    $this->assertTrue($service->getWebform('contact_us')['success']);
  }

  /**
   * One who builds forms sees the forms they may edit.
   *
   * Webform's "view" of a form is the right to submit it: a builder not
   * among those who may submit a staff-only form lost it here, while they
   * could change it (review of the audit fixes).
   */
  public function testABuilderSeesTheFormsTheyMayEdit(): void {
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
    $this->createUser();
    $staff = Webform::create(['id' => 'staff_survey', 'title' => 'Staff survey']);
    $staff->setElements(['salary' => ['#type' => 'textfield', '#title' => 'Your salary']]);
    $rules = $staff->getAccessRules();
    $rules['create'] = ['roles' => ['administrator'], 'users' => [], 'permissions' => []];
    $staff->setAccessRules($rules);
    $staff->save();

    $this->setCurrentUser($this->createUser(['access content', 'edit any webform']));
    $service = $this->container->get('mcp_tools_webform.webform');
    $this->assertContains('staff_survey', array_column($service->listWebforms()['data']['webforms'], 'id'), 'A builder lost a form they may edit.');
    $this->assertTrue($service->getWebform('staff_survey')['success']);
  }

}
