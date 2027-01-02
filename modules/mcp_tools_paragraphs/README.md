# MCP Tools - Paragraphs

Drupal Paragraphs integration for MCP Tools. Provides tools for managing paragraph types and their fields.

## Requirements

- MCP Tools (mcp_tools)
- Paragraphs module (paragraphs); on Drupal 12, 1.24 or later

## Installation

1. Enable the Paragraphs module if not already enabled
2. Enable this module: `drush en mcp_tools_paragraphs`

## Available Tools

### mcp_paragraphs_list_types

List all paragraph types with their fields.

**Input:** None

### mcp_paragraphs_get_type

Get details of a specific paragraph type.

**Input:**
- `id` (required): Paragraph type machine name

### mcp_paragraphs_create_type

Create a new paragraph type.

**Input:**
- `id` (required): Machine name (lowercase, underscores)
- `label` (required): Human-readable name
- `description` (optional): Description text

### mcp_paragraphs_delete_type

Delete a paragraph type.

**Input:**
- `id` (required): Paragraph type machine name
- `force` (optional): kept for older callers; a type that paragraphs use is refused with it too

### mcp_paragraphs_add_field

Add a field to a paragraph type.

**Input:**
- `bundle` (required): Paragraph type machine name
- `field_name` (required): Field machine name (field_ prefix auto-added)
- `field_type` (required): Field type
- `label` (optional): Human-readable label
- `required` (optional): Whether field is required (default: false)
- `description` (optional): Help text
- `cardinality` (optional): 1 for single, -1 for unlimited (default: 1)
- `target_type` (optional): For entity_reference fields
- `target_bundles` (optional): For entity_reference fields, the bundles
  it may point to, by machine name, like `["image", "text"]`. A bundle
  that does not exist is refused, with the ones there are.
- `allowed_values` (optional): For list fields, a list of labels, whole
  numbers, or items like `{"value": "d", "label": "Draft"}`

**Available Field Types:**
- `string` - Plain text (255 chars max)
- `string_long` - Long plain text
- `text` - Formatted text (255 chars max)
- `text_long` - Long formatted text
- `text_with_summary` - Formatted text with summary
- `integer` - Integer number
- `decimal` - Decimal number
- `float` - Float number
- `boolean` - Checkbox
- `email` - Email address
- `link` - URL/Link
- `datetime` - Date and time
- `date` - Date only
- `image` - Image file
- `file` - Generic file
- `timestamp` - A timestamp
- `entity_reference` - Reference to another entity
- `paragraphs` - A field that holds paragraphs (nested)
- `list_string` - Select list (text keys)
- `list_integer` - Select list (integer keys)

**Example - Entity reference to media:**
```json
{
  "bundle": "hero_banner",
  "field_name": "background",
  "field_type": "entity_reference",
  "label": "Background Image",
  "target_type": "media",
  "target_bundles": ["image"]
}
```

**Example - Select list:**
```json
{
  "bundle": "call_to_action",
  "field_name": "style",
  "field_type": "list_string",
  "label": "Button Style",
  "allowed_values": ["Primary", "Secondary", "Outline"]
}
```

### mcp_paragraphs_delete_field

Remove a field from a paragraph type.

**Input:**
- `bundle` (required): Paragraph type machine name
- `field_name` (required): Field machine name (with or without field_ prefix)

## Access Control

Write operations (create, delete, add/delete fields) require:
- Write scope enabled for the MCP connection
- Site not in read-only mode

All write operations are logged via the AuditLogger.

## Paragraphs fields

A field that holds paragraphs is the `paragraphs` field type, in
`mcp_paragraphs_add_field` (paragraphs inside a paragraph type) and in
`mcp_structure_add_field` (paragraphs on a content type). It is an "Entity
reference revisions" field with the Paragraphs widget, and holds many
paragraphs unless `cardinality` says otherwise. `target_bundles` names
the paragraph types it takes; without it, it takes all of them.

```json
{
  "bundle": "accordion",
  "field_name": "items",
  "field_type": "paragraphs",
  "label": "Accordion Items",
  "target_bundles": ["accordion_item"]
}
```

`mcp_create_content` and `mcp_update_content` fill it: give each
paragraph with its type and fields, like
`"field_sections": [{"type": "text", "field_body": "Hello"}]`.

A plain `entity_reference` field that points at paragraphs is not one
Paragraphs supports.
