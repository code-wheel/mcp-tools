<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_entity_clone\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\mcp_tools\Service\AuditLogger;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Clone with references: real field names, every clone counted.
 *
 * A wrong field name was skipped and the clone shared the original's
 * references, and the write limit counted one for all the clones.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_entity_clone')]
final class CloneReferencesKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'taxonomy', 'entity_clone', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_entity_clone'];

  /**
   * A typo is refused; the real field clones its term; the limit counts two.
   */
  public function testReferencesAreClonedAndCounted(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    FieldStorageConfig::create(['field_name' => 'field_tags', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'taxonomy_term']])->save();
    FieldConfig::create(['field_name' => 'field_tags', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Tags'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $term = Term::create(['vid' => 'tags', 'name' => 'Original tag']);
    $term->save();
    $node = Node::create(['type' => 'article', 'title' => 'Source', 'field_tags' => [$term->id()]]);
    $node->save();
    $service = $this->container->get('mcp_tools_entity_clone.entity_clone');

    $typo = $service->cloneWithReferences('node', $node->id(), ['field_tagz']);
    $this->assertFalse($typo['success'], 'A field name that is not there was skipped: ' . json_encode($typo));
    $this->assertStringContainsString('field_tags', $typo['error']);

    $this->config('mcp_tools.settings')->set('rate_limiting.enabled', TRUE)->set('rate_limiting.max_writes_per_minute', 1)->save();
    $this->container->get('mcp_tools.rate_limiter')->resetLimits();
    $this->assertFalse($service->cloneWithReferences('node', $node->id(), ['field_tags'])['success'], 'Two clones went through a limit of one write.');
    $this->config('mcp_tools.settings')->set('rate_limiting.enabled', FALSE)->save();

    $done = $service->cloneWithReferences('node', $node->id(), ['field_tags']);
    $this->assertTrue($done['success'], (string) ($done['error'] ?? ''));
  }

  /**
   * A referenced clone is unpublished too, as the clone itself is.
   *
   * It was saved with its source's status: a published page referenced by
   * the source went live a second time, under the same title.
   */
  public function testAReferencedCloneIsNotLive(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'node']])->save();
    FieldConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Related'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $related = Node::create(['type' => 'article', 'title' => 'Related page', 'status' => 1]);
    $related->save();
    $node = Node::create(['type' => 'article', 'title' => 'Source', 'status' => 1, 'field_related' => [$related->id()]]);
    $node->save();

    $done = $this->container->get('mcp_tools_entity_clone.entity_clone')->cloneWithReferences('node', $node->id(), ['field_related']);
    $this->assertTrue($done['success'], (string) ($done['error'] ?? ''));
    $clones = array_filter(Node::loadMultiple(), static fn($n) => (int) $n->id() > (int) $node->id());
    $this->assertCount(2, $clones);
    foreach ($clones as $clone) {
      $this->assertFalse($clone->isPublished(), "The clone '{$clone->label()}' went live.");
    }
  }

  /**
   * What is copied with the clone is asked too: seen, and made.
   *
   * Neither was asked of the referenced items: a user cloned terms it may
   * not make, and the copy of an unpublished term showed its name (audit
   * of 1.0.0-beta43).
   */
  public function testReferencedItemsAreAskedToo(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    FieldStorageConfig::create(['field_name' => 'field_tags', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'taxonomy_term'], 'cardinality' => -1])->save();
    FieldConfig::create(['field_name' => 'field_tags', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Tags'])->save();
    $this->createUser();
    $term = Term::create(['vid' => 'tags', 'name' => 'Open tag']);
    $term->save();
    $hidden = Term::create(['vid' => 'tags', 'name' => 'Hidden tag', 'status' => 0]);
    $hidden->save();
    $open = Node::create(['type' => 'article', 'title' => 'Open', 'status' => 1, 'field_tags' => [$term->id()]]);
    $open->save();
    $withHidden = Node::create(['type' => 'article', 'title' => 'With hidden', 'status' => 1, 'field_tags' => [$hidden->id()]]);
    $withHidden->save();
    $service = $this->container->get('mcp_tools_entity_clone.entity_clone');
    $terms = fn(): int => count($this->container->get('entity_type.manager')->getStorage('taxonomy_term')->loadMultiple());

    // May make articles, not terms.
    $this->setUpCurrentUser([], ['access content', 'create article content']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $refused = $service->cloneWithReferences('node', $open->id(), ['field_tags']);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'Terms were cloned by a user who may not make terms: ' . json_encode($refused));
    $this->assertSame(2, $terms());

    // May make terms, not see an unpublished one.
    $this->setUpCurrentUser([], ['access content', 'create article content', 'create terms in tags']);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $refused = $service->cloneWithReferences('node', $withHidden->id(), ['field_tags']);
    $this->assertSame('ACCESS_DENIED', $refused['code'] ?? NULL, 'An unpublished term was copied: ' . json_encode($refused));
    $this->assertSame(2, $terms());
    $done = $service->cloneWithReferences('node', $open->id(), ['field_tags']);
    $this->assertTrue($done['success'], json_encode($done));
  }

  /**
   * An Error leaves no half of a clone, as an Exception leaves none.
   */
  public function testAnErrorLeavesNoHalfOfAClone(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'mcp_tools']);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    FieldStorageConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'type' => 'entity_reference', 'settings' => ['target_type' => 'node']])->save();
    FieldConfig::create(['field_name' => 'field_related', 'entity_type' => 'node', 'bundle' => 'article', 'label' => 'Related'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
    $related = Node::create(['type' => 'article', 'title' => 'Related page']);
    $related->save();
    $node = Node::create(['type' => 'article', 'title' => 'Source', 'field_related' => [$related->id()]]);
    $node->save();
    // Both copies are saved by the time the audit line is written.
    $logger = $this->createStub(AuditLogger::class);
    $logger->method('logSuccess')->willThrowException(new \TypeError('A hook with a wrong type.'));
    $this->container->set('mcp_tools.audit_logger', $logger);
    $result = $this->container->get('mcp_tools_entity_clone.entity_clone')->cloneWithReferences('node', $node->id(), ['field_related']);
    $this->assertFalse($result['success']);
    $this->assertStringContainsString('A hook with a wrong type.', $result['error']);
    $this->assertSame(2, (int) $this->container->get('entity_type.manager')->getStorage('node')->getQuery()->accessCheck(FALSE)->count()->execute(), 'Half a clone was left.');
  }

}
