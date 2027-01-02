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
 * Updates that cost submissions ask first, and Twig needs its permission.
 *
 * A purge setting has cron delete submissions, and an element that goes
 * takes the answers to it off every screen: nobody was asked. And Twig in
 * a display format was written by anyone who may write source.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_webform')]
final class UpdateWebformAsksKernelTest extends KernelTestBase {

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
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $webform = Webform::create(['id' => 'contact_us', 'title' => 'Contact us']);
    $webform->setElements([
      'email' => ['#type' => 'email', '#title' => 'Email'],
      'note' => ['#type' => 'textarea', '#title' => 'Note'],
    ]);
    $webform->save();
  }

  /**
   * What the update tool asks about a call.
   */
  private function ask(array $arguments): ?string {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_update_webform');
    return method_exists($tool, 'reasonToAsk') ? $tool->reasonToAsk(['id' => 'contact_us'] + $arguments) : NULL;
  }

  /**
   * A submission of the form.
   */
  private function submit(bool $draft = FALSE): void {
    WebformSubmission::create(['webform_id' => 'contact_us', 'in_draft' => $draft, 'data' => ['note' => 'Hello']])->save();
  }

  /**
   * Turning purging on, widening or shortening it asks.
   */
  #[IgnoreDeprecations]
  public function testPurgingAsks(): void {
    $on = ['settings' => ['purge' => 'completed', 'purge_days' => 30]];
    $this->assertNull($this->ask($on), 'There is nothing to delete yet.');
    $this->submit();
    $why = (string) $this->ask($on);
    $this->assertStringContainsString('Contact us', $why);
    $this->assertStringContainsString('1 submission', $why);
    $this->assertNotNull($this->ask(['settings' => ['purge' => 'ALL', 'purge_days' => '30']]));
    $this->assertNull($this->ask(['settings' => ['purge' => 'none']]));
    $this->assertNull($this->ask(['settings' => ['purge' => 'completed']]), 'With no days nothing is purged.');
    $this->assertNull($this->ask(['title' => 'Contact']));

    $webform = Webform::load('contact_us');
    $webform->setSetting('purge', 'completed')->setSetting('purge_days', 30)->save();
    $this->assertNull($this->ask($on), 'Nothing changes.');
    $this->assertNull($this->ask(['settings' => ['purge_days' => 90]]));
    $this->assertNull($this->ask(['settings' => ['purge' => 'none']]));
    $this->assertNotNull($this->ask(['settings' => ['purge_days' => 7]]));
    $this->assertNotNull($this->ask(['settings' => ['purge' => 'all']]));
    $this->assertNotNull($this->ask(['settings' => ['purge' => 'draft']]));
  }

  /**
   * Webform refuses to drop an element of a form with completed results.
   */
  #[IgnoreDeprecations]
  public function testCompletedResultsKeepTheirElements(): void {
    $this->submit();
    $service = $this->container->get('mcp_tools_webform.webform');
    $email = ['#type' => 'email', '#title' => 'Email'];
    foreach ([['remove_elements' => ['note']], ['elements' => ['email' => $email]]] as $updates) {
      $result = $service->updateWebform('contact_us', $updates);
      $this->assertFalse($result['success'], json_encode($result));
      // Refused anyway: no question before it.
      $this->assertNull($this->ask($updates));
    }
  }

  /**
   * Drafts are answers too, and Webform does not hold their elements.
   */
  #[IgnoreDeprecations]
  public function testAnElementOfDraftsIsAskedAbout(): void {
    $email = ['#type' => 'email', '#title' => 'Email'];
    $this->assertNull($this->ask(['remove_elements' => ['note']]));
    $this->submit(TRUE);
    foreach ([['remove_elements' => ['note']], ['elements' => ['email' => $email]]] as $updates) {
      $why = (string) $this->ask($updates);
      $this->assertStringContainsString('note', $why, json_encode($updates));
      $this->assertStringContainsString('Contact us', $why);
      $this->assertStringContainsString('1 submission', $why);
    }
    $this->assertNull($this->ask(['set_elements' => ['phone' => ['#type' => 'tel', '#title' => 'Phone']]]));
    $this->assertNull($this->ask(['set_elements' => ['note' => ['type' => 'textfield', 'title' => 'Note']]]));
  }

  /**
   * A custom display format is Twig: it needs "edit webform twig".
   */
  #[IgnoreDeprecations]
  public function testTwigInDisplayFormatsNeedsThePermission(): void {
    $this->setUpCurrentUser([], ['access webform overview', 'create webform', 'edit any webform', 'edit webform source']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_webform.webform');
    foreach (['format_html', 'format_text', 'format_items_html', 'format_items_text', 'name__format_html'] as $property) {
      $element = ['#type' => 'textfield', '#title' => 'Name', '#format' => 'custom', '#' . $property => '{{ value }}'];
      foreach (['set_elements' => ['name' => $element], 'elements' => ['box' => ['#type' => 'fieldset', 'name' => $element]]] as $way => $elements) {
        $result = $service->updateWebform('contact_us', [$way => $elements]);
        $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, "$property by $way: " . json_encode($result));
      }
    }
  }

  /**
   * Several element changes build on each other, in one call and in a row.
   *
   * Webform keeps a decoded copy of its elements, and a server over STDIO
   * keeps the form loaded: a change must not start from an older copy.
   */
  #[IgnoreDeprecations]
  public function testElementChangesBuildOnEachOther(): void {
    $service = $this->container->get('mcp_tools_webform.webform');
    $names = static fn(): array => array_keys(\Drupal::entityTypeManager()->getStorage('webform')->loadUnchanged('contact_us')->getElementsDecoded());
    $this->assertSame(['email', 'note'], array_keys(Webform::load('contact_us')->getElementsDecoded()));
    foreach (['phone', 'city'] as $name) {
      $result = $service->updateWebform('contact_us', ['set_elements' => [$name => ['#type' => 'textfield', '#title' => $name]]]);
      $this->assertTrue($result['success'], json_encode($result));
      // As a reading tool does in between, on the form that is loaded.
      Webform::load('contact_us')->getElementsDecoded();
    }
    $this->assertSame(['email', 'note', 'phone', 'city'], $names());

    Webform::load('contact_us')->getElementsDecoded();
    $result = $service->updateWebform('contact_us', [
      'elements' => ['first' => ['#type' => 'textfield', '#title' => 'First']],
      'set_elements' => ['second' => ['#type' => 'textfield', '#title' => 'Second']],
    ]);
    $this->assertTrue($result['success'], json_encode($result));
    $this->assertSame(['first', 'second'], $names());
  }

}
