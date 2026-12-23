<?php

declare(strict_types=1);

namespace Drupal\Tests\mcp_tools\Traits;

use PHPUnit\Framework\MockObject\Stub;

/**
 * Doubles made in setUp(): a mock only in the tests that set expectations.
 *
 * PHPUnit 12 reports a mock object a test sets no expectations on, and the
 * attribute that allows one (AllowMockObjectsWithoutExpectations) does not
 * exist in PHPUnit 11.5, which drupal.org's Upgrade Status runs on. A class
 * using this trait lists in TESTS_WITH_EXPECTATIONS, for each double it keeps
 * in a property, the tests that call expects() on it. The other tests get a
 * stub. A test missing from the list fails at its expects() call, since a
 * stub has none.
 */
trait StubUnlessExpectedTrait {

  /**
   * Makes a double kept in a property.
   *
   * @param string $property
   *   The property the double is kept in: a key of TESTS_WITH_EXPECTATIONS.
   * @param class-string<T> $class
   *   The class or interface to double.
   *
   * @return T&\PHPUnit\Framework\MockObject\Stub
   *   A mock in the tests listed for the property, a stub in the rest.
   *
   * @template T of object
   */
  protected function doubleFor(string $property, string $class): Stub {
    return in_array($this->name(), self::TESTS_WITH_EXPECTATIONS[$property], TRUE)
      ? $this->createMock($class)
      : $this->createStub($class);
  }

}
