# MCP Tools - OAuth

A login per Drupal user for the HTTP endpoint (`/_mcp_tools`), on
[Simple OAuth](https://www.drupal.org/project/simple_oauth) 6.

Without it, every call over HTTP runs as the one account set in the remote
settings, whoever holds the API key. With it, an MCP client logs in with an
OAuth access token, and each call runs as that token's user.

## What a token may do

Three things decide it, and all have to allow a call:

- **The client.** A token works here only for the OAuth clients the site
  names at `/admin/config/services/mcp-tools/oauth` (`clients`). Simple
  OAuth does not bind a token to the server it is for, so a token another
  app of the site got would work too. None is named by default. A client
  known by its document (below) counts as named while the site takes
  documents from its host.
- **Drupal's permissions.** Simple OAuth cuts the user's permissions to
  what the token's scopes grant: each scope grants a permission or a role.
  A role the user does not have is not given. Simple OAuth's own
  exceptions: a token that uid 1 authorized keeps uid 1's full access
  (while core's super user policy is on), and so does a token whose scope
  names an admin role its user has; a client credentials token gets its
  scopes' permissions, whatever its client's user has. This endpoint runs
  no call as uid 1 unless "Use site admin (uid 1)" is on in the remote
  settings, for a token as for an API key.
- **MCP Tools' scopes** (read, write, admin). A token always reads. Write
  and admin come only from scopes the site names at
  `/admin/config/services/mcp-tools/oauth` (permission
  `mcp_tools administer`), or with drush:

  ```bash
  drush config:set mcp_tools_oauth.settings scopes.write.0 content_editor --input-format=yaml
  ```

  The names are the scope names of Simple OAuth. Nothing is named by
  default, so a token reads only until a site chooses. MCP Tools'
  `access.allowed_scopes` and the server profiles cap a token as they cap
  an API key.

API keys keep working as before.

## For MCP clients

A request without a valid token gets a 401 with
`WWW-Authenticate: Bearer resource_metadata="…", scope="…"` (the scope
names the site mapped; no `scope` while none is). When it sent a token
we refuse (revoked, expired, unknown), the header also says
`error="invalid_token"` (RFC 6750), and a client can refresh or log in
again by itself. That document,
`/.well-known/oauth-protected-resource` (RFC 9728), names the site as the
authorization server, and `/.well-known/oauth-authorization-server`
(RFC 8414) gives Simple OAuth's endpoints: `/oauth/authorize`,
`/oauth/token`, `/oauth/jwks`.

## Hosted apps an admin did not add first (client ID metadata documents)

Off by default, and experimental. Tried with Claude.ai as a custom
connector on 2026-12-08, through a tunnel to a test site: it made its
client from its document (`https://claude.ai/oauth/mcp-oauth-client-metadata`),
the login and the consent page worked, it spoke MCP 2026-07-28, listed
the content types, created an article (a draft), was refused when it tried
to publish it (the user lacked the right), and refreshed its five-minute
token by itself. If its tool calls never arrive, see "Hosted connectors"
in `docs/TROUBLESHOOTING.md`.

MCP 2026-07-28 names this in place of dynamic client registration. A
hosted app that no one registered on your site names itself by the https
address of a JSON document about it (its name, its redirect addresses).
That address is its client ID. With this on, the site fetches the
document, makes the client in Simple OAuth from it, and keeps it in step.
A person still logs in and says yes on Simple OAuth's consent page.

Turn it on at `/admin/config/services/mcp-tools/oauth`, or with drush:

```bash
drush config:set mcp_tools_oauth.settings cimd --input-format=yaml \
  '{enabled: true, hosts: [claude.ai], scopes: [content_editor]}'
```

- **`hosts`**: documents are taken only from these hosts. Any other
  address is not fetched. With no host, nothing is taken.
- **`scopes`**: such a client may ask only for these scopes of Simple
  OAuth, and gets them when it asks for none. With no scope, nothing is
  taken. Each scope has to have the authorization code grant enabled. A
  change reaches the clients made here when the setting is saved. A scope
  taken away ends their tokens, so their users log in again.

What the site takes, and what it refuses:

- The client ID is an https address with a path, no user name, no
  fragment, no dot segments, at most 255 characters, on a named host.
- The fetch goes only to a public address (the host name is looked up
  once and that address is the one asked), follows no redirect, sends no
  cookie, reads 5 kilobytes at most, and waits 5 seconds at most. It
  needs PHP's curl extension and an IPv4 address for the host.
- The document's `client_id` is the address it was fetched from. It has a
  `client_name` and `redirect_uris`. Each redirect address is https, or
  http on localhost. It has no secret: only public clients with PKCE.
- The client gets the authorization code and refresh token grants, no
  other.
- The consent page shows the address of the document and the host the
  login goes back to, with a warning when that is this computer. A yes
  is not remembered: the page comes every time.
- A document is kept for the time its `Cache-Control` says, between 5
  minutes and a day (an hour without a word). A host that is down keeps
  the client for a day at most; a document that is gone or wrong ends it,
  with its tokens. So does taking its host out of `hosts`, or turning this
  off: the client records made from documents go when the setting is
  saved.
- The client record is saved again only when the document's redirect
  addresses or grants change: Simple OAuth then ends the access tokens of
  every user of that app. A new name alone waits for such a change.
- The metadata says `client_id_metadata_document_supported`, and the
  answer to a login carries `iss` (RFC 9207).

Know what this opens before you turn it on:

- Anyone who can reach the login page can make the site fetch a document
  from a named host: 5 a minute for one address (an IPv6 address counts
  by its /64), 30 a minute for each host. Someone with many addresses
  who uses those up delays new clients of that host for that minute. The
  clients the site knows already are fetched again all the same.
- Whoever controls a document on a named host can be a client. Name only
  hosts whose owner you trust for that.
- A user who allows such a client gives it a token with the named scopes.
  Simple OAuth takes that token on the whole site, not only here.
- A client that redirects to localhost can be played by any program on
  the user's computer. The consent page says so.

Not done: clients that log in with a key (`private_key_jwt`), logos, and
the draft's exception for fetching from localhost while developing.

## Set it up

1. Install Simple OAuth and set its keys (its own README).
2. Make the scopes a client may ask for, each granting a role or a
   permission, and a consumer (a client) that may use them.
3. Enable this module, and name the scopes that give write or admin.
4. Give Simple OAuth's "grant simple_oauth codes" permission to the roles
   of the people who may connect an app: approving one on the consent
   page needs it.
5. On the HTTP endpoint's settings, list the site's public host name under
   Allowed origins: without it the endpoint answers localhost only.

## Limits

- No dynamic client registration (MCP 2026-07-28 deprecates it): a person
  makes the client in Drupal and gives its id to the MCP client, or the
  site takes clients by their client ID document (above).
- The token is not bound to this endpoint (RFC 8707 resource indicators):
  Simple OAuth does not bind tokens to a resource.
- Experimental.
