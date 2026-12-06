<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote_media\Service;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use Psr\Http\Message\StreamInterface;

/**
 * Where a download is written, which takes no more than its cap.
 *
 * A write that takes less than it was given stops curl's transfer: a file
 * too large stops at the cap, not after all of it is in memory.
 */
final class CappedSink implements StreamInterface {

  use StreamDecoratorTrait;

  /**
   * The stream written to.
   */
  private StreamInterface $stream;

  /**
   * Whether more came than the cap.
   */
  public bool $over = FALSE;

  /**
   * Bytes taken so far.
   */
  private int $taken = 0;

  public function __construct(StreamInterface $stream, private readonly int $cap) {
    $this->stream = $stream;
  }

  /**
   * {@inheritdoc}
   */
  public function write($string): int {
    if ($this->taken + strlen($string) > $this->cap) {
      $this->over = TRUE;
      return 0;
    }
    $this->taken += strlen($string);
    return $this->stream->write($string);
  }

}
