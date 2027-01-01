# Quickstart

A working MCP server in a few minutes, on a local site.

## The short way

```bash
composer config minimum-stability beta
composer require drupal/mcp_tools
drush en mcp_tools -y
drush mcp-tools:setup
```

The first line lets Composer take betas: a new Drupal site takes stable
releases only, and MCP Tools has none yet.

Setup enables the server and the site-building tools, turns the safety on,
turns write limits on with room, and writes `.mcp.json` for Claude Code.
Open Claude Code in your project folder and ask. `drush mcp-tools:setup
--help` has the options (more tools, other modules' tools, no limits,
HTTP). The steps below are the same by hand.

## 1) Enable the modules

```bash
composer config minimum-stability beta
composer require drupal/mcp_tools
drush en mcp_tools mcp_tools_stdio mcp_tools_content mcp_tools_structure -y
```

Add the submodules you need. The README lists them.

## 2) Check that the server starts

```bash
drush mcp:server-smoke --server=default
```

## 3) Connect a client

```bash
drush mcp-tools:client-config > .mcp.json
```

That writes a config most MCP clients read. It starts the server like
this:

```bash
drush mcp-tools:serve --quiet --uid=1 --scope=read,write
```

Use `--scope=read` for a connection that cannot change anything, and
add `--gateway` for a model on your own machine. For anything but local
development, use a user of its own and not user 1.

[CLIENT_INTEGRATIONS.md](CLIENT_INTEGRATIONS.md) has examples for
Claude Code, Codex CLI, HTTP and local models.

## Optional: the development preset

```bash
drush mcp:dev-profile
```

It enables the usual submodules, turns read-only mode off, allows all
three scopes (also `admin`), and switches the audit log and the write
limits off. For a local site only.

## Tools of your own

Write a Tool API plugin. The server lists the plugins of modules whose
name starts with `mcp_tools`, and with `--all-tools` those of the other
modules ticked under "Tools of other modules" on the settings page (every
module's until that is saved).
