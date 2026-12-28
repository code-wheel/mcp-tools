# Troubleshooting

Common issues and fixes for MCP Tools.

## Quick checks

- Run `drush mcp:server-smoke --server=default` to validate dependencies and profile config.
- Inspect the active profile with `drush mcp:server-info --server=default --tools --resources --prompts`.

## Remote HTTP (mcp_tools_remote)

- **404 Not found**: remote transport is disabled or blocked by IP/Origin allowlists. Check `/admin/config/services/mcp-tools/remote`.
- **401 Authentication required**: missing or invalid API key. Send `Authorization: Bearer <token>` or `X-MCP-Api-Key: <token>`.
- **403 Access denied**: server profile access callback blocked the request, or scopes are disallowed for the profile.
- **406 Not acceptable**: the endpoint requires `Accept: application/json, text/event-stream` for POST and `Accept: text/event-stream` for GET.
- **500 Missing dependency**: install `mcp/sdk` via Composer for Streamable HTTP support.
- **403 Forbidden: Invalid Host header**: mcp/sdk 0.3+ enables DNS-rebinding protection that only allows localhost by default. Add your site's public hostname (or full origin, e.g. `https://example.com`) to Allowed origins at `/admin/config/services/mcp-tools/remote`, or `drush config:set mcp_tools_remote.settings allowed_origins.N example.com`, where N is one past the highest index already there (`drush config:get mcp_tools_remote.settings allowed_origins` shows them; 0 for the first; a used N replaces that entry). The site's log names the refused host and gives the command with its N. Wildcard patterns (`*.example.com`) are matched by the module's own Origin check but not by the SDK host check, so list the exact endpoint hostname too.
- **Execution user errors**: set a valid uid in remote settings. If uid 1 is configured, the "Use site admin (uid 1)" checkbox must be enabled.

## Hosted connectors (Claude.ai and other web apps)

- **Claude says the site "refused Claude's request" after you logged in, and the site's log has nothing**: something in front of the site stopped the request. Cloudflare blocks AI agents by default on new domains, among them Claude's (`Claude-User`), on every path but `/.well-known`, with a 403 "Your request was blocked." So the login and the token work and the tool calls never reach Drupal. Let the agent through for `/_mcp_tools` (in Cloudflare: Security, Bots, or a WAF custom rule that skips for that path). A Cloudflare quick tunnel (`trycloudflare.com`) blocks it with no setting to change: use another tunnel to try a connector.
- **403 Forbidden: Invalid Host header** after the login: the site's public host name is not in Allowed origins (above).
- **"The 'grant simple_oauth codes' permission is required."** on the consent page: the person approving the app needs that permission (Simple OAuth's). Give it to the roles of the people who may connect an app.

## STDIO (mcp_tools_stdio)

- Ensure `mcp_tools_stdio` is enabled.
- **"Instead of calling drush, call dr"**, or a client that stopped connecting after an update to Drush 15: Drush 15 has no `drush` command. In the client's config, put the full path of the site's `vendor/bin/dr` in place of `drush`, take out `--root`, and write `--uri` as `--url`. Or run `vendor/bin/dr mcp-tools:setup` again: it makes that change to an entry it wrote and keeps its options. (Setup also enables the site-building submodules and the safety settings, as on a new site: change the line by hand on a site you narrowed.)
- Run `drush mcp-tools:serve --uid=1` (or a dedicated MCP user) to avoid anonymous access.
- **Changes made elsewhere do not show**: the server is one long-running process. It reads content, config, State, permissions and field lists fresh on every call. A new language, a workflow put on a content type, or a newly installed module only show after the client restarts the server.

## Tool list is smaller than expected

- **Gateway mode** only exposes `mcp_tools_discover_tools`, `mcp_tools_get_tool_info`, and `mcp_tools_execute_tool`.
- **include_all_tools** is off by default; only Tool API plugins from providers starting with `mcp_tools` are listed.
- **With include_all_tools on,** another module's tools are listed only if that module is ticked under "Tools of other modules" on the MCP Tools settings page. A module enabled after that choice was saved is not ticked.
- Ensure needed submodules are enabled and the execution user has the matching "Use MCP ..." permissions.

## Resources or prompts missing

- Confirm the server profile has `enable_resources` / `enable_prompts` enabled.

## Scope mismatches

- Scopes are intersected across global settings, server profile scopes, and (for HTTP) API key scopes.
- Use `mcp_tools.settings` and `mcp_tools.servers` to confirm allowed scopes.
- "The tool ... says it is destructive, and this site runs such a tool only after the user confirmed it": the site insists on a yes for a tool that destroys something, and nobody could be asked. That is a client without MCP elicitation, MCP Server, or the Drupal AI bridge. A site installed with 1.0.0-beta22 or later insists. The cache tools count too. To run such tools without a question, untick "Strong calls need a confirmation" on the settings form, or `drush config:set mcp_tools.settings access.confirm_destructive_tools 0 -y`. With `mcp_tools_approval` enabled, the call waits for a person instead: "This call now waits as approval request #N"; approve it under Reports, "MCP tool call approvals", then make the same call again.
- The recipe tools or other admin tools are missing over STDIO: the site does not allow the `admin` scope. A new site allows `read` and `write`. From 1.0.0-beta21 `--scope` and a server profile get no more than that, and the command says so on stderr. Tick "admin" under "Allowed scopes" on the settings form, or run `drush config:set mcp_tools.settings access.allowed_scopes '[read, write, admin]' --input-format=yaml -y`.
- The audit log is Drupal's log. Enable `dblog` or `syslog` to keep it. `dblog` trims old rows, so send the log off the server with `syslog` if you need it to last.

## Streamable HTTP session issues

- Streamable HTTP requires the `Mcp-Session-Id` header after initialize. Confirm your client supports MCP 2025-06-18.
