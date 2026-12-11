# MCP Tools - Field Group

Groups the fields of a form or a display, with
[Field Group](https://www.drupal.org/project/field_group): details that open
and close, fieldsets, and tabs. The content types of Drupal CMS group their
fields this way.

## Requirements

- `mcp_tools`
- `drupal/field_group` (4.1 on Drupal 11, 5.x for Drupal 12)

## Tools (2)

| Tool | Description |
|------|-------------|
| `mcp_field_group_list` | The groups of a form or display, what each holds, and the fields in no group |
| `mcp_field_group_set` | Make or change a group: label, format (details, fieldset, tabs, tab, html_element, details_sidebar), the fields and groups it holds, its parent, weight and format settings |

The tools write the settings Field Group's own Manage form display and
Manage display write. A field is held by one group: put in another, it
leaves the first. A tab goes in a tabs group, and a tabs group holds tab
groups. Only fields shown on that form or display can be grouped: show a
hidden one first (`mcp_structure_set_field_widget` or
`mcp_structure_set_field_display`). A view mode or form mode with no
settings of its own is refused, as is a display that Layout Builder lays
out.

They need the write scope, the permission "Use MCP field group tools", and
Drupal's own permission for the form or display (for content: "administer
node form display" or "administer node display").
