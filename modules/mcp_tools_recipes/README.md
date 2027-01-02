# MCP Tools - Recipes

Drupal Recipes integration for MCP Tools.

## Tools (6)

| Tool | Description |
|------|-------------|
| `mcp_recipes_list` | List available recipes |
| `mcp_recipes_get` | Get recipe details |
| `mcp_recipes_validate` | Validate recipe before applying |
| `mcp_recipes_apply` | Apply a recipe to the site |
| `mcp_recipes_applied` | List applied recipes |
| `mcp_recipes_create` | Create a new recipe |

## Requirements

- mcp_tools (base module)
- Drupal 11.4 or later, or Drupal 12
- `admin` scope required for apply operations

## Installation

```bash
drush en mcp_tools_recipes
```

## Example Usage

### Apply a Recipe

```
User: "Add tags to articles with core's article_tags recipe"

AI calls:
1. mcp_recipes_validate(recipe: "article_tags")
2. mcp_recipes_apply(recipe: "article_tags")
```

## Safety Features

- **Admin scope required:** Apply operations need `admin` scope
- **A person is asked before a recipe is applied,** whoever wrote it. Where
  nobody can be asked the recipe is refused, on every site. The question
  names first, in full and without passwords, what it finds in the recipe
  and in the recipes it includes of:
  - a role or a permission, of the site or of the Group module;
  - a user account, an OAuth client, token or scope, a group, or something
    in a group;
  - who can register an account;
  - a text format that is there already, or a new one given to a role;
  - who may use a webform that is there already;
  - the settings of MCP Tools;
  - installing a module: its install code can change roles;
  - a file written outside the public and private file folders, or under a
    name that a web server could run or that is not a plain one;
  - what a new account, OAuth client, group or file has by default.

  After that it names what else the recipe writes, up to 30 names. Other
  config can open something up too, such as a view without an access rule,
  or a rule that gives a role at login. Read a recipe you do not know
  before you say yes.
- **Only a person switches that off,** with "Ask a person before a recipe is
  applied" on the MCP Tools settings form. It is not configuration, so no
  tool and no recipe can change it. The status report says when it is off.
- **A person is asked about what an agent wrote:** a recipe made with
  `mcp_recipes_create` gets a file `UNREVIEWED.txt` in its folder. While
  that file is there, the user of the client is asked before
  `mcp_recipes_apply` runs the recipe, or a recipe that pulls it in. The
  audit log names it as unreviewed, and Drupal's status report lists it
  once it was applied. Read `recipe.yml`, and delete the file if the
  recipe does what you want.
- **While the question is switched off:** a recipe an agent wrote is still
  asked about until a person has reviewed it. Where nobody can be asked it
  is refused if "Strong calls need a confirmation" is ticked on the MCP
  Tools settings form, as it is on a new site. If not, it runs, and the
  audit line is a warning.
- **What the admin scope means:** a recipe can change any config, the
  settings of MCP Tools too. Give that scope only to an agent you would
  let do that. A site allows `read` and `write` as it comes: allow
  `admin` under "Allowed scopes" on the settings form.
- **Validation first:** Always validate before applying
- **Audit logging:** All recipe operations logged
