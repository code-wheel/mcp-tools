<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools_image_styles\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Group;
use Drupal\image\Entity\ImageStyle;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\mcp_tools\Traits\ActsAsSiteAdminTrait;
use Drupal\responsive_image\Entity\ResponsiveImageStyle;

/**
 * Deleting an image style says what other config Drupal deletes with it.
 *
 * Config that depends on a style goes or changes when the style is
 * deleted: Drupal's own delete form lists it before the person says yes.
 * The tool looked in two places of its own (and one of them the wrong
 * one), found nothing, and deleted: a responsive image style that used the
 * style was deleted with it, with no word.
 */
#[RunTestsInSeparateProcesses]
#[Group('mcp_tools_image_styles')]
final class DeleteSaysWhatGoesKernelTest extends KernelTestBase {

  use ActsAsSiteAdminTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'file', 'image', 'breakpoint', 'responsive_image', 'dblog', 'update',
    'tool', 'mcp_tools', 'mcp_tools_image_styles',
  ];

  /**
   * A style another style depends on is not deleted without force.
   */
  public function testWhatDependsOnTheStyle(): void {
    $this->installConfig(['system', 'mcp_tools']);
    ImageStyle::create(['name' => 'hero', 'label' => 'Hero'])->save();
    ImageStyle::create(['name' => 'alone', 'label' => 'Alone'])->save();
    ResponsiveImageStyle::create([
      'id' => 'hero_responsive',
      'label' => 'Hero, responsive',
      'breakpoint_group' => 'responsive_image',
      'fallback_image_style' => 'hero',
    ])->addImageStyleMapping('responsive_image.viewport_sizing', '1x', [
      'image_mapping_type' => 'image_style',
      'image_mapping' => 'hero',
    ])->save();
    // Not about who may: see ActsAsSiteAdminTrait.
    $this->actAsSiteAdmin();
    $service = $this->container->get('mcp_tools_image_styles.image_style_service');

    $refused = $service->deleteImageStyle('hero');
    $this->assertFalse($refused['success'], 'A style that a responsive image style is made of was deleted with no question: ' . json_encode($refused));
    $this->assertStringContainsString('hero_responsive', json_encode($refused));
    $this->assertNotNull(ImageStyle::load('hero'));
    $this->assertNotNull(ResponsiveImageStyle::load('hero_responsive'));

    // With force it goes, and the answer says what went or changed with it.
    $forced = $service->deleteImageStyle('hero', TRUE);
    $this->assertTrue($forced['success'], json_encode($forced));
    $this->assertNull(ImageStyle::load('hero'));
    $gone = ResponsiveImageStyle::load('hero_responsive') === NULL;
    $this->assertStringContainsString('hero_responsive', json_encode($forced), 'The answer of a forced delete does not name the config that ' . ($gone ? 'was deleted' : 'was changed') . ' with the style.');

    // A style nothing depends on needs no force and names nothing.
    $plain = $service->deleteImageStyle('alone');
    $this->assertTrue($plain['success'], json_encode($plain));
  }

}
