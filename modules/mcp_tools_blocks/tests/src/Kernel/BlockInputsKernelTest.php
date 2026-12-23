<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_blocks\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\node\Entity\NodeType;
use Drupal\mcp_tools\Mcp\ToolApiCallToolHandler;
use Psr\Log\NullLogger;
use Drupal\mcp_tools\Mcp\ToolInputValidator;
use Drupal\mcp_tools\Mcp\ToolApiSchemaConverter;
use Mcp\Server\Session\SessionInterface;
use Symfony\Component\Uid\Uuid;
use Mcp\Schema\Request\CallToolRequest;
use Drupal\block\Entity\Block;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Visibility and settings of a block, as the two block tools take them.
 *
 * Placing a block took visibility keyed by condition; configuring one
 * wanted one condition with a "condition_id" key, and given the place
 * tool's shape it stored the wrong thing and said success. Both tools
 * merged in any setting, also one the block does not have.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_blocks')]
final class BlockInputsKernelTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'text', 'filter', 'node', 'path_alias', 'block', 'dblog', 'update', 'tool', 'mcp_tools', 'mcp_tools_blocks'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'mcp_tools']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('mcp_tools.access_manager')->setScopes(['read', 'write']);
  }

  /**
   * The stored visibility of a block, reloaded.
   */
  private function visibility(string $id): array {
    $this->container->get('entity_type.manager')->getStorage('block')->resetCache([$id]);
    return Block::load($id)->getVisibility();
  }

  /**
   * One shape of visibility for both tools, and the old one still read.
   */
  public function testVisibilityHasOneShape(): void {
    $service = $this->container->get('mcp_tools_blocks.block');
    $placed = $service->placeBlock('system_powered_by_block', 'content', ['id' => 'powered', 'visibility' => ['request_path' => ['pages' => '/about']]]);
    $this->assertTrue($placed['success'], (string) ($placed['error'] ?? ''));
    $this->assertSame('/about', $this->visibility('powered')['request_path']['pages']);

    // The place tool's shape, given to the configure tool.
    $configured = $service->configureBlock('powered', ['visibility' => ['request_path' => ['pages' => ['/contact', '/help']]]]);
    $this->assertTrue($configured['success'], (string) ($configured['error'] ?? ''));
    $stored = $this->visibility('powered');
    $this->assertSame("/contact\n/help", $stored['request_path']['pages'] ?? NULL, 'The place tool\'s shape was stored wrong: ' . json_encode($stored));
    $this->assertSame('request_path', $stored['request_path']['id']);

    // Roles as a list, and the conditions replace the ones there were.
    $service->configureBlock('powered', ['visibility' => ['user_role' => ['roles' => ['authenticated']]]]);
    $stored = $this->visibility('powered');
    $this->assertSame(['authenticated' => 'authenticated'], $stored['user_role']['roles']);
    $this->assertArrayNotHasKey('request_path', $stored);

    // Pages of one content type, under its old name as well.
    foreach (['entity_bundle:node', 'node_type'] as $name) {
      $this->assertTrue($service->configureBlock('powered', ['visibility' => [$name => ['bundles' => ['article']]]])['success']);
      $stored = $this->visibility('powered');
      $this->assertSame(['article' => 'article'], $stored['entity_bundle:node']['bundles'] ?? NULL, $name . ': ' . json_encode($stored));
      $this->assertSame('@node.node_route_context:node', $stored['entity_bundle:node']['context_mapping']['node']);
    }

    // The configure tool's old shape still works.
    $service->configureBlock('powered', ['visibility' => ['condition_id' => 'request_path', 'pages' => '/old']]);
    $this->assertSame('/old', $this->visibility('powered')['request_path']['pages']);
  }

  /**
   * A setting the block does not have is refused, by both tools.
   */
  public function testASettingTheBlockDoesNotHaveIsRefused(): void {
    $service = $this->container->get('mcp_tools_blocks.block');
    $placed = $service->placeBlock('system_powered_by_block', 'content', ['id' => 'p2', 'settings' => ['items_per_page' => 5]]);
    $this->assertFalse($placed['success'], 'A block was placed with a setting it does not have.');
    $this->assertStringContainsString('items_per_page', $placed['error']);
    $this->assertNull(Block::load('p2'));

    $this->assertTrue($service->placeBlock('system_powered_by_block', 'content', ['id' => 'p3', 'settings' => ['label' => 'Powered']])['success']);
    $configured = $service->configureBlock('p3', ['settings' => ['no_such_setting' => 1]]);
    $this->assertFalse($configured['success'], 'A setting the block does not have was taken.');
    $this->assertStringContainsString('no_such_setting', $configured['error']);
    $this->assertTrue($service->configureBlock('p3', ['settings' => ['label_display' => '0']])['success']);
  }

  /**
   * The flat shape the release took is read, and a page must be a path.
   *
   * Seen in the framework's scoring: {"pages": "/user/login"} worked on the
   * release and was refused after the fix; "\\/user/register" was stored.
   */
  public function testFlatVisibilityAndPagesThatArePaths(): void {
    $service = $this->container->get('mcp_tools_blocks.block');
    $this->assertTrue($service->placeBlock('system_powered_by_block', 'content', ['id' => 'flat'])['success']);

    $result = $service->configureBlock('flat', ['visibility' => ['pages' => '/user/login']]);
    $this->assertTrue($result['success'], 'The flat page shape of the release was refused: ' . ($result['error'] ?? ''));
    $this->assertSame('/user/login', $this->visibility('flat')['request_path']['pages']);

    $service->configureBlock('flat', ['visibility' => ['pages' => '\\/user\\/register']]);
    $this->assertSame('/user/register', $this->visibility('flat')['request_path']['pages']);

    $bad = $service->configureBlock('flat', ['visibility' => ['request_path' => ['pages' => 'user/login']]]);
    $this->assertFalse($bad['success'], 'A page that is not a path was stored.');
    $this->assertSame('/user/register', $this->visibility('flat')['request_path']['pages']);

    $id = $service->configureBlock('flat', ['settings' => ['provider' => 'x']]);
    $this->assertFalse($id['success'], 'The provider was taken as a setting.');
    $this->assertStringNotContainsString('provider', explode('Its settings are:', $id['error'])[1]);
  }

  /**
   * A hidden label is hidden: Drupal shows any label_display not empty.
   */
  public function testAHiddenLabelIsHidden(): void {
    $service = $this->container->get('mcp_tools_blocks.block');
    $this->assertTrue($service->placeBlock('system_powered_by_block', 'content', ['id' => 'quiet', 'label' => 'Shh', 'label_display' => 'hidden'])['success']);
    $this->container->get('entity_type.manager')->getStorage('block')->resetCache(['quiet']);
    $this->assertSame('0', Block::load('quiet')->get('settings')['label_display'], 'label_display "hidden" was stored as a value Drupal shows.');
    $this->assertFalse($service->configureBlock('quiet', ['label_display' => 'sometimes'])['success']);
  }

  /**
   * A call with nothing to change names the options there are.
   *
   * "At least one configuration option must be provided." named none, 5
   * times in the framework's passes of beta29.
   */
  public function testNothingToChangeNamesTheOptions(): void {
    $this->container->get('mcp_tools_blocks.block')->placeBlock('system_powered_by_block', 'content', ['id' => 'p4']);
    $handler = new ToolApiCallToolHandler(
      $this->container->get('plugin.manager.tool'),
      new NullLogger(),
      FALSE,
      'mcp_tools',
      new ToolInputValidator(new ToolApiSchemaConverter(), new NullLogger()),
    );
    $session = $this->createStub(SessionInterface::class);
    $session->method('get')->willReturnArgument(1);
    $session->method('getId')->willReturn(Uuid::v4());

    $result = $handler->handle((new CallToolRequest('mcp_configure_block', ['block_id' => 'p4']))->withId(1), $session)->result;

    $this->assertTrue($result->isError);
    $this->assertStringContainsString('Pass at least one of: region, weight, label, label_display, status, visibility, settings.', $result->content[0]->text);
  }

  /**
   * The block list is searched, and gives a theme's regions when asked.
   *
   * It took no inputs. Models gave a theme and a search word, were refused
   * twice, and ran out of turns (framework jobs on beta33, 2026-11-26).
   */
  public function testTheBlockListIsSearchedAndGivesRegions(): void {
    $list = function (array $input): array {
      $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_list_available_blocks');
      foreach ($input as $key => $value) {
        $tool->setInputValue($key, $value);
      }
      $tool->execute();
      $this->assertTrue($tool->getResult()->isSuccess(), (string) $tool->getResult()->getMessage());
      return $tool->getResult()->getContextValues();
    };
    $all = $list([]);
    $found = $list(['query' => 'powered']);
    $this->assertSame(['system_powered_by_block'], array_column($found['blocks'], 'plugin_id'));
    $this->assertSame(1, $found['count']);
    $this->assertGreaterThan(1, $all['count']);

    $withRegions = $list(['theme' => 'stark', 'query' => 'powered']);
    $this->assertContains('content', array_column($withRegions['regions'] ?? [], 'id'), 'The theme\'s regions were not given.');

    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_list_available_blocks');
    $tool->setInputValue('theme', 'nope');
    $tool->execute();
    $this->assertFalse($tool->getResult()->isSuccess(), 'A theme that is not there was taken.');
  }

  /**
   * A block id that is off by its first part is answered with the right one.
   *
   * A model placed 'view:newest_courses-block_1', was told to list the
   * blocks, and spent a turn on it (framework run of 2026-11-27).
   */
  public function testANearBlockIdIsNamed(): void {
    $this->installConfig(['system']);
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_place_block');
    foreach (['plugin_id' => 'menu_block:main', 'region' => 'content'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $this->assertFalse($tool->getResult()->isSuccess());
    $this->assertStringContainsString('system_menu_block:main', (string) $tool->getResult()->getMessage(), 'The block meant was not named.');
  }

  /**
   * The block of a menu not made yet says to make the menu first.
   */
  public function testTheBlockOfAMenuNotMadeYet(): void {
    $tool = $this->container->get('plugin.manager.tool')->createInstance('mcp_place_block');
    foreach (['plugin_id' => 'system_menu_block:help', 'region' => 'content'] as $key => $value) {
      $tool->setInputValue($key, $value);
    }
    $tool->execute();
    $this->assertFalse($tool->getResult()->isSuccess());
    $this->assertStringContainsString('mcp_menus_create_menu', (string) $tool->getResult()->getMessage(), 'It did not say the menu is not made yet.');
  }

}
