# MCP Tools - Policy for MCP Server

Experimental. For a site that serves tools through
[MCP Server](https://www.drupal.org/project/mcp_server) 2.x and its
[Tool Bridge](https://www.drupal.org/project/mcp_server_tool_bridge),
not through MCP Tools' own server.

## What it does

MCP Server runs a Tool API tool for any user who has the tool's
permission. This module adds the rules of MCP Tools for every Tool API
tool that is called on MCP Server's HTTP endpoint (`/mcp`), whichever
module the tool comes from:

- **Scopes and modes.** A write tool needs the `write` scope and a
  trigger tool the `admin` scope. A connection of MCP Server gets the
  default scopes of `mcp_tools.settings`. Read-only mode refuses every
  write. So does config-only mode, unless it allows every kind of write:
  nothing says what a tool of another module writes.
- **Write limits.** A write counts against the write limits, a trigger
  against the structure limit, a write that declares itself destructive
  against the delete limit.
- **Audit log.** A write or trigger call that ran has a line in the
  audit log, with the tool, its arguments (secrets taken out) and
  whether it worked. A call these rules refuse has one too, with the
  reason.

- **Origin.** A request a browser on another site sends (its `Origin`
  is not this site) is refused, as MCP Tools' own endpoint refuses it.
  The MCP specification asks a server to check it. Other sites a browser
  client may call from are those in MCP Tools' `allowed_origins` (the
  remote settings). Clients that are not browsers send no Origin.

A call that is refused never reaches MCP Server. The client gets a tool
result marked as an error whose text says why: "Access denied.", or the
limit and how many seconds to wait.

MCP Tools' own tools are not judged here. They check the same rules
themselves, also when MCP Server runs them.

## Setup

```bash
drush en mcp_tools_policy
```

There is nothing to configure. The settings are those of MCP Tools
(`/admin/config/services/mcp-tools`): default scopes, read-only mode,
rate limiting, audit logging.

Mind the default scopes. They are `read` on a fresh site, so with this
module on, write tools of other modules are refused on MCP Server until
you add `write`.

## In one step

```bash
drush en mcp_tools_policy
drush mcp-tools:bridge              # every enabled MCP Tools tool
drush mcp-tools:bridge --read-only  # only the tools that read
drush mcp-tools:bridge --remove     # take MCP Tools' mappings away
```

```bash
drush mcp-tools:bridge --gateway    # only the gateway's three tools
```

Tool Bridge serves a Tool API tool once it has a config of its own (a
form per tool). The command makes one for each tool of an enabled MCP
Tools module, named as the tool (clients see `tool_api__<tool id>`), and
leaves the mappings of other modules alone. A run again maps only what is
new. Many tools cost a client many tokens on every connection (about 300
a tool): map the submodules you use, or use `--read-only`.

## The gateway on MCP Server

`mcp_gateway_find`, `mcp_gateway_describe` and `mcp_gateway_run` are the
gateway of MCP Tools' own server as Tool API tools. Mapped alone (with
`--gateway`), they give a client of MCP Server every MCP Tools tool for
about 660 tokens a connection; mapped one by one, each tool costs some
300. Their descriptions name the tools as `--gateway` maps them
(`tool_api__mcp_gateway_run`); what they answer uses the name of the
mapping, also one made by hand under a name of its own.

- **The tool that is run keeps its rules.** Run calls it through MCP
  Tools' policy, as a call by its own name would go: its permission and
  access check, the scopes and modes, the limits, the audit line, and a
  yes before a tool that says it is destructive (refused here, where
  nobody can be asked, on a site that insists on one, or held for a
  person where the approval submodule is on).
- **MCP Tools' tools only.** Another module's tool is mapped on the
  bridge's form or not at all: that form is the site builder's list of
  them, and the door above judges them.
- **Clients are told run may change the site.** It is declared a
  write that may be destructive and is not safe to repeat, so a client
  that asks its user before a write asks before run too. On the site it
  asks for what a read needs (the permission, the read scope) and no yes
  of its own: the tool it runs decides, and in a read session a write
  tool is refused by its own access check.
- **`--read-only` does not go with `--gateway`**: it would leave out run.
  Give MCP Server's connections only the read scope instead (Default
  scopes, in MCP Tools' settings). `--remove --gateway` takes away the
  three only; `--remove` alone takes away every mapping the command
  made. Tools still mapped one by one are sent to a client beside the
  three: the command says how many.
- **Permission:** `mcp_tools use gateway` (restricted) to call the three,
  and each tool's own permission to run it.
- **Never on MCP Tools' own server or in Drupal AI**, which have the
  gateway already, and never among the tools it finds.

## How

It is a PSR-15 middleware tagged `mcp_server.transport_middleware`,
the place MCP Server documents for such rules. It runs before the MCP
SDK sees the request. How a call ended comes from the SDK's
`ResponseEvent` and `ErrorEvent`.

## What it does not do

- **MCP Server over STDIO.** There is no HTTP stack there, so none of
  this holds.
- **Tools that are not Tool API tools.** MCP Server can also have tools
  of its own kind (its `#[Tool]` plugins). This module only knows the
  ones the Tool Bridge exposes. The others run as before.
- **It cannot ask.** MCP Tools' own server asks the user of the client
  before a destructive tool. Here nobody can be asked. So on a site
  that insists on a yes (the setting "Strong calls need a
  confirmation", on for a site installed with 1.0.0-beta22 or later) a
  tool that declares itself destructive is refused. On a site that does
  not insist it runs.
- **It cannot see whether a failed call had run.** A call that comes
  back as an error keeps its count against the limit and gets an audit
  line that says it failed, also when Tool API refused it for its input
  or its access check. MCP Tools' own server knows the difference and
  gives the count back.
- **Several messages in one POST** are refused, and none of them runs: send
  one message per request. MCP has asked for that since its 2025-06-18
  version, and MCP SDK 0.10 holds to it by itself.
- **Other callers.** ECA, Drupal AI agents and code of the site call
  tools without MCP Server and are not covered.

## Tested against

MCP Server 2.0.0-beta8, MCP Server Tool Bridge 1.0.0-beta6, Tool API
1.0.0-beta12, mcp/sdk 0.10.0, with the official JS client over HTTP:
each release's checks run on the newest MCP Server and bridge. On MCP
Server 2.0.0-beta7, Bridge 1.0.0-beta5 and mcp/sdk 0.9.0 the module's
kernel tests last passed for 1.0.0-beta51; the checks no longer run
there. Before 1.0.0-beta51 this module wrote no audit line for calls
through MCP Server on mcp/sdk 0.10.
Both modules are in beta: a later release of theirs can change the
extension point this uses.
