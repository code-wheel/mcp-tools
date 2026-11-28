<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Service;

use Drupal\Core\Session\AccountInterface;

/**
 * Who a valid login token is, and what it may do.
 */
final class BearerGrant {

  /**
   * A grant of a valid token.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account the call runs as.
   * @param string[] $scopes
   *   Our scopes (read, write, admin) the token carries.
   * @param string $client
   *   The client the token was issued to, for the limits and the log.
   */
  public function __construct(
    public readonly AccountInterface $account,
    public readonly array $scopes,
    public readonly string $client,
  ) {}

}
