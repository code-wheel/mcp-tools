# MCP Tools - Approval

A strong call that nobody could confirm waits for a person's approval in
Drupal, and runs once when its client makes the same call again.

## Why

A site that insists on a yes for strong calls (`confirm_destructive_tools`,
on for every site installed with 1.0.0-beta22 or later) asks the client's
user before such a call. Many clients cannot ask (no MCP elicitation), and
on the Drupal AI and MCP Server paths nobody can be asked at all: those
calls were refused. With this submodule they wait for a person instead.

## How it works

1. The call is refused as before, with: "This call now waits as approval
   request #N". The agent tells its user.
2. Someone with the permission **Approve MCP tool calls** (restricted)
   opens Reports, **MCP tool call approvals**
   (`/admin/reports/mcp-tools/approvals`), reads the tool, why it asks,
   who asked, from which client, and the arguments in full (the value of
   a secret, such as a password or a token, shows as hidden with its
   size), and approves or denies it. The pages take a login in a browser
   only, not a bearer token or a key.
3. The client makes the same call again. With the same user, the same
   client, and the same arguments, it takes the approval as its yes and
   runs, once. Every other check runs as usual: scopes, Drupal's access,
   the modes, the limits. A denial answers "a person denied this call".

"The same client" is our server's API key or OAuth token over HTTP.
Where the site cannot tell clients apart (MCP Server, the Drupal AI
bridge, the command line), the user alone binds the approval; for an
anonymous caller, also the address it calls from.

An approval or a denial stands for 24 hours; a request waits 7 days, and
one user, or one API key, can have at most 20 waiting. The status report says when calls
wait. The audit log names who approved, denied and took each approval,
and the tool's own audit line says it ran on approval request #N. Cron
removes requests 30 days after they were made.

## What it does not do

- It runs nothing by itself: the call runs when its client makes it again.
- No tool can approve. Approvals live in a database table, not an entity,
  so the JSON:API, entity, clone and undo tools cannot reach them; a person
  decides on the admin page alone. An account a connection made, or whose
  address it set (one an agent could log in as), cannot decide, and no MCP
  tool gives a role that may approve (it counts as an administrator role).
- It matches the call made again by a keyed hash of the tool and its
  arguments. The copy a person reads is kept with the request, without
  the values of secrets.
- A call too large (over 256 KB) or too deep for a person to read, one
  that hides more than 4 KB as secrets, and one that names an entity (by
  handle: a person cannot check here what it stands for) does not wait:
  nothing is approved unseen.
- Clients that can ask their user still do: they never come here.
