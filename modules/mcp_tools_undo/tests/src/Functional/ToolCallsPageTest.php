<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_undo\Functional;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\node\Entity\Node;
use Drupal\Tests\BrowserTestBase;

/**
 * A person sees what tool calls changed, and undoes one from Reports.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_undo')]
final class ToolCallsPageTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['node', 'tool', 'mcp_tools', 'mcp_tools_undo'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * The page lists the call, and its Undo puts the content back.
   */
  public function testAPersonUndoesACall(): void {
    $this->drupalCreateContentType(['type' => 'page']);
    $node = Node::create(['type' => 'page', 'title' => 'Before']);
    $node->save();
    $context = $this->container->get('mcp_tools.tool_call_context');
    $context->enter();
    $node->setTitle('Changed by a tool');
    $node->setNewRevision(TRUE);
    $node->save();
    $context->leave();

    $this->drupalLogin($this->drupalCreateUser(['view mcp tool calls']));
    $this->drupalGet('admin/reports/mcp-tool-calls');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('changed node ' . $node->id());
    $this->assertSession()->linkNotExists('Undo', 'Seeing is not undoing.');

    // An undo puts the page back: the person may edit it, as on the site
    // (since 1.0.0-beta43 an undo asks Drupal for each change).
    $this->drupalLogin($this->drupalCreateUser(['undo mcp tool calls', 'access content', 'edit any page content', 'revert page revisions']));
    $this->drupalGet('admin/reports/mcp-tool-calls');
    $this->clickLink('Undo');
    $this->submitForm([], 'Undo');
    $this->assertSession()->pageTextContains('Undone: 1 changes');
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $this->assertSame('Before', Node::load($node->id())->label());

    $this->drupalLogin($this->drupalCreateUser([]));
    $this->drupalGet('admin/reports/mcp-tool-calls');
    $this->assertSession()->statusCodeEquals(403);
  }

}
