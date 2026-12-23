<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Unit;

use PHPUnit\Framework\Attributes\Group;
use Drupal\Tests\UnitTestCase;

/**
 * What Drupal 11 deprecates and Drupal 12 or 13 refuses, kept out.
 *
 * No .module file holds code: every hook is a method of a class in
 * src/Hook. Drupal 11.5 deprecates code in .module files ("must be
 * converted before drupal:13.0.0"), seen in the Drupal 12 rc1 trial. Until
 * 1.0.0-beta51 the files held #[LegacyHook] functions for Drupal 10 and
 * 11.0; from beta52 the module needs Drupal 11.4, which calls the hook
 * classes itself.
 */
#[Group('mcp_tools')]
final class Drupal13ReadyTest extends UnitTestCase {

  /**
   * The module's root folder.
   */
  private function root(): string {
    return dirname(__DIR__, 3);
  }

  /**
   * No .module file has a function, with or without #[LegacyHook].
   */
  public function testNoModuleFileHoldsAFunction(): void {
    $this->assertFileExists($this->root() . '/mcp_tools.info.yml', 'The root is wrong.');
    $files = new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root(), \FilesystemIterator::SKIP_DOTS)), '/\.module$/');
    $found = [];
    foreach ($files as $file) {
      foreach (file((string) $file, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if (preg_match('/^\s*function (\w+)\(/', $line, $match)) {
          $found[] = substr((string) $file, strlen($this->root()) + 1) . ': ' . $match[1];
        }
      }
    }
    $this->assertSame([], $found, "These functions are code in a .module file, deprecated from Drupal 11.5: move each into a #[Hook] method of a class in src/Hook.\n" . implode("\n", $found));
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
