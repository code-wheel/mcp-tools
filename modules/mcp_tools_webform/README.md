# MCP Tools - Webform

Webform creation and submission management for MCP Tools.

## Tools (7)

| Tool | Description |
|------|-------------|
| `mcp_list_webforms` | List webforms, all or by `search` and `limit` |
| `mcp_get_webform` | Get webform details |
| `mcp_get_webform_submissions` | Get form submissions |
| `mcp_create_webform` | Create new webforms |
| `mcp_update_webform` | Update webform settings |
| `mcp_delete_webform` | Delete webforms |
| `mcp_delete_webform_submission` | Delete individual submissions |

## Requirements

- mcp_tools (base module)
- webform:webform

## Installation

```bash
drush en mcp_tools_webform
```

## Example Usage

### Create a Contact Form

```
User: "Create a contact form"

AI calls: mcp_create_webform(
  id: "contact",
  title: "Contact Us",
  elements: {
    name: {
      "#type": "textfield",
      "#title": "Your Name",
      "#required": true
    },
    email: {
      "#type": "email",
      "#title": "Email Address",
      "#required": true
    },
    subject: {
      "#type": "textfield",
      "#title": "Subject",
      "#required": true
    },
    message: {
      "#type": "textarea",
      "#title": "Message",
      "#required": true
    }
  }
)
```

### View Submissions

```
User: "Show me recent contact form submissions"

AI calls: mcp_get_webform_submissions(
  webform_id: "contact",
  limit: 10
)
```

## Elements

Elements are keyed by name. Each one needs a `#type`. Properties can be
written as webform's YAML has them (`#title`) or without the `#`
(`title`): both are stored as `#title`. An element inside a fieldset
goes inside it, keyed by its name. An element with no type is refused.
To add or change some elements and keep the others, pass them to
`mcp_update_webform` as `set_elements`: there is no need to read or resend
the rest. `elements` replaces all of them.

## Safety Features

- **Element validation:** an element with no type is refused before save,
  and Webform's own elements validator checks the rest, as its source
  editor does: no element is removed from a webform that has results
- **Audit logging:** All webform operations logged
