<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * What Drupal 11 deprecates and Drupal 12 or 13 refuses, kept out.
 *
 * Every function in a .module file is a #[LegacyHook] of a hook class.
 * Drupal 11.5 deprecates code in .module files ("must be converted before
 * drupal:13.0.0"), seen in the Drupal 12 rc1 trial. Drupal 11.1 and later
 * call the hook classes in src/Hook; Drupal 10 has none, so it calls the
 * #[LegacyHook] functions, which hand the work to those classes. Core does
 * not warn about a file whose functions are all marked so.
 */
#[\PHPUnit\Framework\Attributes\Group('mcp_tools')]
final class Drupal13ReadyTest extends UnitTestCase {

  /**
   * The module's root folder.
   */
  private function root(): string {
    return dirname(__DIR__, 3);
  }

  /**
   * Each .module function has the attribute on the line before it.
   */
  public function testEveryModuleFunctionIsALegacyHook(): void {
    $files = new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root(), \FilesystemIterator::SKIP_DOTS)), '/\.module$/');
    $bare = [];
    $seen = 0;
    foreach ($files as $file) {
      $lines = file((string) $file, FILE_IGNORE_NEW_LINES) ?: [];
      foreach ($lines as $i => $line) {
        if (preg_match('/^function (\w+)\(/', $line, $match)) {
          $seen++;
          if (trim($lines[$i - 1] ?? '') !== '#[LegacyHook]') {
            $bare[] = substr((string) $file, strlen($this->root()) + 1) . ': ' . $match[1];
          }
        }
      }
    }
    $this->assertGreaterThan(0, $seen, 'No .module functions were found: the root is wrong.');
    $this->assertSame([], $bare, "These functions are code in a .module file, deprecated from Drupal 11.5: move each into a #[Hook] method of a class in src/Hook, and keep it here as a #[LegacyHook] that calls it.\n" . implode("\n", $bare));
  }

  /**
   * Each browser test runs in its own process.
   *
   * Without the attribute a browser test is deprecated in Drupal 11.3 and
   * throws in Drupal 12 (seen on the undo tests, 2026-11-27).
   */
  public function testEveryBrowserTestRunsAlone(): void {
    $files = new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root(), \FilesystemIterator::SKIP_DOTS)), '#/tests/src/Functional(Javascript)?/.+Test\.php$#');
    $missing = [];
    foreach ($files as $file) {
      $code = (string) file_get_contents((string) $file);
      if (preg_match('/extends (BrowserTestBase|WebDriverTestBase)\b/', $code) && !str_contains($code, 'RunTestsInSeparateProcesses')) {
        $missing[] = substr((string) $file, strlen($this->root()) + 1);
      }
    }
    $this->assertSame([], $missing, 'These browser tests lack #[\\PHPUnit\\Framework\\Attributes\\RunTestsInSeparateProcesses].');
  }

}
