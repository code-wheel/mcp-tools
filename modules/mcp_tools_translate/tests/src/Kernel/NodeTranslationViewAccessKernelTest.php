<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_translate\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A translator who may not see a page neither reads it nor translates it.
 *
 * The content translation tools asked for the translate permission only.
 * A translator read the title, fields and paragraphs of an unpublished
 * page of someone else, and could make a translation of it (focused
 * review, 2026-11-28). Drupal's own translation pages ask for the right
 * to see the page.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_translate')]
final class NodeTranslationViewAccessKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'language', 'content_translation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_translate',
  ];

  /**
   * The translation service and two pages: one live, one not.
   */
  public function testAPageTheTranslatorMayNotSee(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    // uid 1, the owner, then the translator.
    $this->createUser();
    $owner = $this->createUser();
    $hidden = Node::create(['type' => 'page', 'title' => 'Merger plan', 'uid' => $owner->id(), 'status' => 0]);
    $hidden->save();
    $live = Node::create(['type' => 'page', 'title' => 'Opening hours', 'uid' => $owner->id(), 'status' => 1]);
    $live->save();
    $this->setUpCurrentUser([], ['access content', 'translate page node', 'create content translations', 'mcp_tools use translation']);
    $this->config('mcp_tools.settings')->set('access.allowed_scopes', ['read', 'write'])->save();
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_translate.translation');

    $read = $service->getTranslatableContent((int) $hidden->id());
    $this->assertFalse($read['success'], 'A translator read a page they may not see: ' . json_encode($read));
    $this->assertStringNotContainsString('Merger plan', json_encode($read));
    $status = $service->getTranslationStatus((int) $hidden->id());
    $this->assertFalse($status['success'], 'The status of a page the translator may not see was given.');
    $made = $service->translateContent((int) $hidden->id(), 'fr', ['title' => 'Plan de fusion']);
    $this->assertFalse($made['success'], 'A translator translated a page they may not see.');

    // A page they may see is read as before.
    $this->assertTrue($service->getTranslatableContent((int) $live->id())['success']);
  }

}
