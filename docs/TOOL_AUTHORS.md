# Writing Tool API tools that models use well

MCP Tools serves any module's [Tool API](https://www.drupal.org/project/tool)
tools under the same rules as its own (`drush mcp-tools:setup
--other-modules=<module>`). This page is for the authors of those tools:
what made models trip on ours, and how to check yours.

## Check your tools

```bash
drush mcp-tools:check-tools <module>          # e.g. tool_belt, canvas_tools
drush mcp-tools:check-tools <module> --json
```

It reads the definitions and runs nothing. Exit code 1 when it finds
something (a "maybe" alone does not count). MCP Tools' own 245 tools have
no finding, and its release checks keep it so.

## The rules

Each one is a fault a local model tripped on in MCP Tools' own tools.

| Rule | What it finds | Why it matters |
|---|---|---|
| `deletes-undeclared` | The id or label says it deletes, and the tool does not declare `destructive: TRUE`. | A client asks before a destructive tool runs, and write limits count deletes; neither happens for this one. |
| `names-missing-tool` | A description names a tool id that is not on the site. | A model calls the tool it is told to call. |
| `shapeless-list` | A list or map input with no item definition, no refiner, and no example of an item in its description. | A model guesses the shape: strings, objects, or ids. Give `e.g. ["article", "page"]` or `{"image_style": "thumbnail"}`. |
| `bare-input` | An input with no description, or one that repeats its label. | The description is where a model learns what goes in. |
| `unlisted-choice` (maybe) | A text input named like a choice (`type`, `status`, `sort`, ...) with no constraint and no values named. | A model invents a value. Name them: `Either "published" or "draft".` |

## What else helps

These come from the same runs, and no checker finds them:

- **Refuse clearly, and say what to do next.** "No content type 'recipe'
  yet: create it first with ..." gets a model to the next step. "Invalid
  input" does not.
- **Never report success for nothing.** A value the tool ignored, an item
  it dropped, or a field it skipped should be refused or named in the
  answer.
- **Say what the call did and left behind.** The id of what was made, the
  path to see it, and what is still to do ("12 rows are left: call
  again").
- **Declare the operation** (`ToolOperation::Read` for a tool that only
  reads). MCP Tools lists read tools to read-only connections and checks
  that a read tool writes nothing.
