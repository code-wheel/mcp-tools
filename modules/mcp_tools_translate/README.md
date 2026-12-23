# MCP Tools - Translate

Create linked content translations for Drupal nodes and paragraphs via
the Model Context Protocol (MCP). Designed for AI agents (Claude Code,
Claude Desktop, or any MCP client) that translate articles remotely
through the Drupal HTTP endpoint.

## Requirements

- Drupal 11.4 or later, or Drupal 12, with `content_translation`; `paragraphs` when the
  content has paragraphs
- `mcp_tools` module (1.0-beta7+) with `mcp_tools_remote` enabled
- An API key with `read` and `write` scopes

## Setup

### 1. Enable the module

```bash
drush en mcp_tools_translate -y
```

### 2. Verify permissions

The account the tools run as needs the **"Use MCP translation tools"**
permission (`mcp_tools use translation`). Check at `/admin/people/permissions#module-mcp_tools_translate`.

### 3. Create an API key

Make it at `/admin/config/services/mcp-tools/remote`, under "Make a key",
with the scopes read and write. Or with Drush:

```bash
drush mcp-tools:remote-key-create --label="Editor Name" --scopes=read,write
```

Save the key. It is shown only once. Revoke keys in the list on the same
page.

### 4. Configure the MCP connection

Add the server to your MCP client configuration.

**Claude Desktop** (`claude_desktop_config.json`):

```json
{
  "mcpServers": {
    "drupal": {
      "url": "https://example.com/_mcp_tools",
      "headers": {
        "Authorization": "Bearer YOUR_API_KEY"
      }
    }
  }
}
```

## Available tools

### `mcp_get_translation_status`

Check which languages a node has translations for.

**Input:**

| Parameter | Type | Required | Description |
|---|---|---|---|
| `nid` | integer | yes | Node ID |

**Output:**

```json
{
  "nid": 504,
  "title": "Opening Hours",
  "source_language": "en",
  "languages": {
    "en": { "language": "English", "is_source": true, "has_translation": true },
    "fr": { "language": "French", "is_source": false, "has_translation": false },
    "de": { "language": "German", "is_source": false, "has_translation": true },
    "it": { "language": "Italian", "is_source": false, "has_translation": false }
  }
}
```

### `mcp_get_translatable_content`

Extract all translatable text fields from a node and its paragraphs.
Call this before `mcp_translate_content` to know what to translate.

The output also includes `reading_order`: an ordered, nested outline (node
fields, then paragraphs with child paragraphs nested) so the article is
translated as one coherent document rather than field by field.

**Input:**

| Parameter | Type | Required | Description |
|---|---|---|---|
| `nid` | integer | yes | Node ID |

**Output:**

```json
{
  "nid": 504,
  "title": "Opening Hours",
  "type": "article",
  "source_language": "en",
  "existing_translations": ["en", "de"],
  "fields": {
    "title": { "type": "string", "value": "Opening Hours", "format": null },
    "field_description": { "type": "text_long", "value": "<p>Article description...</p>", "format": "basic_html" },
    "field_subtitle": { "type": "string", "value": "When we are open", "format": null }
  },
  "paragraphs": {
    "1234": {
      "type": "text",
      "fields": {
        "field_text": { "type": "text_long", "value": "<p>Paragraph content...</p>", "format": "basic_html" },
        "field_title": { "type": "string", "value": "Section Heading", "format": null }
      }
    },
    "1235": {
      "type": "button",
      "fields": {
        "field_link_text": { "type": "string", "value": "Learn more", "format": null }
      }
    }
  }
}
```

### `mcp_translate_content`

Create a linked translation for a node and all its paragraphs.
Requires `write` scope on the API key.

**Input:**

| Parameter | Type | Required | Description |
|---|---|---|---|
| `nid` | integer | yes | Source node ID |
| `language` | string | yes | Target language code, one of the site's languages (`fr`) |
| `translations` | map | yes | Translated field values (see below) |

**Translations map structure:**

```json
{
  "title": "Heures d'ouverture",
  "field_description": "<p>Description traduite...</p>",
  "field_subtitle": "Quand nous sommes ouverts",
  "paragraphs": {
    "1234": {
      "field_text": "<p>Contenu du paragraphe traduit...</p>",
      "field_title": "Titre de la section"
    },
    "1235": {
      "field_link_text": "En savoir plus"
    }
  }
}
```

**Field value formats:**

- **Text fields** (`text_long`, `text_with_summary`, `text`): pass a string.
  The translation keeps the text format of the source field. Or pass the
  full object if you need a different format.
- **String fields** (`string`): pass a string. One that is longer than
  the field's `max_length` (e.g. 100 chars for `field_link_text`) is
  refused, and the answer says how long it may be. Up to 1.0.0-beta21 it
  was cut without a word.
- **A summary**: a field with a summary takes
  `{"value": "...", "summary": "..."}`.
- **Paragraph IDs**: use the IDs returned by `mcp_get_translatable_content`.

**Output:**

```json
{
  "nid": 504,
  "language": "fr",
  "language_name": "French",
  "title": "Heures d'ouverture",
  "url": "/fr/node/504",
  "paragraphs_translated": 9,
  "message": "Translation to French created for 'Opening Hours'."
}
```

**Error cases:**

