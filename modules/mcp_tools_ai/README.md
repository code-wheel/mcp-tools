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
ToolsFunctionOutput::$name must not be accessed before initialization", or
"Function with name ... not found" for a streamed answer). Local models do
it now and then, most often by calling a tool by the name find gave. This
module answers such a call instead, and the run goes on:

- An agent with `mcp_tools_execute_tool` runs the name as a tool through
  it, with that function's rules: the tool's own access, the site's scopes
  and limits, and only the operations in `exposed_operations`.
- Any other agent is told it has no such function and nothing was run, by
  the function call "MCP Tools: answer to a call of a missing function".
  It is listed among the tools an agent can be given; it is not one to
  give an agent.

A call is never run under a function its agent was not given: Drupal AI
looks a name up among all of the site's function calls, so before, a
streamed call of an action or another agent's tool ran. Calls of the
agent's own functions are left as they are. This holds for every agent on
the site, not only ones with MCP Tools' functions.

Before 1.0.0-beta48 this README gave a patch for Drupal AI that skipped
such a call. Remove it if you applied it: with it, the call is gone before
this module can answer it, and the model hears nothing.

## How it works

- `Plugin/AiFunctionCall/Derivative/ToolApiFunctionCallDeriver` emits one
  FunctionCall per Tool API tool whose operation is in `exposed_operations`
  and whose module the site offers,
  mapping the tool's typed inputs to context definitions.
- `Plugin/AiFunctionCall/ToolApiFunctionCall` is the adapter. On `execute()` it
  sets the tool's input values, runs it, and returns the result.
