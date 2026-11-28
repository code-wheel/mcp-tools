# MCP Tools - Metatag

SEO metatag management for MCP Tools. Integrates with the Drupal Metatag contrib module to get and set metatags on entities.

## Tools (5)

| Tool | Description |
|------|-------------|
| `mcp_metatag_get_defaults` | Get default metatag configuration |
| `mcp_metatag_get_entity` | Get metatags for a specific entity |
| `mcp_metatag_set_entity` | Set metatags on an entity (write) |
| `mcp_metatag_list_groups` | List available metatag groups |
| `mcp_metatag_list_tags` | List all available metatag tags |

## Requirements

- mcp_tools (base module)
- metatag:metatag (contrib module)

## Installation

```bash
drush en mcp_tools_metatag
```

## Example Usage

### Set Basic SEO Metatags

```
User: "Update the SEO for the About Us page (node 15)"

AI calls: mcp_metatag_set_entity(
  entity_type: "node",
  entity_id: 15,
  tags: {
    "title": "About Us | Company Name",
    "description": "Learn about our company history, mission, and the team behind our success.",
    "robots": "index, follow"
  }
)
```

### Check Default Configurations

```
User: "What are the default metatags for articles?"

AI calls: mcp_metatag_get_defaults(
  type: "node__article"
)
```

## Safety Features

- **Write protection:** Setting metatags requires write access via AccessManager
- **Tag validation:** Invalid tag names are rejected with helpful error messages
- **Audit logging:** All metatag changes are logged for tracking
- **Revision support:** Changes create new entity revisions when supported
- **Non-destructive:** Existing tags are preserved unless explicitly overwritten
