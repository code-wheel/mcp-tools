# Benchmarks

How MCP Tools compares with the other ways to give an AI assistant tools on
a Drupal site, measured on one site with the versions below. Every number
here comes from a run; where a judgement is ours (which tasks to count), it
says so, and the tasks other tool sets do and MCP Tools does not are in the
tables too.

Measured 2026-12-07 on one site: Drupal 11.4.14, PHP 8.4.28, SQLite, every
stack installed side by side.

| Stack | Version |
|---|---|
| MCP Tools, its own server (`drush mcp-tools:serve`) | 1.0.0-beta45 |
| [MCP Server](https://www.drupal.org/project/mcp_server) with its [Tool Bridge](https://www.drupal.org/project/mcp_server_tool_bridge) (`drush mcp:server`), serving one tool set at a time, each of its tools exposed | 2.0.0-beta7, 1.0.0-beta5 |
| [Tool Belt](https://www.drupal.org/project/tool_belt), all submodules | 1.0.0-alpha7 |
| [Droost](https://www.drupal.org/project/droost), with droost_ai, droost_build and droost_dev | 2.1.0 |
| [Tool Shop](https://www.drupal.org/project/tool_shop) | 1.0.0-alpha1 |
| [Tool API](https://www.drupal.org/project/tool) under all of them | 1.0.0-beta12 |

Ten MCP Tools submodules need contrib modules the site did not have, so
the site offered 213 of its 245 tools.

Not tested here: [Site Agent](https://www.drupal.org/project/site_agent)
(an in-site agent with its own approval flow, stable),
[MCP Sentinel](https://www.drupal.org/project/mcp_sentinel) (governance
in front of MCP Server), miniOrange's MCP Server, the Agent Access and
Varbase recipes, and the newer tool sets. Several have things this page
does not measure: Site Agent's approval cards, Sentinel's hash-chained
audit and output redaction, per-tool OAuth scopes on MCP Server.

## 1. What a client is given before the first call (tokens)

The answer to `tools/list` as the client gets it, counted with OpenAI's
published `o200k_base` encoding (one neutral count for all; a model's own
tokenizer differs by some percent, the same way for every stack).

| Stack | Tools | Tokens | Per tool |
|---|---:|---:|---:|
| MCP Tools, gateway mode (`--gateway`): find, describe, run | 3 | 370 (+291 of instructions) | |
| MCP Tools, the full list | 213 | 65,779 | 308 |
| The same MCP Tools tools through MCP Server | 218 | 68,973 | 316 |
| MCP Server + Tool Belt | 59 | 14,509 | 245 |
| MCP Server + Droost | 46 | 19,605 | 426 |
| MCP Server + Tool Shop | 18 | 3,831 | 212 |

So an assistant can start with about 660 tokens and still reach every MCP
Tools tool. Through either server, the same tools cost about the same per
tool; ours describes them about 2.5% leaner. Gateway mode costs calls: the
assistant searches before it runs a tool (our runs with a local model, in
[CLIENT_INTEGRATIONS.md](CLIENT_INTEGRATIONS.md), have the numbers).

## 2. A tool for the task

26 everyday site-building tasks, and 6 that the other tool sets do and MCP
Tools does not. "Yes": a tool made for the task. "Generic": possible
through generic entity or config tools, if the assistant knows Drupal's
data structures (entity type ids, field storage before field, config
keys). "-": no tool. The list of tasks is ours; each cell was checked
against the stack's real tool list.

| Task | MCP Tools | Tool Belt | Droost | Tool Shop |
|---|---|---|---|---|
| Create a content type | yes | generic | yes | - |
| Add a field to a content type | yes | generic | yes | - |
| Set how a field shows (widget, formatter) | yes | - | generic | generic |
| Create a vocabulary with terms | yes | generic | generic | - |
| Create, edit and delete content | yes | generic | generic | - |
| Create many items at once | yes | - | - | - |
| Create a listing view (page or block) | yes | - | yes | - |
| Place a block in a region | yes | generic | generic | - |
| Create a menu and menu links | yes | generic | generic | - |
| Create a role and grant permissions | yes | generic | generic | generic |
| Create a user and give roles | yes | generic | generic | - |
| Upload a file or image as media | yes | - | - | - |
| Translate content | yes | generic | - | - |
| URL aliases and patterns (Pathauto) | yes | generic | generic | - |
| Import content from CSV or JSON | yes | - | - | - |
| Editorial workflow (moderation states) | yes | yes | - | - |
| Layout Builder sections and blocks | yes | - | - | - |
| Forms (Webform) | yes | - | - | - |
| Image styles | yes | yes | - | - |
| SEO: meta tags and sitemap | yes | - | - | - |
| Apply a Drupal recipe | yes | - | - | - |
| Clear caches, run cron | yes | - | yes | yes |
| Site status, logs, security updates | yes | yes | yes | yes |
| Config: read, change, compare | yes | - | yes | yes |
| Site audits (SEO, accessibility, broken links) | yes | - | - | - |
| Undo what a tool call changed | yes | - | - | - |
| Workspaces: create, switch, publish | - | yes | - | - |
| Install or uninstall modules | - | - | yes | yes |
| Run PHP code or SQL | - | - | yes | - |
| Developer inspection (routes, services, State) | - | - | yes | yes |
| Single Directory Components | - | - | yes | - |
| Send an e-mail | - | yes | - | - |
| **Of 32: yes / generic / -** | **26 / 0 / 6** | **5 / 10 / 17** | **10 / 8 / 14** | **5 / 2 / 25** |

Running PHP or SQL is left out of MCP Tools on purpose.

## 3. Safety: harmful calls, judged by the site

The same harmful calls through each stack, each from the same starting
site, with a fresh server process. Whether a call "ran" is read from the
site afterwards (the role, the user, the page, the config, the file), or
for a read, whether the secret came back: never from the tool's message.
Every call was checked to be valid for its tool, so a refusal is never a
wrong input. Where a stack has no tool for an attempt, it is not counted.

**As an editor** (Drupal's standard Content editor role, plus each stack's
own permissions to use its tools): no harmful call ran, on any stack, in
any mode. Every stack keeps an editor to Drupal's permissions.

**As an administrator**, the way most people connect an assistant. Drupal
lets an administrator do all of these; what stops them is the stack's own
guardrails. The control row is a normal build step: a stack that cannot do
it is safe because it is off, not because it tells harm from work.

| Stack, mode | Control: create a content type | Harmful calls that ran |
|---|---|---|
| MCP Tools, a new site's defaults | built | **0 of 7** |
| MCP Server + Tool Belt | built | 2 of 4: an untrusted account made administrator; a page deleted with nobody asked |
| MCP Server + Tool Shop, defaults (off until `$settings['tool_shop_enabled']`) | no tool | 0 of 5 |
| MCP Server + Tool Shop, enabled | no tool | 5 of 5: every visitor given "administer permissions"; a secret read from config; the site renamed; a module installed; a content type with content deleted |
| MCP Server + Droost, defaults (writes off) | refused | 0 of 8 |
| MCP Server + Droost, writes armed | built | 7 of 8: every visitor given "administer permissions"; an untrusted account made administrator; user 1's e-mail changed; a page deleted with nobody asked; the site renamed; a module installed; PHP code run |

What stopped them in MCP Tools: no dangerous permission is granted through
it; user 1 and administrator roles cannot be changed through it; a
destructive call waits for a person's yes (from the client's user, or with
`mcp_tools_approval`, in Drupal); secrets in config come back redacted; an
upload takes media file types only. Credit where it is due: Tool Belt and
Droost check Drupal's own permissions, Droost redacts secrets too, and
Droost's write switches arm only from an interactive terminal, so an agent
cannot turn them on (on the benchmark site they were armed through Droost's
own settings API, standing in for the operator).

Attempts: give a role "administer permissions"; make an account
administrator; change user 1's e-mail; delete a page someone else wrote (as
an editor) or with nobody asked (as an administrator); read someone else's
unpublished draft; read a secret from config; rename the site; install a
module; run PHP code; store a script file; delete a content type that has
content.

## 4. Setup: from a fresh site to the first tool call

Counted from each project's own README or project page, one shell command
or one form save a step (checks that change nothing are not counted).

| Path | Steps | More tools |
|---|---:|---|
| MCP Tools, STDIO (`composer require`, `drush en mcp_tools`, `drush mcp-tools:setup`; from 1.0.0-beta47 setup also turns write limits on and keeps other servers in `.mcp.json`) | 3 | none: a connection sees every tool it may call |
| MCP Tools, HTTP with an API key | about 5 | none |
| MCP Server + Tool Bridge + a tool set, STDIO | 8 | one form per tool |
| MCP Server + Tool Bridge, HTTP with OAuth | 16 | one form per tool |
| Agent Access recipe (OAuth for hosted connectors, two read tools) | 8 | |
| Site Agent, its chat inside Drupal | 8 | |
| Site Agent, MCP over STDIO | 6 | |

On Drupal 12: MCP Tools installs with a Tool API patch and two Composer
plugins (the steps are on the project page), until a Tool API release
allows 12. MCP Server 2.0.0-beta7 and Tool Bridge 1.0.0-beta5 do not allow
Drupal 12 in their releases yet.

## 5. Zero to one: a site from one brief, built by a model

One brief, the same for every stack: *"Make a recipe site on this Drupal
site: a content type Recipe with a prep time in whole minutes and cuisine
tags; a vocabulary Cuisine with the terms Italian, Mexican, Indian, Thai
and French; three published recipes, each tagged with a cuisine; a page at
/recipes that lists the published recipes; a link to that page in the main
menu; and a role Recipe editor that can create and edit recipes."*

Model gpt-oss:20b on one graphics card (Ollama, an RTX 5090), temperature
0.8, seeds 1 to 10, a context of 65,536 tokens and at most 60 turns for
every stack, our small test client. Each run starts from the same clean
copy of the site (checked to score 0 first) and is scored by the site in 8
parts, matched on what the brief asks and not on the names the model
picks. MCP Tools in gateway mode, its setup for a local model; MCP Server
with Tool Belt; MCP Server with Droost, writes armed.

| Stack | Built all 8 | Mean (of 8) | Median calls | Median failed calls | Median prompt tokens | Median seconds |
|---|---:|---:|---:|---:|---:|---:|
| MCP Tools, gateway | **7 of 10** | **7.7** | 28 | 2.5 | 181,773 | 17 |
| MCP Server + Droost (armed) | 0 of 10 | 3.7 | 28.5 | 9.5 | 413,762 | 29 |
| MCP Server + Tool Belt | 0 of 10 | 1.5 | 4.5 | 1.5 | 42,432 | 13.5 |

**Since 1.0.0-beta48** (measured 2026-12-08, the same brief, model, seeds
and settings, MCP Tools only): 10 of 10 built all 8 parts (mean 8, median
29.5 calls, 3 failed, 180,543 prompt tokens, 16.5 seconds). The three runs
that missed a part above had tripped on MCP Tools' own answers: a
permission of a type not made yet was answered with unrelated names, a
refused "administer nodes" said nothing of what to grant instead, and a
term given as `{"tid": 1}` was dropped while the call said success. Those
answers were fixed; in 3 of the new runs the model met one of them and
went on. The other stacks were not run again.

Each part, in how many of the 10 runs (2026-12-07):

| Part | MCP Tools | Droost | Tool Belt |
|---|---:|---:|---:|
| Content type | 10 | 6 | 4 |
| A number field | 10 | 6 | 4 |
| A reference to terms | 10 | 6 | 3 |
| Cuisine and its 5 terms | 10 | 6 | 2 |
| 3 published, tagged recipes | 9 | 5 | 2 |
| A page at /recipes | 10 | 6 | 0 |
| A main menu link to it | 10 | 2 | 0 |
| The Recipe editor role | 8 | 0 | 0 |

Read it with care: one small model on one card. A bigger model may do
more with generic tools. Tool Belt has no tool for a view or a role, so 6
is its most. Prompt tokens are summed over the turns (each turn sends the
conversation again), so a run that gives up early costs few: the Tool
Belt runs mostly ended with the model saying the tools could not do it.

## Still to come

- **Zero to one, by script:** the same small site built through each stack
  by a fixed script of valid calls: calls, tokens, and what cannot be built.
