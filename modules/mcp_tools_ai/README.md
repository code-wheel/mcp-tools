# MCP Tools - AI Function Calls

Exposes MCP Tools' [Tool API](https://www.drupal.org/project/tool) tools to the
Drupal AI ecosystem ([AI](https://www.drupal.org/project/ai),
[AI Agents](https://www.drupal.org/project/ai_agents)) as native
**Function Calls**, so AI agents and assistants running *inside* your Drupal
site can use the same library that MCP clients use from outside.

No per-tool code: a deriver surfaces every Tool API tool as a
`drupal/ai` FunctionCall, and execution is delegated back to the tool (which
still enforces its own access check). Another module's tools are offered
only if that module is ticked under "Tools of other modules" on the MCP
Tools settings page (every module's while none was chosen).

## Requirements

- `mcp_tools` (and any submodules whose tools you want exposed)
- `drupal/ai` (`ai`)
- `drupal/tool` (`tool`)

## Curated by default

AI agents pick tools more reliably from a focused set, and exposing write
operations to autonomous agents is risky. So by default only **read** and
**explain** operations are exposed (query-only). Enable more at
**Configuration → Web services → MCP Tools - AI Function Calls**
(`/admin/config/services/mcp-tools/ai`) or via config:

```yaml
# mcp_tools_ai.settings
exposed_operations:
  - read
  - explain
  - transform   # derive/reshape
  - trigger     # run an action (cron, cache clear, …)
  - write       # create/modify: opt-in, used with care
```

An agent inside the site cannot ask a person. So a tool that declares
itself destructive is refused on a site that insists on a yes (the
setting "Strong calls need a confirmation" of MCP Tools, on for a site
installed with 1.0.0-beta22 or later).

Tools become available to any `drupal/ai` consumer (for example the AI Agents
module) under the `mcp_tools` function-call group.

## Find, describe and run: every tool through three calls

A local model cannot hold a function call for every tool. Three more
function calls, in the same group, reach them all, as an MCP client in
gateway mode does:

- `mcp_tools_discover_tools`: find tools by keyword.
- `mcp_tools_get_tool_info`: the inputs of one tool.
- `mcp_tools_execute_tool`: run one tool by name, with its arguments.

A run keeps the rules of the function call of one tool: the tool's own
access, the site's scopes and limits, and only the operations in
`exposed_operations`. A write tool on a site that opens read and explain
is refused with that reason.

Which to give an agent: in our runs (gpt-oss:20b, 12 tasks, 6 runs each,
2026-11-27) an agent with the function calls of seven modules (74 tools)
did 71 of 72, and one with these three did 60 of 72. So give the tools
the tasks need when they fit the model, and these three when the tasks
need tools beyond them.

## With Tool API's own AI connector

Tool API has an AI connector too (`tool_ai_connector`, experimental). Its
function calls ran every tool past the rules above. With this module on,
they run through ours: the same names (`tool__...`) for the agents that
use them, and the tools this site does not open to Drupal AI are not
offered there either.

## When a model calls a function the agent does not have

Drupal AI 1.5 and 1.6 end the agent's whole run then ("Typed property
ToolsFunctionOutput::$name must not be accessed before initialization").
Local models do it now and then. A small patch makes Drupal AI skip such
a call instead. Ours, for the OpenAI-style providers (Ollama among them);
it fits 1.5.3 and 1.6.0-beta1:

```bash
composer config allow-plugins.cweagans/composer-patches true
composer require cweagans/composer-patches
mkdir -p patches
curl -fL -o patches/ai-unknown-function-call.patch https://raw.githubusercontent.com/code-wheel/mcp-tools/1.0.0-beta33/docs/patches/ai-1.x-unknown-function-call.patch
composer config --merge --json extra.patches '{"drupal/ai": {"Skip a call to a function the agent lacks": "patches/ai-unknown-function-call.patch"}}'
composer patches-relock
composer patches-repatch
```

## How it works

- `Plugin/AiFunctionCall/Derivative/ToolApiFunctionCallDeriver` emits one
  FunctionCall per Tool API tool whose operation is in `exposed_operations`
  and whose module the site offers,
  mapping the tool's typed inputs to context definitions.
- `Plugin/AiFunctionCall/ToolApiFunctionCall` is the adapter. On `execute()` it
  sets the tool's input values, runs it, and returns the result.
