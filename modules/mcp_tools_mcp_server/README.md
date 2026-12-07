# MCP Tools - MCP Server Bridge

**Deprecated (from 1.0.0-beta45).** MCP Server 1.x never had a release and
gets no Drupal 12. Use MCP Server 2.x with the
[MCP Server Tool Bridge](https://www.drupal.org/project/mcp_server_tool_bridge):
MCP Tools' tools work through it with nothing to enable here. This
submodule still ships and works: it stays while that bridge is
pre-release, and is removed one release after the bridge has a stable
release (that release will say so first).

**mcp_server 1.x only.** This submodule is not being ported to
mcp_server 2.x: for 2.x, use the
[MCP Server Tool Bridge](https://www.drupal.org/project/mcp_server_tool_bridge)
companion project. MCP Tools' tools work through it without any bridge on
this side (validated end-to-end, and re-checked weekly by the Bridge Compat
CI job). This submodule stays available for 1.x sites and as a fallback
while that bridge is pre-release.

Optional bridge for exposing MCP Tools via the `drupal/mcp_server` module.

## Overview

This module provides compatibility with the [MCP Server](https://www.drupal.org/project/mcp_server) Drupal module. If you're using `mcp_server` as your MCP transport, this bridge generates tool configurations for all enabled MCP Tools.

**Note:** For most users, the built-in `mcp_tools_stdio` (local) or `mcp_tools_remote` (HTTP) transports are recommended. This bridge is only needed if you specifically want to use the upstream `drupal/mcp_server` module.

## Requirements

- mcp_tools (base module)
- mcp_server:mcp_server (contrib module)

## Installation

```bash
composer require drupal/mcp_server
drush en mcp_tools_mcp_server
```

## Usage

Sync MCP Tools to MCP Server configurations:

```bash
# Enable read-only tools
drush mcp-tools:mcp-server-sync --enable-read

# Enable every synced tool, write tools too
drush mcp-tools:mcp-server-sync --enable
```

## How It Works

1. Scans all enabled MCP Tools submodules
2. Converts Tool API plugin definitions to MCP Server tool configurations
3. Registers tools with MCP Server's tool registry

This allows MCP Server to expose MCP Tools through its own transport mechanism.
