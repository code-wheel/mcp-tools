# MCP Tools - Pathauto

URL alias pattern management for MCP Tools. Integrates with the Drupal Pathauto contrib module to create, update, delete patterns and bulk generate URL aliases.

## Tools (6)

| Tool | Description | Write Operation |
|------|-------------|-----------------|
| `mcp_pathauto_list_patterns` | List all URL alias patterns | No |
| `mcp_pathauto_get_pattern` | Get details of a specific pattern | No |
| `mcp_pathauto_create` | Create a new URL alias pattern | Yes |
| `mcp_pathauto_update` | Update an existing pattern | Yes |
| `mcp_pathauto_delete` | Delete a pattern | Yes |
| `mcp_pathauto_generate` | Bulk generate URL aliases | Yes |

## Requirements

- mcp_tools (base module)
- pathauto:pathauto (contrib module) - https://www.drupal.org/project/pathauto

## Installation

```bash
composer require drupal/pathauto
drush en pathauto mcp_tools_pathauto
```

## Example Usage

### Create Pattern for Articles

```
User: "Create a URL pattern for blog articles that uses /blog/[title]"

AI calls: mcp_pathauto_create(
  id: "blog_article",
  label: "Blog Article Pattern",
  pattern: "blog/[node:title]",
  entity_type: "node",
  bundle: "article"
)
```

### Disable a Pattern

```
User: "Disable the old news pattern"

AI calls: mcp_pathauto_update(
  id: "news_pattern",
  status: false
)
```

### Regenerate All Aliases (Update Existing)

```
User: "Regenerate all product page URLs"

AI calls: mcp_pathauto_generate(
  entity_type: "node",
  bundle: "product",
  update: true
)
```

## Bulk Generation Notes

- The generate tool processes up to 50 entities per call, in id order
- On a bigger site, call it again with `after` set to the answer's `next_after`, until `done` is true
- Use `update: false` (default) to only create missing aliases
- Use `update: true` to regenerate all aliases (useful after pattern changes)

## Safety Features

- **Write protection:** Pattern creation, updates, deletes, and bulk generation require write access via AccessManager
- **Audit logging:** All write operations are logged for tracking
- **Validation:** Entity types and bundle names are validated before pattern creation
- **Non-destructive defaults:** Bulk generation only creates missing aliases by default
