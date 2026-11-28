# MCP Tools - Views

Views creation and management for MCP Tools.

## Tools (7)

| Tool | Description |
|------|-------------|
| `mcp_create_view` | Create custom views |
| `mcp_create_content_list_view` | Quick content listing view |
| `mcp_update_view` | Change a view: content type, sort, items a page, page path, label |
| `mcp_delete_view` | Remove custom views |
| `mcp_add_view_display` | Add display to existing view |
| `mcp_enable_view` | Enable a view |
| `mcp_disable_view` | Disable a view |

## Requirements

- mcp_tools (base module)
- drupal:views

## Installation

```bash
drush en mcp_tools_views
```

## Example Usage

### Quick Content List

```
User: "Create a view showing recent articles"

AI calls: mcp_create_content_list_view(
  id: "recent_articles",
  label: "Recent Articles",
  content_type: "article",
  page_path: "/articles",
  items_per_page: 10
)
```

### Add Block Display

```
User: "Add a block display to the articles view"

AI calls: mcp_add_view_display(
  view_id: "recent_articles",
  display_type: "block",
  items_per_page: 5
)
```

## Safety Features

- **Core views protected:** six core views (frontpage, taxonomy_term, content, files, user_admin_people, watchdog) cannot be deleted
- **Validation:** View configuration validated before save
- **Audit logging:** All view operations logged