- Translation already exists: returns error with suggestion to use
  `mcp_update_content` instead.
- Invalid language code: returns error with available languages.
- Write access denied: API key needs `write` scope.
- Incomplete translation: if any translatable node field or paragraph field
  is missing or empty in the `translations` map, the tool **rejects the request
  and writes nothing**. The error includes a `missing` object
  (`node_fields` + `paragraphs` keyed by paragraph id) and a `hint` to
  re-translate the whole article. Provide a value for *every* field returned by
  `mcp_get_translatable_content` (repeat a value unchanged if it is identical in
  the target language). On success the result reports `fields_translated` and
  `paragraphs_translated` counts covering the whole article.

### `mcp_translate_get_entity` and `mcp_translate_entity`

For what is not a node: a term, a menu link, a media item, a content
block. A site in two languages has these in two languages too.

- `mcp_translate_get_entity(entity_type, id, language?)` gives the
  translatable fields with the source text and, with a language, what
  that version holds now.
- `mcp_translate_entity(entity_type, id, language, values)` makes or
  updates one language version: `{"name": "Couleur"}` for a term,
  `{"title": "À propos"}` for a menu link. A new version starts from the
  source for the fields not given. On moderated content it waits as a
  draft.

The bundle (the vocabulary, the media type) has to be enabled for
translation, and the user needs Drupal's translate permissions, as on
the translation forms.

### `mcp_translate_get_config` and `mcp_translate_config`

For the text that is configuration: the site name and slogan, a menu's
title, the label of a content type or a field. Drupal keeps the text of
another language beside the configuration, which itself does not change.

- `mcp_translate_get_config(name, language?)` gives the texts of one
  configuration by key (`name`, `slogan`, `label`, dots for nesting),
  with the source text and, with a language, what that language has now.
  Only what the configuration's schema calls text is listed: not a path,
  an address or a setting.
- `mcp_translate_config(name, language, values)` sets the text of one
  language: `{"name": "Mon site"}` for `system.site`. An empty text takes
  that translation back.

Both need the core module Configuration Translation (`config_translation`)
and its permission "translate configuration", as Drupal's own pages for
this: reading too, since the texts include such things as account emails. `mcp_tools_list_config` lists configuration names by prefix.

Interface text (the strings of modules and themes, which Drupal imports
from localize.drupal.org) has no tool: it comes in translated, and a
site changes it rarely.

## Translation workflow

A typical AI-assisted translation follows three steps:

```
1. Check status     →  mcp_get_translation_status(nid=504)
                        "French and Italian are missing"

2. Extract content  →  mcp_get_translatable_content(nid=504)
                        Returns all fields + paragraph fields

3. Translate & push →  mcp_translate_content(nid=504, language="fr", translations={...})
                        Creates linked Drupal translation
```

## Architecture

```
MCP Client (Claude Code / Claude Desktop / curl)
    │
    │  HTTP POST with JSON-RPC 2.0
    │  Authorization: Bearer <API_KEY>
      │
    ▼
Drupal /_mcp_tools  (mcp_tools_remote module)
    │
    │  API key → scopes (read/write)
    │  Scope check → AccessManager
    │
    ▼
mcp_tools_translate tools
    ├── GetTranslationStatus   (read scope)
    ├── GetTranslatableContent (read scope)
    └── TranslateContent       (write scope)
            │
            ▼
      ContentTranslationService
            │
            ├── Paragraphs translated first (recursive, depth-first)
            ├── Node translation created last (links to paragraph translations)
            ├── String fields longer than max_length are refused
            └── Text fields keep the source field's format
```

## Supported content

- All node types that are enabled for translation, with their
  translatable text fields (the body too, from 1.0.0-beta22)
- Nested paragraphs (recursive: child paragraphs are translated before parents)
- Paragraph reference fields of any name: they are found on the content
- Field types: `string`, `string_long`, `text_long`, `text_with_summary`, `text`
- Terms, menu links, media and other content entities that are enabled
  for translation: their translatable fields, one language at a time
- The text in configuration (site name, menu titles, labels of content
  types and fields), with the core module Configuration Translation

## Security

- API keys are scoped (`read` / `write`). Translation requires `write`
- The account the tools run as needs the `mcp_tools use translation`
  permission, and Drupal's translate permissions, as on the translation
  pages: to read an item for translating or to make a translation of it,
  it has to be able to see the item. Editing the item itself is not
  needed, as on Drupal's own pages.
- All write operations are audit-logged (`mcp_tools.audit_logger`)
- `AccessManager` intersects API key scopes with module-level `allowed_scopes`
- Translations are saved as the account the HTTP endpoint runs as, the
  same for every API key (see the remote README)

## Troubleshooting

**"Access denied" on translate:**
Check that the API key has `write` scope and `mcp_tools.settings.yml` includes
`write` in `access.allowed_scopes`.

**"Node already has a translation":**
The tool creates new translations only. Use `mcp_update_content` (from
`mcp_tools_content`) to modify an existing translation.

**String field too long:**
A string longer than the field's `max_length` is refused, and the answer
says how long it may be. Shorten it and send the translation again.

**Tool not visible in tools/list:**
The endpoint paginates at 50 tools. Use the `cursor` parameter to page
through all tools, or search by name in your MCP client.
