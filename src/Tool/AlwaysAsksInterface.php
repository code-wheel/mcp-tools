<?php

declare(strict_types=1);

namespace Drupal\mcp_tools\Tool;

/**
 * A tool whose strong calls need a person's yes on every site.
 *
 * For other tools, a client that cannot ask its user gets a strong call run
 * or refused as the site's setting says (access.confirm_destructive_tools).
 * For these the site's setting does not decide: a call that would ask
 * (reasonToAsk() gives a reason) runs only after the client's user said
 * yes, or a person approved it in Drupal (the approval queue). Enabling a
 * module, which runs code on the site, is one.
 */
interface AlwaysAsksInterface extends AsksFirstInterface {
}
