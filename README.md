# MCP Tools

[![CI](https://github.com/code-wheel/mcp-tools/actions/workflows/ci.yml/badge.svg)](https://github.com/code-wheel/mcp-tools/actions/workflows/ci.yml)
[![Security](https://github.com/code-wheel/mcp-tools/actions/workflows/security.yml/badge.svg)](https://github.com/code-wheel/mcp-tools/actions/workflows/security.yml)
[![codecov](https://codecov.io/gh/code-wheel/mcp-tools/branch/master/graph/badge.svg)](https://codecov.io/gh/code-wheel/mcp-tools)

MCP Tools lets an AI assistant work on a Drupal site. It can read the
site, build content types, fields and views, and edit content.

It speaks the [Model Context Protocol](https://modelcontextprotocol.io)
(MCP). So it is not tied to one assistant or one model: any MCP client
can connect, with a model in the cloud or one on your own machine.

```
You: "Create a blog with articles, categories, tags, and an editor role"
AI:  Creates the content type, fields, vocabularies, role, and permissions
```

- **251 tools:** 25 read-only tools in the base module and 226 more in 35
  optional submodules. They are [Tool API](https://www.drupal.org/project/tool)
  plugins.
- **Its own MCP server:** STDIO through Drush for local work, HTTP with
  API keys for a remote site.
- **Rules around every call:** scopes, read-only mode, write limits, an
  audit log. You decide what a connection may do.

## Pick your path

You do not need all of it. Enable only what you use: no other submodule
turns on with it. (`mcp_tools` itself needs Tool API, Database Logging
and Update Manager.)

| You want | Enable | Then |
|----------|--------|------|
| MCP Tools' own MCP server, with tools (Drupal 11 and 12) | `mcp_tools`, `mcp_tools_stdio` (or `mcp_tools_remote` for HTTP), and the tool submodules you need | [Install](#install) |
| A third-party integration: MCP Server 2.x takes the connections, with our rules on its endpoint | `mcp_tools`, `mcp_tools_policy` | Pick the tools in the bridge's settings. [More](#other-ways-to-run-the-tools) |
| Tools for Drupal AI agents | `mcp_tools`, `mcp_tools_ai` | `modules/mcp_tools_ai/README.md` |
| The tools in ECA or your own code | `mcp_tools` and the tool submodules | No server needed |

MCP Tools' own server runs on Drupal 11 and 12. It needs no other
server module. On Drupal 12 it needs the Tool API patch of
[Drupal 12](#drupal-12) until Tool API allows Drupal 12. STDIO and HTTP
passed there with the official JavaScript and Python clients.

`mcp_tools_policy` is a third-party integration: when MCP Server takes
the connections, it puts our rules in front of that server's endpoint.
It runs wherever MCP Server and its bridge run.

The base module and every submodule are marked experimental in Drupal while
MCP Tools is in beta. `mcp_tools_mcp_server` (MCP Server 1.x) is marked
deprecated.

## Where to use it

MCP Tools is made for local development and prototyping.

| Environment | Read tools | Write tools | Advice |
|-------------|------------|-------------|--------|
| **Local dev** | ✅ | ✅ | Everything |
| **Staging** | ✅ | ⚠️ | Config-only mode, or limited scopes |
| **Production** | ⚠️ | ❌ | Read-only mode |

Why write tools are a risk on a live site:

- They change configuration in the database, not in your Git repository.
  The next deploy can overwrite it, or conflict with it.
- An assistant can be steered by text it reads (prompt injection).
- Nobody reviews a change before it is made.

A workflow that fits:

1. Build the site locally with MCP Tools.
2. Export the configuration: `drush config:export`
3. Commit it and deploy as usual.
4. Keep production in read-only mode.

## Requirements

- Drupal 11.4 or later, or Drupal 12: the Drupal 11 minors with security
  support. Tested on 11.4 and 11.5. Drupal 12 needs a patch of Tool API
  for now: see [Drupal 12](#drupal-12). The last release for Drupal 11.0
  to 11.3 is 1.0.0-beta51, and for Drupal 10 1.0.0-beta38.
- PHP 8.3+. Tested on 8.3, 8.4 and 8.5.
- [Tool API](https://www.drupal.org/project/tool) 1.0.0-beta12 or later
- `mcp/sdk` 0.6 to 0.7.1, 0.9 or 0.10. Composer picks it. 0.8 is
  skipped: it has a security advisory. From 0.9 the server also speaks
  the 2026-07-28 revision of MCP. Next to MCP Server 2.0.0-beta7,
  Composer picks 0.9; next to 2.0.0-beta8 and its bridge's 1.0.0-beta6,
  0.10. That is what MCP Server requires.

## Install

```bash
composer config minimum-stability beta
composer require drupal/mcp_tools
drush en mcp_tools -y
drush mcp-tools:setup
```

The first line lets Composer take betas: MCP Tools and Tool API have no
stable release yet, and a new Drupal site takes stable releases only.

(Drush offers a module's commands once it is enabled, hence the third
line. On Drush 15, type `vendor/bin/dr` wherever these docs say `drush`:
Drush 15 has no `drush` command and adds its own to core's `dr`. Without
Drush, `dr` runs our commands too, but not `config:set` and others of
Drush's.) `mcp-tools:setup` enables the server (STDIO) and the site-building tool
submodules, turns the safety on (a yes before anything destructive, the
audit log), turns write limits on with room when they are off (120 writes
a minute; a new site has them on already), and writes `.mcp.json` for Claude Code in the project root,
keeping the other servers in it. It only tightens: a site set stricter
(read-only, config-only, limits of its own) stays so, and it says so. A
`drupal` entry already in `.mcp.json` is kept as it is (its scope, user,
options); setup only adds what you ask for (`--all-tools` for other
modules, `--uid`). Open Claude Code in that folder and ask.

- `--bundle=operations` adds cron, batch, analysis and config;
  `--bundle=all` every tool submodule this site can run (never the ones
  that change how calls behave: approval, staging, OAuth).
- `--other-modules=canvas_tools,tool_belt` also offers those modules'
  Tool API tools, under the same rules; it names the ones it found.
- `--no-limits` for local work; `--print` to print the config alone on
  stdout and write no file (the modules and settings are still set);
  `--path` for another folder (from where you run drush); `--http` for a
  remote site (it says how to make a key and which host names to allow).

To pick by hand instead: `drush en mcp_tools` and the submodules you need.
Settings are at `/admin/config/services/mcp-tools`.

### Drupal 12

Tool API 1.0.0-beta12 does not allow Drupal 12 yet. Until a Tool API
release does, these steps make it install: two Composer plugins and a
small patch. The patch is the code part of Tool API's own Drupal 12 merge
request ([!260](https://git.drupalcode.org/project/tool/-/merge_requests/260),
issue #3582946), fitted to beta12. We made it and test it; Tool API did not.

```bash
composer config allow-plugins.mglaman/composer-drupal-lenient true
composer config allow-plugins.cweagans/composer-patches true
composer require mglaman/composer-drupal-lenient cweagans/composer-patches
composer config --merge --json extra.drupal-lenient.allowed-list '["drupal/tool"]'
mkdir -p patches
curl -fL -o patches/tool-drupal-12.patch https://raw.githubusercontent.com/code-wheel/mcp-tools/1.0.0-beta33/docs/patches/tool-1.0.0-beta12-drupal-12.patch
composer config --merge --json extra.patches '{"drupal/tool": {"Drupal 12": "patches/tool-drupal-12.patch"}}'
composer patches-relock
composer require drupal/tool:1.0.0-beta12 drupal/mcp_tools
```

Then enable the modules as above. `patches-relock` is needed: without it
composer-patches 2 installs Tool API unpatched. The patch fits beta12
only, so keep Tool API at beta12. When a Tool API release allows Drupal
12, remove the patch, the `drupal-lenient` entry and the pin.

For `mcp_tools_ai` on Drupal 12 you need Drupal AI 1.6 or later (1.5
does not allow 12). Its dependency `field_validation` allows 12 since
3.0.1, so no lenient entry is needed for it:

```bash
composer require drupal/ai:^1.6@beta
```

If you added `drupal/field_validation` to the lenient list for an
earlier version of these steps, you can take it out again.

What we ran on Drupal 12.0.1 (2026-12-22): our unit and kernel tests (PHP
8.5), with the submodules for Pathauto, Migrate Plus, Search API, Trash,
Metatag, Redirect (1.14.0), Drupal AI (1.6.0) and `mcp_tools_policy` (MCP
Server 2.0.0-beta9 and its Tool Bridge 1.0.0-beta7) on their Drupal 12
releases. Since 2027-01-01 also `mcp_tools_paragraphs` with Paragraphs
1.24.0, the first release that allows Drupal 12, and the translation
tests that need it, and `mcp_tools_ultimate_cron` with Ultimate Cron
2.0.0-rc1, its first release that does. On 12.0.0-beta2 and 12.0.0-rc1
also: a new site built with these steps, our server over STDIO and HTTP
with the official JavaScript and Python clients. On rc1 also the tests
of `mcp_tools_ai` with Drupal AI 1.6.0-beta1 (on a new site with
`field_validation` 3.0.2 and no lenient entry for it, 2026-12-08), and of the submodules for
Pathauto, Migrate Plus, Search API, Trash and Metatag (2.2.8) with their
Drupal 12 releases. On 12.0.1 (2027-01-01), with Tool API's unreleased
1.0.x branch, we called every tool whose module runs there: 229 tools,
Paragraphs, Ultimate Cron and Entity Clone among them.

Some submodules are third-party integrations with a module that does
not allow Drupal 12 yet (checked 2026-12-21). They can be enabled there
once it does:
`mcp_tools_webform` (Webform),
`mcp_tools_scheduler` (Scheduler), `mcp_tools_sitemap` (Simple XML
Sitemap), `mcp_tools_entity_clone` (Entity Clone), `mcp_tools_oauth`
(Simple OAuth) and `mcp_tools_mcp_server` (MCP Server 1.x). The base
module and the other submodules work without them.

Do not force Webform, Scheduler, Simple XML Sitemap or Consumers (which
Simple OAuth needs) onto Drupal 12 with the lenient plugin. Their
releases of 2026-12-29 use code Drupal 12 removed. With Webform,
Scheduler or Consumers turned on, our test site stopped with a fatal
error.

To run the tools on Drupal 12, use MCP Tools' own server: STDIO
(`drush mcp-tools:serve`) or the HTTP endpoint (`mcp_tools_remote`). It
needs neither MCP Server nor its bridge. It can also offer the tools of
other modules: see [Tools of other modules](#tools-of-other-modules).

### Local: STDIO (recommended)

```bash
drush en mcp_tools_stdio
drush mcp-tools:serve --uid=1 --scope=read,write
```

Drush often starts as the anonymous user, so name the user with
`--uid`. Use user 1 for local development, and a user of its own with
only the MCP Tools permissions it needs anywhere else.

`--scope` (or the `MCP_SCOPE` environment variable) says what the
connection may do. See "Access control" below.

`drush mcp-tools:client-config > .mcp.json` writes the config for your
client. [docs/CLIENT_INTEGRATIONS.md](docs/CLIENT_INTEGRATIONS.md) has
ready examples, and how to connect Claude.ai as a custom connector (over
OAuth, with `mcp_tools_oauth`).

### Remote: HTTP (experimental)

```bash
drush en mcp_tools_remote
drush mcp-tools:remote-key-create --label="My Key" --scopes=read --ttl=86400
```

Or make the key at `/admin/config/services/mcp-tools/remote`, under
"Make a key": a label, its scopes (those the site allows) and when it
ends. The page shows the key once, with the command for Claude Code and
an `.mcp.json` entry to copy. It keeps the key only hashed. Revoke a key
in the list below. Making a key there needs "Administer permissions" as
well as "Administer MCP Tools": a key runs tools as the user chosen on
that page, which can be user 1.

Point your client at `/_mcp_tools` and send the key as
`Authorization: Bearer …` or `X-MCP-Api-Key: …`.

Use this on trusted networks only. Choose the user the tools run as at
`/admin/config/services/mcp-tools/remote`: user 1 for development, or
the `mcp_executor` account the form creates. Set IP and Origin/Host
allowlists, and keep keys read-only unless you need more.

### Gateway mode

```bash
drush mcp-tools:serve --uid=1 --gateway
```

The client then sees three tools and not the whole list:
`mcp_tools_discover_tools`, `mcp_tools_get_tool_info` and
`mcp_tools_execute_tool`. A tool that a model calls by its own name runs
too, through the same checks. For HTTP, turn gateway mode on in the
remote settings.

Add `--grow` (or `grow_tools` in a server profile) and the list grows as
the model works. It starts with the three tools and five common ones. A
tool the model reads with `mcp_tools_get_tool_info` is added to its list,
and the client is told, so the model can call it by name from then on. A
client that does not listen for list changes works as in plain gateway
mode.

Which to choose: on 304 test tasks with `gpt-oss:20b` (a 1.0.0-beta29
build from before its token work, 2026-11-24), no mode did more tasks
than another (294, 289 and 290). They differ in cost, for one task:

| Mode | Prompt tokens | Turns |
|---|---|---|
| gateway | 21,827 | 7.1 |
| gateway with `--grow` | 24,063 | 6.7 |
| every tool listed | 95,165 | 4.6 |

So gateway mode is the cheapest. `--grow` takes fewer turns for a few more
tokens. List every tool only for a client that loads tools on demand
itself.

Since 1.0.0-beta33 a search result gives each tool's first sentence and
the sentences that name its inputs or other tools, not its whole
description. With gpt-oss:20b that used 13 to 18 percent fewer prompt
tokens on our 12 plain tasks, with the same tasks done (four runs each,
against two runs of the code before). On 12 harder tasks the difference
stayed within the runs' own spread. The first sentence alone saved more,
but lost a task whose hint was in a later sentence.

A model often gets a tool's name a little wrong. When only one tool can
be meant, it runs, through the same checks as the full name: `tools_`
left out or put in after `mcp_`, or the wrong module in the name, such
as `tools` where the tool belongs to `structure`. Any other name that
does not exist is answered with the closest real names.

### Other ways to run the tools

Every tool is a plain Tool API plugin, so you do not need our server:

- **[MCP Server](https://www.drupal.org/project/mcp_server) 2.x** with
  its [Tool Bridge](https://www.drupal.org/project/mcp_server_tool_bridge).
  You pick each exposed tool in the bridge's settings, or map them all
  at once with `drush mcp-tools:bridge` (from `mcp_tools_policy`). Or map
  only the gateway's three, `drush mcp-tools:bridge --gateway`: a client
  then finds, describes and runs every MCP Tools tool through them, for
  about 660 tokens a connection in place of some 300 a tool. MCP Tools' own
  tools keep their scope and permission checks there. For the tools of
  other modules, the optional `mcp_tools_policy` submodule adds the same
  rules on MCP Server's HTTP endpoint. Tested before each release and by
  a weekly CI job. See [docs/CLIENT_INTEGRATIONS.md](docs/CLIENT_INTEGRATIONS.md).
  It runs wherever MCP Server and its bridge run. MCP Tools' own server
  needs neither.
- **MCP Server 1.x (deprecated):** `mcp_tools_mcp_server` writes its tool
  configs (`drush mcp-tools:mcp-server-sync --enable-read`). It needs
  `drupal/mcp_server < 2.0` and is not being ported to 2.x. It stays while
  the Tool Bridge above is pre-release, and goes one release after it is
  stable.
- **[Drupal AI](https://www.drupal.org/project/ai):** the optional
  `mcp_tools_ai` submodule (experimental) offers the tools to in-site
  agents as function calls. Read-only tools by default. See
  `modules/mcp_tools_ai/README.md`.
- **No transport at all:** enable the base module and the tool
  submodules, and call the tools from ECA or your own code.

## Any client, any model

MCP is an open protocol, and the server does not know or care which
model is on the other end. What we tried ourselves:

- **Clients:** Claude Code, Codex CLI, fast-agent, Goose and OpenCode,
  and the official MCP clients for JavaScript and Python before each
  release.
- **Models on one graphics card,** through Ollama: with 1.0.0-beta22,
  three of seven models did all twelve site tasks in every run, two did
  10 to 12, and two did 8 to 12 (four runs each, our small test
  client). `gpt-oss:20b` did 119 of 120 in ten runs.
- **Inside the site,** through Drupal AI and `mcp_tools_ai`.

Use gateway mode for a local model: three tools fit a small context.
The size of the model matters: one of 8 billion parameters did five or
six of the twelve when we tried it with 1.0.0-beta19.
[docs/CLIENT_INTEGRATIONS.md](docs/CLIENT_INTEGRATIONS.md) has the
numbers, per model and per client, and what to know before you judge a
model.

## The tools

### Base module: 25 read-only tools

| Area | Tools |
|------|-------|
| Site health | `mcp_tools_get_site_status`, `mcp_tools_get_system_status`, `mcp_tools_check_security_updates`, `mcp_tools_check_cron_status`, `mcp_tools_analyze_watchdog`, `mcp_tools_get_queue_status`, `mcp_tools_get_file_system_status` |
| Content | `mcp_tools_list_content_types`, `mcp_tools_get_recent_content`, `mcp_tools_search_content`, `mcp_tools_get_vocabularies`, `mcp_tools_get_terms`, `mcp_tools_get_files`, `mcp_tools_find_orphaned_files` |
| Configuration | `mcp_tools_get_config_status`, `mcp_tools_get_config`, `mcp_tools_list_config`, `mcp_list_text_formats`, `mcp_get_text_format` |
| Users | `mcp_tools_get_roles`, `mcp_tools_get_users`, `mcp_tools_get_permissions` |
| Menus | `mcp_tools_get_menus`, `mcp_tools_get_menu_tree` |
| Discovery | `mcp_tools_list_available` |

The base module also offers read-only MCP resources (for example
`drupal://site/status`) and prompts (for example `mcp_tools/site-brief`).

### Submodules: 226 tools in 35 submodules

Enable what you need. Each submodule lists its tools in its own
`README.md`, and [docs/TOOL_EXAMPLES.md](docs/TOOL_EXAMPLES.md) has a
real call for every tool.

| Submodule | Tools | What it does |
|-----------|------:|--------------|
| `mcp_tools_content` | 9 | Create, update, delete and publish content; edit text, revisions, embed markup |
| `mcp_tools_translate` | 7 | Read translatable fields, create and update linked translations, also in paragraphs; language versions of terms, menu links and media; the text in configuration (site name, menu titles, labels) |
| `mcp_tools_structure` | 23 | Content types, fields, vocabularies, roles, permissions |
| `mcp_tools_undo` | 2 | Undo what one tool call changed, and list the calls of the last week |
| `mcp_tools_users` | 5 | User accounts, roles, blocking |
| `mcp_tools_menus` | 5 | Menus and menu links |
| `mcp_tools_views` | 7 | Views |
| `mcp_tools_blocks` | 5 | Block placement and configuration |
| `mcp_tools_media` | 7 | Media types, uploads, media |
| `mcp_tools_webform` | 7 | Webforms and submissions (needs `webform`) |
| `mcp_tools_theme` | 8 | Theme settings, enable and disable |
| `mcp_tools_layout_builder` | 9 | Layout sections, blocks, plugins (needs `layout_builder`) |
| `mcp_tools_recipes` | 6 | Drupal Recipes. Needs the `admin` scope. |
| `mcp_tools_config` | 6 | Configuration diff, export, change tracking, preview; enable a module that is in the codebase |
| `mcp_tools_paragraphs` | 6 | Paragraph types and fields (needs `paragraphs`) |
| `mcp_tools_moderation` | 8 | Content moderation (needs `content_moderation`) |
| `mcp_tools_scheduler` | 5 | Scheduled publishing (needs `scheduler`) |
| `mcp_tools_metatag` | 5 | Meta tags (needs `metatag`) |
| `mcp_tools_field_group` | 2 | Field groups on forms and displays: details, fieldsets, tabs (needs `field_group`) |
| `mcp_tools_policy` | 3 | On MCP Server: our rules on its endpoint, and the gateway's find, describe and run as tools of its Tool Bridge (needs `mcp_server`) |
| `mcp_tools_image_styles` | 7 | Image styles and effects |
| `mcp_tools_cache` | 6 | Cache clear, invalidate, rebuild |
| `mcp_tools_cron` | 5 | Cron jobs and queues |
| `mcp_tools_ultimate_cron` | 6 | Ultimate Cron jobs (needs `ultimate_cron`) |
| `mcp_tools_pathauto` | 6 | URL alias patterns (needs `pathauto`) |
| `mcp_tools_redirect` | 7 | Redirects (needs `redirect`) |
| `mcp_tools_sitemap` | 7 | XML sitemap (needs `simple_sitemap`) |
| `mcp_tools_search_api` | 9 | Search indexes and servers (needs `search_api`) |
| `mcp_tools_entity_clone` | 4 | Entity cloning (needs `entity_clone`) |
| `mcp_tools_analysis` | 8 | SEO, security, accessibility and performance checks |
| `mcp_tools_batch` | 6 | Bulk content operations (50 items a batch at most) |
| `mcp_tools_templates` | 5 | Site templates (blog, portfolio, business, docs) |
| `mcp_tools_migration` | 8 | CSV and JSON import and export (100 items at most) |
| `mcp_tools_jsonapi` | 6 | Any entity through JSON:API (needs `jsonapi`) |
| `mcp_tools_remote_media` | 1 | Fetch a remote file and make media of it |

Nine more submodules have no tools: `mcp_tools_stdio` and
`mcp_tools_remote` (our server), `mcp_tools_ai`, `mcp_tools_policy`,
`mcp_tools_mcp_server`, `mcp_tools_observability`,
`mcp_tools_workspaces` (AI writes wait in a core Workspace for a person),
`mcp_tools_oauth` (a login per Drupal user for HTTP, on Simple OAuth),
and `mcp_tools_approval` (a strong call nobody could confirm waits for a
person's approval in Drupal).

Two bundles to start with:

```bash
# Site building
drush en mcp_tools_structure mcp_tools_views mcp_tools_blocks mcp_tools_menus mcp_tools_users mcp_tools_content mcp_tools_media -y

# Operations (use with care)
drush en mcp_tools_cache mcp_tools_cron mcp_tools_batch mcp_tools_analysis -y
```

## Access control

Four layers decide what a connection may do, and each connection is
shown only the tools those layers let it call.

### 1. Submodules

Only enabled submodules offer their tools. Each category of tools has a
Drupal permission of its own.

### 2. Entity access

On a new site a tool may do to a node, a media item, a user, a webform
or a webform submission what the tool user may do on the site: edit a
node only with permission to edit it, see it only with permission to
see it. A submission is read as Webform shows it to that user, without
the elements marked private or kept for other roles. The same holds for
menus and their links, redirects, views, image styles, blocks, roles,
fields, content types, vocabularies and terms, paragraph types, Pathauto
patterns, media types, Layout Builder displays and Ultimate Cron jobs,
and for the site's settings: themes, caches, cron, the sitemap, config
export, recipes, site templates, Search API indexes, migrations and
undo. The tool user needs Drupal's own permission for them ("administer
menu", "administer themes", "administer site configuration" and so on),
not only the tool permission ("mcp_tools use menus").

Reading follows the same rule (from 1.0.0-beta55): a tool that shows what
an admin page shows asks that page's permission. The log needs "access
site reports", the site and system status, cron, caches and updates
"administer site configuration", a configuration object "export
configuration", the differences with the sync directory "synchronize
configuration", and roles and permissions "administer permissions". (The
two for configuration come with core's Configuration Manager.) A
connection whose user lacks the permission is not shown the tool, and a
call by its name says which one it needs. `drush mcp-tools:remote-setup`
names them for the categories you choose; it does not grant them.

A site that updated from
1.0.0-beta22 or earlier has the tool permission decide alone until you
tick "Tools follow Drupal entity access" on the settings form. Give the
tool user the Drupal permissions it needs first.

### 3. Read-only mode

A switch for the whole site that turns every write off:

```php
// In settings.php, or on the settings form
$config['mcp_tools.settings']['access']['read_only_mode'] = TRUE;
```

Config-only mode is the step between: tools that change configuration
run, tools that change content or run operations do not. Recipes do not
run either, unless content is allowed: a recipe can bring content and
change any setting, this mode among them.

### 4. Scopes

Each connection has scopes: `read`, `write`, `admin`.

- `read`: tools that change nothing.
- `write`: tools that change the site.
- `admin`: six tools that reach further (writing and applying
  recipes, applying and exporting site templates, exporting
  configuration, enabling a module), and granting a permission that Drupal marks for
  trusted roles only. Give this scope only to an agent you would let
  change any config of the site.

A new site gives a connection `read` (`access.default_scopes`) and
allows `read` and `write` at most (`access.allowed_scopes`). The allowed
scopes limit every way to ask for scopes: an API key, a server profile,
`--scope` on the command line, the environment. When a session asks for
more, the STDIO server says on stderr which scope it left out.

```bash
# STDIO
drush mcp-tools:serve --uid=1 --scope=read,write
MCP_SCOPE=read,write drush mcp-tools:serve --uid=1
```

Scopes from an HTTP header (`X-MCP-Scope`) or a query parameter
(`mcp_scope`) are ignored unless you switch them on. Do that only behind
a proxy you trust to overwrite what a client sends.

### What a connection is shown

The tool list is what the connection may call. A connection with the
`read` scope is shown the tools that read. Write tools are left out in
read-only mode, and config-only mode leaves out the tools that write
content or run operations. Tools of a category the user has no
permission for are left out too. The server's instructions tell the
model how many tools are not listed, and why. A tool that is not listed
is still refused when it is called by name.

The STDIO server builds its list when it starts. A mode you switch later
changes at once what may run, and the list at the next start.

To list every tool, as before 1.0.0-beta20:

```php
$config['mcp_tools.settings']['access']['list_all_tools'] = TRUE;
```

### Calls that ask first

Four kinds of call are run after the user of the client said yes, when
the client can ask its user (MCP elicitation):

- a tool that declares itself destructive, of MCP Tools or of another
  module,
- a grant of a permission that Drupal marks for trusted roles only,
- giving an account a role that has such a permission,
- applying a recipe, whoever wrote it.

A no runs nothing.

Where nobody can be asked, the call is refused. That is a client
without elicitation, the Drupal AI bridge, and MCP Server when the
submodule `mcp_tools_policy` is enabled (without it, MCP Server runs
the tool). This is the setting "Strong calls need a confirmation", and
a site installed with 1.0.0-beta22 or later has it on. A site from
before keeps what it had, which is off: there such a call runs, and the
audit log has it, the second and the third kind as warnings.

Two calls do not go by that setting and are refused on every site where
nobody can be asked: enabling a module, and applying a recipe. For the
recipe a person can switch the question off: untick "Ask a person before a
recipe is applied" on the settings form. Then only a recipe that was
written through MCP and that no person has reviewed is asked about, and the
setting above decides where nobody can be. That choice is made on the form
and nowhere else. It is kept outside the configuration, so no tool and no
recipe can change it, and a configuration export does not carry it to
another site.

35 tools declare themselves destructive: the ones that delete, remove
or revoke, the bulk imports and their rollback, undo, restoring an old
revision, changing which content types a workflow covers, turning
Layout Builder off (it deletes the layouts), exporting the configuration
(it writes over the sync directory), cancelling a schedule, and
a few that clear something for good (a search index, a cron key). The
cache tools and the sitemap rebuild do not, because what they clear is
rebuilt, and neither do the tools that disable a view, a theme or a
cron job, which can be switched on again. A dry run of an import writes
nothing, so it runs without a yes.

Where nobody can be asked, a person can approve the call in Drupal
instead: enable `mcp_tools_approval` (experimental). The first call then
waits as an approval request; someone with "Approve MCP tool calls"
approves or denies it under Reports, "MCP tool call approvals"; and the
same call made again (same user, same client, same arguments) runs, once,
with every other check as usual. An approval stands for 24 hours, for what
the person read: when the reason changed since (an export has more changes
in it), the call waits again. The
person reads the arguments in full but for the values of secrets, no tool
can approve, and an account an agent could log in as cannot decide.

To run these calls where nobody can be asked, without a person at all,
untick the setting on the settings form, or:

```php
$config['mcp_tools.settings']['access']['confirm_destructive_tools'] = FALSE;
```

Our own tools also hold this themselves, whoever calls them. Tool API
tells a tool who called it. On a site that insists, a strong call from a
caller that is not a person and asked nobody is refused: MCP Server's
bridge without `mcp_tools_policy`, Tool API's own AI connector, another
module's agent. Drush, a form and the site's own code are a person and
are not held back.

Two of our tools also take a confirm flag: deleting a piece of content
with all its translations, and exporting configuration.

### Tools of other modules

The short way: `drush mcp-tools:setup --other-modules=canvas_tools`
(a project's name stands for its submodules with tools) ticks the module
and writes the client's config with `--all-tools`. For example, Drupal
Canvas pages through Acquia's
[Canvas Tools](https://www.drupal.org/project/canvas_tools): tried with
Canvas Tools 1.0.0-beta2 and Canvas 1.13 on Drupal 11.4 (2026-12-08), its
21 tools were offered, and a page was listed, created and found on the
site (Canvas Tools does not allow Drupal 12 yet).

With `--all-tools` (or `include_all_tools` in a server profile, or
"Expose all Tool API tools" for the HTTP endpoint) the server also runs
the Tool API tools of other modules. They are held to the same rules as
MCP Tools' own: the scope their operation needs, read-only and
config-only mode, the write limits when rate limiting is on, and a line
in the audit log for each write that ran and each call refused.

Which modules: under "Tools of other modules" on the MCP Tools settings
page, a box for each module that has tools, with how many. A site that
never saved that choice offers every module's tools. Once it is saved,
a module left unticked, and one enabled later, is offered nowhere until
it is ticked: not listed, and refused when called by name. With drush:

```bash
drush config:set mcp_tools.settings access.other_modules --input-format=yaml '[tool_belt_content, tool_belt_entity]'
# None of them (drush 13 fails on '[]' with --input-format=yaml):
drush config:set mcp_tools.settings access.other_modules '[]'
# Every module again, as before a choice was saved:
drush config:delete mcp_tools.settings access.other_modules
```

`drush mcp:server-info` says which other modules a profile offers.

Some of them pass an entity from call to call (Tool Belt's do: one tool
loads an entity, the next reads its fields). Here an entity goes out as
a handle, a text that starts with `handle:`, with a line on what it
stands for, and a later call gives the handle back. Tool API keeps the
handles for the user. Tried with Tool Belt 1.0.0-alpha7: its 59 tools
are listed, and a load, a read of fields and a create ran through the
server. Its tools that say they are destructive need a yes from the
client's user, as every such tool.

## Server profiles

Define server profiles in `mcp_tools.servers.yml` and pick one with
`--server` on STDIO or the `server_id` setting of the remote endpoint.
New installs have `development`, `staging` and `production` profiles.

```yaml
default_server: default
servers:
  default:
    name: 'Drupal MCP Tools'
    version: '1.0.0'
    pagination_limit: 50
    include_all_tools: false
    gateway_mode: false
    enable_resources: true
    enable_prompts: true
    transports: ['http', 'stdio']
    scopes: ['read', 'write']
    # permission_callback: 'my_module.server_access:check'
```

A profile's scopes are limited by `access.allowed_scopes`, like every
other way to ask for scopes. `transports` says which entry points may
run a profile. Leave it out to allow both.

## Security

### What is protected

| What | How |
|------|-----|
| User 1 | Cannot be changed or blocked |
| Administrators | An administrator role (by its flag or its name) cannot be assigned or deleted. A user who has one cannot be changed, blocked or activated. |
| A connection's own user | Cannot be given a role that would add a permission |
| System menus | admin, main, footer, tools, account |
| Core views | Cannot be deleted |
| Active themes | The default and the admin theme cannot be disabled |

The user, role, menu, view and theme tools hold to this table. **A recipe
does not:** it can change any configuration, administrator roles among it.
Applying one needs the `admin` scope and, where tools follow Drupal's
access, "administer modules", and a person is asked first. The question
names what the recipe changes about roles, permissions and accounts, the
modules it installs and what else it writes, read from its files and from
the recipes it includes.

That reading is a help and no proof: config can open something up in ways
it does not name, such as a view without an access rule. Read a recipe you
do not know before you say yes. When the question named no change of
access, Drupal refuses to save a role with other permissions, an account
with other roles or an OAuth client while the recipe runs, and the recipe
stops there.

### Permissions that are not granted

The role tools never grant these, with any scope (a recipe can):

- Every permission of MCP Tools itself. They say which tools a user may
  call.
- `administer permissions`, `administer users`,
  `administer site configuration`, `administer modules`,
  `administer software updates`, `administer themes`, `administer menu`,
  `administer blocks`, `administer views`, `administer url aliases`,
  `create url aliases`, `bypass node access`, `access all views`,
  `synchronize configuration`, `import configuration`,
  `export configuration`, `cancel account`,
  `select account cancellation method`, `translate interface`.

Every other permission that Drupal marks "restrict access" needs the
`admin` scope. Even then it is not granted to the roles `anonymous` and
`authenticated`, or to a role the connection's own user has.

### What else is built in

- The audit log has every write, and the calls that were refused (by the
  site's rules, by the user's no, or by a tool's access check), with the
  user and with secrets taken out. It is Drupal's log: enable `dblog` or `syslog` to keep it.
- Write limits per minute and per hour, on for a new site (120 writes a
  minute, 2,000 an hour; an updated site keeps its setting). A batch or an
  import counts each item; an import or a type deleted with its content
  goes in parts the limits allow and says to call again. They count per
  client: on MCP Tools' own server by its API key or login (HTTP) or its
  process (STDIO), on the other
  ways in (Drupal AI, MCP Server) by the address, so people behind one
  office address or an unknown proxy share them there. Two costly read
  tools are limited too (broken links, content search).
- The remote endpoint is closed at the routing layer: a client that is
  not allowed gets a 404.
- Arguments a tool does not know are refused, not dropped.
- A tool that stores a path (a redirect, a menu link) says when nothing
  answers there on the site. The link is still made.
- The content tools refuse a reference to something that is not there,
  such as a tag given by its name.
- The block, webform, field and template tools refuse a list or an
  object they cannot use, and say what they take. Before 1.0.0-beta23
  some of them stored it and said success.
- Batch tools take 50 items at most, and uploads are capped.

### What is left to you

| Risk | What to do |
|------|------------|
| **Prompt injection:** text on the site or the web can steer an assistant | Read-only mode on a live site. Give the `admin` scope sparingly. |
| **What read tools show:** they expose site information | Proper authentication, and a user with only the permissions it needs |
| **Config drift:** changes are made in the database | Export and commit after you used write tools |
| **Content a tool saves** | Goes through Drupal's text formats, as content from a form does |

### On a live site

```php
// settings.php
$config['mcp_tools.settings']['access']['read_only_mode'] = TRUE;
$config['mcp_tools.settings']['access']['default_scopes'] = ['read'];
$config['mcp_tools.settings']['access']['allowed_scopes'] = ['read'];

$config['mcp_tools.settings']['rate_limiting']['enabled'] = TRUE;
$config['mcp_tools.settings']['rate_limiting']['max_writes_per_minute'] = 10;
$config['mcp_tools.settings']['rate_limiting']['max_writes_per_hour'] = 100;
```

Also: allow only known IP addresses at the web server, keep write
submodules disabled, and read the audit log.

## More

- **Docs:** [QUICKSTART](docs/QUICKSTART.md),
  [CLIENT_INTEGRATIONS](docs/CLIENT_INTEGRATIONS.md),
  [USE_CASES](docs/USE_CASES.md), [TOOL_EXAMPLES](docs/TOOL_EXAMPLES.md),
  [TROUBLESHOOTING](docs/TROUBLESHOOTING.md),
  [ARCHITECTURE](docs/ARCHITECTURE.md),
  [BENCHMARKS](docs/BENCHMARKS.md) (how it compares with the other tool
  sets, measured), [STABILITY](docs/STABILITY.md) (what holds from one
  release to the next), [TOOL_AUTHORS](docs/TOOL_AUTHORS.md) (for
  authors of Tool API tools: what makes models use them well, and the
  check)
- **Events:** the server dispatches PSR-14 events from
  `code-wheel/mcp-events` when a tool starts, succeeds or fails. The
  optional `mcp_tools_observability` submodule writes them to the log.
- **Commands:**

```bash
drush mcp:servers                       # the server profiles
drush mcp:server-info --server=default --tools --resources --prompts
drush mcp:server-smoke --server=default # does the server start?
drush mcp:dev-profile                   # the development preset (see docs/QUICKSTART.md)
drush mcp-tools:check-tools tool_belt   # what a model needs that a module's tools lack
```

- **Tests:** `../vendor/bin/phpunit` from the module folder.
  [TESTING.md](TESTING.md) has the rest.

## Contributing

Issues and merge requests: https://www.drupal.org/project/issues/mcp_tools.
See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

GPL-2.0-or-later
