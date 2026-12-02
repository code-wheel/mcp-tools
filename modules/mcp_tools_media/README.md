# MCP Tools - Media

Media type and entity management for MCP Tools.

## Tools (7)

| Tool | Description |
|------|-------------|
| `mcp_create_media_type` | Create media types |
| `mcp_delete_media_type` | Remove media types |
| `mcp_upload_file` | Upload files (base64 support) |
| `mcp_create_media` | Create media entities |
| `mcp_delete_media` | Delete a media item; says which content used it |
| `mcp_list_media_types` | List available media types |
| `mcp_generate_alt_text` | Write the alt text of an image with the client's own model, always as a new revision, in one language where the image field is translated (needs a client that supports MCP sampling) |

## Requirements

- mcp_tools (base module)
- drupal:media

## Installation

```bash
drush en mcp_tools_media
```

## Example Usage

### Upload an Image

```
User: "Upload this logo image"

AI calls: mcp_upload_file(
  filename: "logo.png",
  data: "base64-encoded-data...",
  directory: "public://logos"
)
```

### Create Media Entity

```
User: "Create a media entity for the uploaded image"

AI calls: mcp_create_media(
  bundle: "image",
  name: "Company Logo",
  source_field_value: 123
)
```

## Safety Features

- **File validation:** a list of dangerous extensions is refused
- **Directory permissions:** Files only uploaded to allowed directories
- **Size limit:** files up to 10 MB
- **Audit logging:** All media operations logged
