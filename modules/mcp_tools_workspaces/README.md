# MCP Tools - Workspaces

Stage what AI tool calls change in a core Workspace, so a person looks at it
before it goes live.

## What it does

Name a workspace, and every tool call of MCP Tools, from any way in (our MCP
server, MCP Server's bridge with `mcp_tools_policy`, Drupal AI), runs in
that workspace:

- Content that has revisions and a published flag (nodes, media, terms,
  menu links) is changed in the workspace only. The live site does not see
  it until a person publishes the workspace in Drupal's own Workspaces
  screens, or discards it.
- What core cannot stage, it refuses to save in a workspace, and the call
  says so.
- MCP Tools' own tools that change config are refused before they run: a
  config change cannot be staged and would go live at once.
- If the named workspace is not there, calls stop. Writes never fall back
  to the live site.

Publishing and discarding stay a person's work: no tool does it.

## Set it up

1. Enable the module (it needs core's Workspaces module).
2. Make a workspace at Configuration → Workflow → Workspaces, for example
   "AI".
3. Name it:

   ```bash
   drush config:set mcp_tools_workspaces.settings workspace ai
   ```

Empty (the default) means writes go live, as without this module.

## Limits

- One workspace for the whole site, not one per connection or user.
- Config, users and other things core does not stage are not staged.
  Undo (mcp_tools_undo) is the answer for those.
- Experimental: try it on a copy of your site first.
