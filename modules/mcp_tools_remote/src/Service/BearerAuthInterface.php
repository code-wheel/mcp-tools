<?php

declare(strict_types=1);

namespace Drupal\mcp_tools_remote\Service;

use Symfony\Component\HttpFoundation\Request;

/**
 * Turns a Bearer value that is not one of our API keys into an account.
 *
 * Provided as the service mcp_tools_remote.bearer_auth by a module that
 * knows a login token (mcp_tools_oauth, on Simple OAuth). The endpoint
 * then runs the call as that account, with Drupal's permissions.
 */
interface BearerAuthInterface {

  /**
   * The grant of a valid token, or NULL.
   */
  public function authenticate(Request $request): ?BearerGrant;

  /**
   * The WWW-Authenticate value of a 401: where a client logs in.
   */
  public function challenge(Request $request): string;

}
