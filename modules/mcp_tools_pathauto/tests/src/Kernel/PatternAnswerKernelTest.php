<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_pathauto\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\node\Entity\NodeType;
use Drupal\KernelTests\KernelTestBase;
use Drupal\pathauto\Entity\PathautoPattern;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * A pattern made by the tool is answered as Pathauto stored it.
 *
 * Pathauto trims a pattern and puts a slash in front when it saves it.
 * The answer gave the pattern as sent, so a model compared it with what
 * the site lists and saw another one.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_pathauto')]
final class PatternAnswerKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'path', 'path_alias', 'token', 'ctools', 'pathauto', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_pathauto'];

  /**
   * The answer's pattern is the stored one.
   */
  public function testTheAnswerIsTheStoredPattern(): void {
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'pathauto', 'mcp_tools']);
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);

    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_pathauto_create');
    foreach (['id' => 'articles', 'label' => 'Articles', 'pattern' => ' articles/[node:title] ', 'entity_type' => 'node'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $result = $tool->getResult();
    $this->assertTrue($result->isSuccess());
    $stored = PathautoPattern::load('articles')->getPattern();
    $this->assertSame('/articles/[node:title]', $stored);
    $this->assertSame($stored, $result->getContextValues()['pattern'] ?? NULL);

    // A bundle the entity type does not have is refused: the pattern would
    // match nothing, and the README said bundles are checked.
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_pathauto_create');
    foreach (['id' => 'typo', 'label' => 'Typo', 'pattern' => 'a/[node:title]', 'entity_type' => 'node', 'bundle' => 'artcile'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $this->assertFalse($tool->getResult()->isSuccess(), 'A pattern for a bundle that is not there was made.');
    $this->assertNull(PathautoPattern::load('typo'));
    $this->assertStringContainsString('article', (string) $tool->getResult()->getMessage());
  }

}
