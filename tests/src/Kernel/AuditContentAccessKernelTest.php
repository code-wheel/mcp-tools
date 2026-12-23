<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * What the security audit of 1.0.0-beta43 found in the content tools.
 *
 * An owner and a status given among a new node's fields went in without
 * field access; the batch made terms in any vocabulary; and the base
 * module's lists, search and counts showed other people's drafts: their
 * entity query is access checked, which on a site without node grants
 * leaves unpublished content in.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools')]
final class AuditContentAccessKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'node', 'taxonomy', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_content', 'mcp_tools_batch',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'taxonomy_term'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'taxonomy', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    // User 1 is none of the users below.
    $this->createUser();
  }

  /**
   * Sets a user of these permissions with the write scope.
   */
  private function as(array $permissions): void {
    $this->setCurrentUser($this->createUser($permissions));
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * An owner and a status among the fields ask field access as options do.
   */
  public function testNoOwnerOrStatusThroughTheFields(): void {
    $this->as(['access content', 'create article content']);
    $single = $this->container->get('mcp_tools_content.content')->createContent('article', 'Mine', ['status' => 1, 'uid' => 1]);
    $this->assertSame('ACCESS_DENIED', $single['code'] ?? NULL, 'A writer published a node as user 1 through its fields: ' . json_encode($single));
    $batch = $this->container->get('mcp_tools_batch.batch')->createMultipleContent('article', [['title' => 'Batch', 'fields' => ['status' => 1]]]);
    $this->assertStringContainsString('may not set', json_encode($batch), 'The batch set the status through the fields: ' . json_encode($batch));
    $this->assertSame([], Node::loadMultiple());
  }

  /**
   * The batch makes terms only where the user may: "create terms in".
   */
  public function testBatchTermsAskCreateAccess(): void {
    $this->as(['access content']);
    $result = $this->container->get('mcp_tools_batch.batch')->createMultipleTerms('tags', [['name' => 'Taken']]);
    $this->assertSame('ACCESS_DENIED', $result['code'] ?? NULL, 'Terms were made in a vocabulary the user may not write to: ' . json_encode($result));
    $this->assertSame([], Term::loadMultiple());
  }

  /**
   * The lists, the search and the counts show what the user may see.
   */
  public function testListsSearchAndCountsShowOnlyWhatMayBeSeen(): void {
    $author = $this->createUser(['access content']);
    Node::create(['type' => 'article', 'title' => 'Secret draft', 'status' => 0, 'uid' => $author->id()])->save();
    Node::create(['type' => 'article', 'title' => 'Out now', 'status' => 1, 'uid' => $author->id()])->save();
    $this->as(['access content']);
    $analysis = $this->container->get('mcp_tools.content_analysis');

    $recent = $analysis->getRecentContent(20);
    $this->assertSame(['Out now'], array_column($recent['content'], 'title'), 'A draft of another was listed: ' . json_encode($recent));
    $this->assertSame(1, $recent['matching']);
    $drafts = $analysis->getRecentContent(20, NULL, 'changed', FALSE);
    $this->assertSame([], $drafts['content']);
    $this->assertSame(0, $drafts['matching'], 'The count of drafts said they are there.');
    $found = $analysis->searchContent('Secret');
    $this->assertSame([], $found['results'], 'The search found a draft of another: ' . json_encode($found));
    $this->assertSame(0, $found['total']);
    $types = array_column($analysis->getContentTypes()['types'], 'content_count', 'id');
    $this->assertSame(1, $types['article'], 'The type\'s count counted a draft of another.');
  }

  /**
   * A batch of roles asks the roles field, which core keeps for
   * "administer users": update access is a user's own account (audit of
   * 1.0.0-beta43).
   */
  public function testBatchRolesAskTheRolesField(): void {
    Role::create(['id' => 'helper', 'label' => 'Helper'])->save();
    $me = $this->createUser(['access content']);
    $this->setCurrentUser($me);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write', 'admin']);
    $result = $this->container->get('mcp_tools_batch.batch')->assignRoleToUsers('helper', [(int) $me->id()]);
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $this->assertNotContains('helper', User::load($me->id())->getRoles(), 'A user without "administer users" gave an account a role: ' . json_encode($result));
  }

  /**
   * Unpublished terms are not listed, found or counted.
   *
   * Core's term queries do not leave them out; Drupal's view access keeps
   * them for "administer taxonomy" (audit of 1.0.0-beta43).
   */
  public function testUnpublishedTermsAreNotShown(): void {
    Term::create(['vid' => 'tags', 'name' => 'Public tag'])->save();
    Term::create(['vid' => 'tags', 'name' => 'Secret tag', 'status' => 0])->save();
    $this->as(['access content']);
    $taxonomy = $this->container->get('mcp_tools.taxonomy');
    $terms = $taxonomy->getTerms('tags');
    $this->assertSame(['Public tag'], array_column($terms['terms'], 'name'), 'An unpublished term was listed: ' . json_encode($terms));
    $this->assertSame(1, $terms['total']);
    $this->assertSame([], $taxonomy->searchTerms('Secret')['terms']);
    $counts = array_column($taxonomy->getVocabularies()['vocabularies'], 'term_count', 'id');
    $this->assertSame(1, $counts['tags']);

    $this->as(['access content', 'administer taxonomy']);
    $this->assertSame(2, $this->container->get('mcp_tools.taxonomy')->getTerms('tags')['total']);
  }

  /**
   * A link target is looked for under the web root only.
   *
   * "/../../etc/passwd" told whether a file was on the server outside it
   * (audit of 1.0.0-beta43).
   */
  public function testALinkTargetIsLookedForUnderTheWebRootOnly(): void {
    $outside = '/' . str_repeat('../', substr_count(realpath(DRUPAL_ROOT), '/')) . 'etc/passwd';
    $this->assertFileExists(DRUPAL_ROOT . $outside, 'No /etc/passwd here: this test no longer shows what it is for.');
    $target = $this->container->get('mcp_tools.link_target');
    $this->assertFalse($target->answers($outside), 'A file outside the web root answered.');
    $this->assertFalse($target->answers('internal:' . $outside));
    $this->assertTrue($target->answers('/index.php'));
  }

  /**
   * The search takes what it looks for as it is, and finds it with accents.
   *
   * "_" and "%" were wildcards: the database matched "axb" for "a_b", the
   * literal check then dropped it, and the total counted it. And where the
   * database matches without regard to accents (MySQL), "cafe" found
   * "Café" and the literal check dropped it (review of the audit fixes).
   */
  public function testTheSearchTakesWhatItLooksFor(): void {
    $author = $this->createUser();
    foreach (['axb', 'a_b', 'Café'] as $title) {
      Node::create(['type' => 'article', 'title' => $title, 'status' => 1, 'uid' => $author->id()])->save();
    }
    $this->as(['access content']);
    $analysis = $this->container->get('mcp_tools.content_analysis');
    $found = $analysis->searchContent('a_b');
    $this->assertSame(['a_b'], array_column($found['results'], 'title'));
    $this->assertSame(1, $found['total'], 'A wildcard counted what the search did not show: ' . json_encode($found));
    $accents = $analysis->searchContent('cafe');
    $this->assertSame($accents['total'], count($accents['results']), 'The database matched "Café" and the result was dropped: ' . json_encode($accents));
  }

  /**
   * Drafts a node grants module shows are left to it.
   *
   * The status condition hid drafts that a grant lets the user see (review
   * of the audit fixes).
   */
  public function testDraftsAGrantShowsAreListed(): void {
    $this->enableModules(['node_access_test']);
    $author = $this->createUser();
    Node::create(['type' => 'article', 'title' => 'Granted draft', 'status' => 0, 'uid' => $author->id()])->save();
    $this->as(['access content', 'node test view']);
    $recent = $this->container->get('mcp_tools.content_analysis')->getRecentContent(20);
    $this->assertContains('Granted draft', array_column($recent['content'], 'title'), 'A draft a grant shows was hidden: ' . json_encode($recent));
  }

  /**
   * A link to a file the site keeps through a link out of the web root
   * answers: told by the path, not by where it resolves (review of the
   * audit fixes).
   */
  public function testAFileThroughALinkAnswers(): void {
    $outside = sys_get_temp_dir() . '/mcp_link_target_' . bin2hex(random_bytes(4));
    mkdir($outside);
    file_put_contents($outside . '/doc.txt', 'x');
    // sites/simpletest is there on a site that has run tests, not in a
    // fresh checkout (CI): made here, and taken away again if it was.
    $made = !is_dir(DRUPAL_ROOT . '/sites/simpletest') && mkdir(DRUPAL_ROOT . '/sites/simpletest', 0775, TRUE);
    $inside = 'sites/simpletest/mcp_link_' . bin2hex(random_bytes(4));
    $this->assertTrue(symlink($outside, DRUPAL_ROOT . '/' . $inside), 'No link could be made here: this test no longer shows what it is for.');
    try {
      $this->assertTrue($this->container->get('mcp_tools.link_target')->answers('/' . $inside . '/doc.txt'), 'A file of the site through a link out of the web root was taken for nothing.');
    }
    finally {
      unlink(DRUPAL_ROOT . '/' . $inside);
      unlink($outside . '/doc.txt');
      rmdir($outside);
      if ($made) {
        rmdir(DRUPAL_ROOT . '/sites/simpletest');
      }
    }
  }

}
