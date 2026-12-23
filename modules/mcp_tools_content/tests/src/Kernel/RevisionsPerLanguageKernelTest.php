<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_content\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The revisions of one language: listed, compared and restored.
 *
 * The tools knew one language. The list showed every revision with the
 * source language's title; a restore put back the source language and
 * said "every language", so restoring last week's French restored nothing
 * and said it did (found 2026-11-28). Drupal's own revision page lists,
 * and reverts, per language.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_content')]
final class RevisionsPerLanguageKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'text', 'filter', 'language', 'content_translation',
    'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_content',
  ];

  /**
   * The node of the test.
   */
  private int $nid;

  /**
   * The revision in which French became "Deuxième".
   */
  private int $second;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'language', 'mcp_tools']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $node = Node::create(['type' => 'page', 'title' => 'First', 'status' => 1]);
    $node->save();
    $node->addTranslation('fr', ['title' => 'Premier', 'status' => 1])->save();
    $this->nid = (int) $node->id();
    $this->second = $this->edit('fr', 'Deuxième');
    $this->edit('en', 'Second');
    $this->edit('fr', 'Troisième');
  }

  /**
   * A new revision that changes one language's title; its revision ID.
   */
  private function edit(string $langcode, string $title): int {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    $translation = $storage->load($this->nid)->getTranslation($langcode);
    $translation->setTitle($title);
    $translation->setNewRevision(TRUE);
    $translation->save();
    return (int) $translation->getRevisionId();
  }

  /**
   * Calls a tool: whether it worked, what it said, and its data.
   *
   * @return array{0: bool, 1: string, 2: array}
   *   Success, the message and the data.
   */
  private function call(string $id, array $input): array {
    $tool = $this->container->get('plugin.manager.tool')->createInstance($id);
    foreach ($input + ['nid' => $this->nid] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $result = $tool->getResult();
    return [$result->isSuccess(), McpToolsToolBase::plainMessage($result->getMessage()), $result->getContextValues()];
  }

  /**
   * What is live, in one language.
   */
  private function live(string $langcode): string {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache();
    return $storage->load($this->nid)->getTranslation($langcode)->getTitle();
  }

  /**
   * The list of a language holds the revisions that changed it.
   */
  public function testTheListIsOfOneLanguage(): void {
    [$ok, $said, $data] = $this->call('mcp_content_list_revisions', ['language' => 'fr']);
    $this->assertTrue($ok, $said);
    $this->assertSame(['Troisième', 'Deuxième', 'Premier'], array_column($data['revisions'], 'title'));
    $this->assertSame('fr', $data['language'] ?? NULL);
    $this->assertTrue($data['revisions'][0]['current']);

    // Without a language: the source language, and it says which.
    [$ok, $said, $data] = $this->call('mcp_content_list_revisions', []);
    $this->assertTrue($ok, $said);
    $this->assertSame(['Second', 'First'], array_column($data['revisions'], 'title'));
    $this->assertSame('en', $data['language'] ?? NULL);
    $this->assertStringContainsString('fr', $said, 'The answer does not say the other languages have their own.');

    [$ok] = $this->call('mcp_content_list_revisions', ['language' => 'de']);
    $this->assertFalse($ok, 'A language the content does not have was listed.');
  }

  /**
   * A restore puts one language back and leaves the other.
   */
  public function testARestoreIsOfOneLanguage(): void {
    [$ok, $said] = $this->call('mcp_content_restore_revision', ['revision_id' => $this->second, 'language' => 'fr']);
    $this->assertTrue($ok, $said);
    $this->assertSame('Deuxième', $this->live('fr'), 'French was not restored: ' . $said);
    $this->assertSame('Second', $this->live('en'), 'English changed with it.');
  }

  /**
   * A revision that did not change the language asked for is not "restored".
   */
  public function testARevisionOfAnotherLanguageSaysSo(): void {
    [$ok, $said] = $this->call('mcp_content_restore_revision', ['revision_id' => $this->second]);
    $this->assertFalse($ok, 'It said restored, and English is as it was: ' . $said);
    $this->assertStringContainsString('fr', $said, 'The language that revision changed was not named.');
    $this->assertSame('Troisième', $this->live('fr'));
  }

  /**
   * Two revisions are compared in one language.
   */
  public function testACompareIsOfOneLanguage(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $latest = (int) $storage->getLatestRevisionId($this->nid);
    [$ok, $said, $data] = $this->call('mcp_content_compare_revisions', ['from' => $this->second, 'to' => $latest, 'language' => 'fr']);
    $this->assertTrue($ok, $said);
    $this->assertSame(['from' => 'Deuxième', 'to' => 'Troisième'], $data['changes']['title'] ?? NULL);
  }

  /**
   * The language compared is the one whose access is asked.
   *
   * View access was asked of the source language: an unpublished French
   * version was compared, its text shown (audit of 1.0.0-beta43).
   */
  public function testACompareAsksTheLanguageShown(): void {
    $owner = $this->createUser();
    $node = Node::create(['type' => 'page', 'title' => 'Public', 'status' => 1, 'uid' => $owner->id()]);
    $node->save();
    $node->addTranslation('fr', ['title' => 'Plan secret', 'status' => 0, 'uid' => $owner->id()])->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $first = (int) $storage->getLatestRevisionId($node->id());
    $fr = $storage->load($node->id())->getTranslation('fr');
    $fr->setTitle('Plan secret, version deux');
    $fr->setNewRevision(TRUE);
    $fr->save();
    $second = (int) $storage->getLatestRevisionId($node->id());
    $this->setUpCurrentUser([], ['access content', 'view all revisions', 'view page revisions']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $service = $this->container->get('mcp_tools_content.revisions');
    $refused = $service->compareRevisions((int) $node->id(), $first, $second, 'fr');
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'An unpublished translation was compared: ' . json_encode($refused));
    $this->assertStringNotContainsString('secret', json_encode($refused));
    $this->assertTrue($service->compareRevisions((int) $node->id(), $first, $second, 'en')['success']);
  }

}
