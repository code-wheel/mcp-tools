# MCP Tools - Content Moderation

Content moderation workflow tools for MCP Tools. Provides integration with Drupal's core Content Moderation module for managing editorial workflows, moderation states, and content transitions.

## Tools (8)

| Tool | Description |
|------|-------------|
| `mcp_moderation_get_workflows` | List all content moderation workflows with states and transitions |
| `mcp_moderation_get_workflow` | Get details of a specific workflow |
| `mcp_moderation_get_state` | Get current moderation state of an entity |
| `mcp_moderation_set_state` | Set moderation state (creates revision) |
| `mcp_moderation_get_history` | Get revision history with moderation states |
| `mcp_moderation_get_content_by_state` | List content in a specific state |
| `mcp_moderation_review_queue` | What waits for a person: every waiting state, oldest first, the moves out of it and, for who has "administer permissions", the roles that may make each |
| `mcp_moderation_set_workflow_types` | Put content types under a workflow or take them out (admin scope, asks first); not while their content waits in a draft |

## Requirements

- mcp_tools (base module)
- drupal:content_moderation (core)
- drupal:workflows (core)

## Installation

```bash
drush en mcp_tools_moderation
```

## Example Usage

### Check Content Moderation State

```
User: "What's the moderation state of node 123?"

AI calls: mcp_moderation_get_state(
  entity_type: "node",
  entity_id: 123
)

Response:
{
  "success": true,
  "data": {
    "entity_type": "node",
    "entity_id": 123,
    "label": "My Article",
    "bundle": "article",
    "workflow_id": "editorial",
    "current_state": {
      "id": "draft",
      "label": "Draft",
      "published": false
    },
    "available_transitions": [
      {"id": "submit_for_review", "label": "Submit for Review", "to_state": "review"}
    ]
  }
}
```

### Transition Content to Review

```
User: "Submit article 123 for review"

AI calls: mcp_moderation_set_state(
  entity_type: "node",
  entity_id: 123,
  state: "review",
  revision_message: "Submitted for editorial review"
)

Response:
{
  "success": true,
  "data": {
    "entity_type": "node",
    "entity_id": 123,
    "label": "My Article",
    "previous_state": "draft",
    "new_state": "review",
    "is_published": false,
    "changed": true,
    "message": "Moderation state changed from 'draft' to 'review'."
  }
}
```

## Safety Features

- **Transition validation:** Only valid transitions allowed based on workflow configuration
- **Permission checks:** User permissions validated before state changes
- **Revision tracking:** All state changes create new revisions with log messages
- **Audit logging:** All write operations logged for accountability

## Write Operations

The following tool requires write access:

- `mcp_moderation_set_state` - Modifies entity moderation state

Write access must be enabled in MCP Tools configuration.
