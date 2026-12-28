<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_structure\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\KernelTests\KernelTestBase;
use Drupal\mcp_tools\Tool\McpToolsToolBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\mcp_tools\Traits\RunsToolsTrait;

/**
 * A term that is there can be renamed and moved.
 *
 * No tool did it: the framework's jobs on beta32 found only a JSON:API
 * tool, in a module that is optional. A move is the risky part: under
 * itself or one of its own children the term leaves the tree.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_structure')]
final class TermUpdateKernelTest extends KernelTestBase {

  use UserCreationTrait;
  use RunsToolsTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'text', 'filter', 'taxonomy', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_structure',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'taxonomy', 'mcp_tools']);
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * Calls the tool as a model does: whether it worked, and what it said.
   *
   * @return array{0: bool, 1: string}
   *   Success, and the message.
   */
  private function update(array $input): array {
    $tool = $this->runTool('mcp_structure_update_term', $input);
    // The text a client gets, not the escaped one a web page shows.
    return [$tool->getResult()->isSuccess(), McpToolsToolBase::plainMessage($tool->getResult()->getMessage())];
  }

  /**
   * A term as stored now: its name and its parent's id.
   */
  private function stored(int $tid): array {
    $this->container->get('entity_type.manager')->getStorage('taxonomy_term')->resetCache();
    $term = Term::load($tid);
    return [$term->label(), (int) ($term->get('parent')->target_id ?? 0)];
  }

  /**
   * Rename, move by name, back to the top, and the refusals.
   */
  public function testATermIsRenamedAndMoved(): void {
    $fruit = Term::create(['vid' => 'tags', 'name' => 'Fruit']);
    $fruit->save();
    $apple = Term::create(['vid' => 'tags', 'name' => 'Aple', 'parent' => $fruit->id()]);
    $apple->save();
    $red = Term::create(['vid' => 'tags', 'name' => 'Red', 'parent' => $apple->id()]);
    $red->save();
    $fruitId = (int) $fruit->id();
    $appleId = (int) $apple->id();
    $redId = (int) $red->id();

    [$ok, $said] = $this->update(['tid' => $appleId, 'name' => 'Apple']);
    $this->assertTrue($ok, $said);
    $this->assertSame(['Apple', $fruitId], $this->stored($appleId));
    $this->assertStringContainsString("'Aple'", $said);
    $this->assertStringContainsString("'Apple'", $said);

    // A move by the parent's name, then to the top level.
    [$ok, $said] = $this->update(['tid' => $redId, 'parent' => 'Fruit']);
    $this->assertTrue($ok, $said);
    $this->assertSame(['Red', $fruitId], $this->stored($redId));
    $this->assertStringContainsString("'Fruit'", $said);
    [$ok, $said] = $this->update(['tid' => $redId, 'parent' => '0']);
    $this->assertTrue($ok, $said);
    $this->assertSame(['Red', 0], $this->stored($redId));

    // Under itself or its own child: refused, nothing changed.
    [$ok, $said] = $this->update(['tid' => $fruitId, 'parent' => (string) $appleId]);
    $this->assertFalse($ok, 'A term was moved under its own child.');
    $this->assertSame(['Fruit', 0], $this->stored($fruitId));
    [$ok] = $this->update(['tid' => $fruitId, 'parent' => 'Fruit']);
    $this->assertFalse($ok, 'A term was moved under itself.');

    // A name another term of the vocabulary has.
    [$ok, $said] = $this->update(['tid' => $redId, 'name' => 'Fruit']);
    $this->assertFalse($ok, 'Two terms of one vocabulary got the same name.');
    $this->assertSame(['Red', 0], $this->stored($redId));

    // Nothing to change, and a term that is not there.
    [$ok] = $this->update(['tid' => $redId]);
    $this->assertFalse($ok, 'A call that changes nothing said success.');
    [$ok, $said] = $this->update(['tid' => 999, 'name' => 'X']);
    $this->assertFalse($ok);
    $this->assertStringContainsString('mcp_structure_get_vocabulary', $said);
  }

  /**
   * Who may not edit the term gets a refusal, whatever the scope says.
   */
  public function testWhoMayNotEditTheTermIsRefused(): void {
    $term = Term::create(['vid' => 'tags', 'name' => 'Kept']);
    $term->save();
    $this->setUpCurrentUser([], ['mcp_tools use structure', 'access content']);

    [$ok, $said] = $this->update(['tid' => (int) $term->id(), 'name' => 'Changed']);
    $this->assertFalse($ok, $said);
    $this->assertStringNotContainsString("'mcp_tools use", $said, 'The tool itself has to refuse, not its permission.');
    $this->assertSame('Kept', $this->stored((int) $term->id())[0]);
  }

}
