# MCP Tools - Sitemap

Simple XML Sitemap integration for MCP Tools. Manage sitemap variants, settings, entity inclusion configuration, and regeneration.

## Tools (7)

| Tool | Description |
|------|-------------|
| `mcp_sitemap_status` | Get sitemap generation status |
| `mcp_sitemap_list` | List all sitemap variants |
| `mcp_sitemap_get_settings` | Get settings for a sitemap variant |
| `mcp_sitemap_update_settings` | Update sitemap settings (write) |
| `mcp_sitemap_regenerate` | Regenerate sitemap(s) (write) |
| `mcp_sitemap_entity_settings` | Get entity inclusion settings |
| `mcp_sitemap_set_entity` | Set entity inclusion settings (write) |

## Requirements

- mcp_tools (base module)
- simple_sitemap:simple_sitemap (contrib module)

## Installation

```bash
drush en mcp_tools_sitemap
```

## Example Usage

### Update Sitemap Settings

```
User: "Enable cron generation and set max links to 2000"

AI calls: mcp_sitemap_update_settings(
  variant: "default",
  settings: {
    "global": {
      "cron_generate": true,
      "max_links": 2000
    }
  }
)
```

### Configure Entity Inclusion

```
User: "Include blog posts in sitemap with high priority"

AI calls: mcp_sitemap_set_entity(
  entity_type: "node",
  bundle: "blog",
  settings: {
    "index": true,
    "priority": "0.8",
    "changefreq": "weekly",
    "include_images": true
  }
)
```

## Settings Reference

### Global Settings

| Setting | Type | Description |
|---------|------|-------------|
| `max_links` | integer | Maximum links per sitemap chunk |
| `cron_generate` | boolean | Enable automatic generation on cron |
| `cron_generate_interval` | integer | Hours between cron generations |
| `remove_duplicates` | boolean | Remove duplicate URLs |
| `skip_untranslated` | boolean | Skip untranslated content |
| `base_url` | string | Override base URL for sitemap |
| `xsl` | boolean | Enable XSL stylesheet |

### Entity Settings

| Setting | Type | Values | Description |
|---------|------|--------|-------------|
| `index` | boolean | true/false | Include in sitemap |
| `priority` | string | 0.0-1.0 | URL priority hint |
| `changefreq` | string | always, hourly, daily, weekly, monthly, yearly, never | Change frequency hint |
| `include_images` | boolean | true/false | Include images in sitemap |

## Safety Features

- **Write protection:** Modifying settings and regenerating requires write access via AccessManager
- **Audit logging:** All changes are logged for tracking
- **Validation:** Priority and changefreq values are validated before saving
- **Non-destructive:** Reading settings never modifies configuration
