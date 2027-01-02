# Changelog

All notable changes to the MCP Tools module will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/).

## [1.0.0-beta57] - 2027-01-01

### Security

- **A person is asked before a recipe is applied, whoever wrote it.** Only a
  recipe written through MCP was asked about. One that was on the server
  already could make the role of the connection's own user an administrator
  role, and nobody was asked. It took the admin scope, the recipe tools and,
  where tools follow Drupal's access, "administer modules".
  `mcp_recipes_apply` now asks about every recipe. The question names first
  what it finds that changes roles, permissions, accounts and other access,
  then the modules and the rest. Where nobody can be asked the recipe is
  refused, also on a site that lets other strong calls run there. A site
  that applies recipes through a client that cannot ask will notice: apply
  them with `drush recipe`, or switch the question off.
- **The switch for it is a person's alone:** "Ask a person before a recipe
  is applied" on the settings form, on for every site. It is not
  configuration, so no recipe, undo or configuration tool can change it.
  The log says who changed it, and the status report says when it is off.
- **A yes runs one call.** On MCP's 2026-07-28 revision a client answers a
  question by sending the call again with the answer. The same yes sent once
  more ran the call once more, and nobody was asked: for a recipe, a delete
  and every other call that asks. It took a client that re-sends an old
  answer; a model cannot do that by itself. A yes is now used up by the call
  it runs, is the user's own, and has to come within an hour. Otherwise the
  user is asked again.
- **A long question on the approval list says when it is cut**
  (`mcp_tools_approval`). Text after 4000 characters was left out without a
  word, and when only that part changed, the approval stood. Now 12,000
  characters are shown, a cut is marked, and a change in the part that is
  cut off needs a new approval.

### Fixed

- **An answer that came too late was an internal error.** When what the
  question said had changed in the meantime, the client is now sent the new
  question (MCP SDK 0.9 and later).
- **Pages of `mcp_search_api_search` could repeat and miss items.** Items
  that match equally well had no fixed order, so on some databases a second
  page repeated the first. Equal matches are now in the order of their ID.

## [1.0.0-beta56] - 2027-01-01

A review of the code that no earlier audit had read. Each fix below has a
test that failed before it.

### Security

- **`mcp_place_block` and `mcp_configure_block` could make Drupal unserialize
  any class.** Both took `block_serialized`, a setting of Layout Builder's
  inline blocks, and Drupal unserializes it when a visitor opens the page.
  With a suitable class on the site, that can run code. It took the write
  scope, the block tools, Layout Builder and a custom block type, and
  "administer blocks" on a site where tools follow Drupal's access. Every
  release before this one has it. No tool takes that setting now, at any
  depth, and blocks that Drupal's own block page does not offer are not
  listed or placed. **A block that was placed with it is still there after
  the update:** the release notes have a command that lists such blocks. A
  site that cannot update, on Drupal 10 or before 11.4, closes the hole by
  uninstalling `mcp_tools_blocks`.
- **Several messages in one request through MCP Server** are refused by
  `mcp_tools_policy`, as MCP Tools' own endpoint does. With MCP SDK 0.9 a
  cache clear among them made the calls after it run with all the user may
  do, and not with what the OAuth token allows. SDK 0.10 refuses them by
  itself.
- **OAuth clients known by their document** (`mcp_tools_oauth`). A client ID
  in another letter case got round the limit on its scopes, up to what the
  user approved on the consent screen. Only the exact ID is taken now. A
  client that an administrator unpublished stays so when its document
  changes or was gone for a while.
- **The IP list of the remote server.** A line like `10.0.0.0/` allowed every
  IPv4 address, and `/33` or a netmask made every request an error. The form
  refuses such a line, and one that is stored already matches nobody, one
  that happened to work too, such as `10.0.0.0/8 # office`. **If
  every line of your list is wrong, nobody gets in until you correct it.**
  Requests needed a key all along.
- **MCP Server tools under another name** (`mcp_tools_policy`). A tool that
  other code renames was not judged: no scope, mode, limit or audit line.
- `mcp_search_api_search` searched, filtered on and quoted fields the user
  may not view, also where a field is hidden on some items only. Its counts
  told of them too, and of the words of content the user may not view: up
  to 200 results are now checked before they are counted, and that content
  is not counted (`not_shown` is 0 then). A word to leave out ("-word")
  looks at the fields the user may view only. Words are refused for an index
  without a text field: a short one found every item.
- `mcp_scheduler_get_schedule` and the list of scheduled content show dates
  to who Scheduler shows them to: "view scheduled content", or "schedule
  publishing of nodes" for what one owns or may edit.
- A webform element's custom display format is Twig, and needs "edit webform
  twig" as in Webform's own form.
- A field group takes plain attributes only, and no element such as `script`.
- A file is not fetched or uploaded into a folder Drupal writes itself, such
  as `styles` or `css`.
- `mcp_templates_export` asks Drupal's permissions for content types, their
  fields and vocabularies, as it did for roles.
- The audit line of a fetched file keeps no query or user name of its
  address.

### Changed

- **Text is no longer taken as yes.** In a map of updates, a status of
  "false" or "unpublished" published the page in `mcp_update_content`, the
  batch update and the translation update; "blocked" activated an account;
  "false" put content in the sitemap and showed a menu link. Such text now
  means what it says, or the call is refused. So is an empty or null status,
  which took a live page off the site.
- **More calls say what goes, or ask first.** The question before a delete of
  a content type, field, menu, role or webform counts the content, links or
  accounts that go with it. `mcp_update_webform` asks before it turns on a
  purge of submissions, or takes away elements that drafts have answered. A
  batch delete says that every language goes.
- **The undo of a term import** is refused while a term that a person made
  hangs only under the imported ones: Drupal deleted it too.
- **Write limits** through MCP Server over HTTP and the Drupal AI bridge
  count per signed-in user, not per address.
- Between this update and `drush cr`, a tool's change to content is refused
  where `mcp_tools_undo` is on: it could not be written down for an undo.
- `mcp-tools:remote-key-create` refuses a `--ttl` that is not a number of
  seconds: "never" made a key for ever, and "30d" one for 30 seconds.
- **`mcp_tools_paragraphs` can be enabled on Drupal 12** with Paragraphs
  1.24.0, the first Paragraphs release that allows it. Its tests, and the
  translation, content and media tests that use Paragraphs, pass on Drupal
  12.0.1. The README no longer lists it as waiting.
- **`mcp_tools_ultimate_cron` can be enabled on Drupal 12** with Ultimate
  Cron 2.0.0-rc1, its first release that allows it. Its tests pass on
  Drupal 12.0.1. The README no longer lists it as waiting. The submodule's
  install command names the release candidate: there is no stable 2.x yet,
  and on a site that takes only stable releases Composer refused the old
  command.

### Fixed

- A batch delete without `force` kept a published page, but deleted an
  unpublished one whose translation was published.
- A new page in a batch with the status "true" was saved unpublished, and the
  call did not say so.
- The list of scheduled content says when there is more of one kind: with
  `type` "publish" or "unpublish" it never did. It said to ask with an
  offset, which the tool does not take: it is a higher `limit`.
- A clone keeps no Scheduler date: cron published a copy that the answer
  called unpublished.
- A batch or redirect import with an item of the wrong shape reports that
  item and does the rest. It stopped halfway and did not say what it saved.
- `mcp_fetch_remote_image` saved the file before the media type refused it,
  and failed for the folder `public://`.
- Failed publishes, fetches, display changes and queue runs leave an audit
  line.
- `mcp_update_webform` with both `elements` and `set_elements` dropped the
  first and said it had worked.
- `mcp_structure_setup_taxonomy` keeps a term's description and weight.
- `mcp_structure_list_content_types` counts only what the user may see.
- Enter in a text field of the remote settings form saves the form. It
  pressed "Create MCP Executor Account" or the first Revoke.
- A call through MCP Server that its SDK rejects no longer uses up the
  approval a person gave.
- The notice for 1.0.0-beta55 below said less than was true: see there.

## [1.0.0-beta55] - 2026-12-31

### Security

- **`mcp_update_user` could make an account an administrator.** A role given
  as `{"target_id": "administrator"}` in `updates.roles` passed the check
  that no tool gives an administrator role, from beta21 to beta54. It took a
  connection with the write scope and the user tools. In beta21 and beta22
  that was enough; beta23 to beta30 also asked "administer users" on a site
  where tools follow Drupal's access; beta31 to beta54 asked "administer
  permissions" as well. (Corrected after the release: this said that all of
  them needed both permissions.) Roles are now machine
  names and nothing else, in the four tools that give them. **Update, and
  look at who has an administrator role on the People page.**

### Changed

- **Reading asks Drupal's own permission.** A tool that shows what an admin
  page shows now needs that page's permission, on a site where tools follow
  Drupal's access (new sites since 1.0.0-beta23). The tool permission alone
  showed the log, the status report, any configuration and what each role
  may do. **An account that is not an administrator can lose tools until
  its role has the permission**; a call by the tool's name says which one:
  - "access site reports": `mcp_tools_analyze_watchdog`, and the log part of
    `mcp_analysis_performance`.
  - "administer site configuration": site, system and file system status,
    cron, queues, updates, cache status, `mcp_analysis_performance`, the
    status resources and the site brief prompt.
  - "export configuration": `mcp_tools_get_config`, `mcp_tools_list_config`
    and the configuration resource.
  - "synchronize configuration": `mcp_tools_get_config_status` and
    `mcp_config_mcp_changes`, as `mcp_config_changes` did.
  - "administer permissions": roles, permissions and
    `mcp_analysis_security`.
  - The module's own permission for redirects, URL alias patterns, search
    servers and indexes, the sitemap, metatag defaults, image styles,
    themes, blocks, Layout Builder, field groups, recipes, cron jobs and
    unused fields.
- `mcp_config_preview` asks what the previewed operation asks.
- `mcp_list_text_formats` gives the formats the user may write in, and who
  else may use them only to "administer filters".
- `mcp_search_api_list_indexes` gives a user who only searches the names of
  the enabled indexes.
- `mcp_undo_recent` names the configuration another account changed only to
  "view mcp tool calls", as it did for content.
- `mcp_templates_export` asks "administer permissions" for a role.
- `mcp_moderation_review_queue` and `mcp_get_text_format` say which roles
  may do what only to "administer permissions" and "administer filters", and
  the second now gives the roles that hold the permission: its list was
  empty.
- `mcp_layout_get` asks "configure any layout" and the display permission of
  the entity type it reads.
- The site snapshot lists views, menus and themes to who may administer them.
- `mcp_jsonapi_list_entities` of content or terms with a filter, the
  moderation lists and `mcp_tools_get_users` count only what the user may
  see: a count said whether a draft with a given title exists.
- Term and menu link counts leave out what the user may not see.
- **Two more calls ask a person first**, as a delete does. Exporting the
  configuration (`mcp_config_export`) writes over the sync directory, and
  now declares itself destructive. Giving an account a role that has
  permissions Drupal marks for trusted roles only asks in
  `mcp_assign_user_roles`, `mcp_create_user`, `mcp_update_user` and
  `mcp_batch_assign_role`. Where nobody can be asked, a new site refuses
  them, or they wait for an approval in Drupal.
- **A yes is for what the question said.** An export has the same arguments
  each time: an approval of "1 changed" no longer lets 500 through. When the
  reason changed, the call asks or waits again.
- The question before a delete says when it did not look up what uses the
  content (more than 30 such questions in a minute). It read as if nothing
  did.
- `mcp_create_user` and `mcp_update_user` refuse a role that does not exist.
  Drupal saved the name, and the account got the role on the day one was
  made with it.
- The question before an undo names a powerful role it gives back.
- `mcp-tools:remote-setup` names the permissions of Drupal that the read
  tools of the chosen categories need. It does not grant them.

### Fixed

- **The install and update commands in the docs work on a new site.** A new
  Drupal site takes stable releases only, so `composer require
  drupal/mcp_tools` found no version: the README and the quick start allow
  betas first.
- `mcp_clone_with_references` commits its transaction itself. Leaving that
  to PHP is deprecated in Drupal 11.5. A PHP error in a hook no longer
  leaves half a clone behind.

## [1.0.0-beta54] - 2026-12-29

A security audit before 1.0.0. Every call below needed a connection that
already had the tools; what it could do went past what its user may do on
the site.

### Security

- **Files.** A tool attaches a file only for a user who may download it. A
  private file could be put in a media item that everyone may see.
- **Text formats.** No tool writes a text in a format the user may not use.
  A user without `full_html` could write a script into a term description or
  a page an administrator had written in it, and into a view's text through
  `mcp_translate_config`. An undo, an older revision, a clone and a field's
  default value bring such a text as it was. A translated text of
  configuration is now kept with its format, as Drupal does.
- **Translations.** A new translation asks the access to each field it
  sets, in the content and in its paragraphs: it could publish itself, or
  name another author. A translation that waits as a draft is no longer
  replaced by a second one.
- **Content types and IDs** among the fields of a create or an update are
  refused: a type went past the access to create that type.
- **Recipes.** A recipe inside another recipe's folder counts as not
  reviewed, and an include given by its path is followed when the modules
  it installs are checked. `mcp_recipes_validate` finds such an include.
- **Scheduler.** `mcp_scheduler_publish` asks before a publish date takes a
  live page offline until then, also when the date is given in words.
- **Fields the user may not view** are left out of the node resource, the
  text to translate and the SEO, accessibility, link and duplicate checks.
  `mcp_content_edit_text` and the filters of `mcp_jsonapi_list_entities`
  refuse them: their answers told what the field holds.
- **Content the user may not view:** the SEO and accessibility checks ask
  first; unpublished terms are left out of `mcp_structure_get_vocabulary`,
  and unpublished paragraphs of the text to translate; `mcp_undo_recent`
  gives no titles of it; `mcp_tools_get_menu_tree` shows disabled links to
  who manages menus.
- **JSON:API tools** are for content only. They could delete a content
  type, a view or a role. The records of the undo module are internal.
- **New views of terms** list published terms only.
- **Logs.** A password or key in an address, in a log line or in an error
  given to Drupal AI, is redacted.
- **HTTP.** Several messages in one request are refused with every version
  of the PHP SDK, as SDK 0.10 does. After a cache clear the next message of
  the same request ran without the limits of its key or login.
- `mcp_assign_user_roles` leaves uid 1 and administrators alone, as the
  other user tools do.
- Each API key has its own limit of 20 calls that wait for approval.
- An undo does not give an administrator role back.
- Content that Drupal cannot validate is not saved.
- **Audit log.** A call that a tool refuses for Drupal's access or for a write
  limit leaves a line, and so does a tool that breaks while it writes. The
  README said so already.
- **JSON:API settings.** Saving the form keeps blocked types whose module is
  not enabled. If you saved it before, look at the list: `redirect` and
  `webform_submission` may be gone from it.

### Fixed

- **A mode chosen on the settings page is applied.** The page said "Applied
  production mode preset settings" and changed nothing. If you chose a mode
  there before, look at the settings, or choose Custom, save, and choose
  the mode again.
- A redirect from an address with a query (`/shop?id=7`) works. It was made
  and never matched. Ones made before need their source set again.
- `mcp_entity_clone_with_refs` with a paragraph field gives a clone that has
  its paragraphs. It showed none. The clone of a menu link is disabled, and
  so is that of a page in a field that keeps revisions.
- `mcp_config_export` says when the export failed, and keeps the list of
  changes that wait for one. It said success.
- An undo that breaks halfway says what it put back.
- A translation with a value that was wrong before can be edited.
- A content type whose body field cannot be made is not left behind, and a
  template does not take a field of another kind for its own.
- `drush mcp-tools:remote-key-create` refuses a scope that does not exist.
- `mcp_redirect_import` refuses a status code that is not a redirect.
- `mcp_get_webform` gives the fields inside a fieldset or a wizard page,
  under `elements`, and leaves out private ones for who may not edit the
  form.
- `mcp_menus_update_menu_link` refuses a parent that is under the link
  itself: the branch dropped out of the menu.
- An empty line under "Allowed hosts" no longer leaves a gap in the list.

## [1.0.0-beta53] - 2026-12-28

### Fixed

- **Setup works on Drush 15.** `mcp-tools:setup` and
  `mcp-tools:client-config` wrote a client config that starts
  `vendor/bin/drush`. Drush 15 (Drupal 11.5 and later) has no such command
  any more, so the client got no server. They now name core's
  `vendor/bin/dr` when the site has Drush 15 or later, or no Drush. An
  entry setup wrote before is changed to `dr` when you run setup again, and
  keeps its options; one you wrote by hand is left alone, with a warning.

## [1.0.0-beta52] - 2026-12-22

### Changed

- **Drupal 11.4 or later, or Drupal 12.** The module and every submodule
  now require `^11.4 || ^12` (before: `^11 || ^12`): the Drupal 11 minors
  with security support. Sites on Drupal 11.0 to 11.3 stay on beta51 until
  they update core; Composer does not offer them beta52.
- **Every command runs on Drupal's own console too.** The 17 commands
  (`mcp:status`, `mcp:tools`, `mcp-tools:setup`, `mcp-tools:serve` and the
  others) are Symfony Console commands in each module's `src/Command`, with
  a Drush class of the same name beside them. `drush` runs them as before:
  the same names, aliases, arguments, options, output and exit codes.
  Core's `vendor/bin/dr` runs them as well. Drush-only commands are to stop
  working by Drupal 13. What shows: `drush help` gives the examples in the
  help text, and the commands no longer take Drush's `--notify` and
  `--xh-link`.
- The code that ran only on Drupal before 11.4 is gone: the
  `#[LegacyHook]` functions in the `.module` files, the
  `#[LegacyRequirementsHook]` functions in the `.install` files (their
  checks are in the requirements classes, where 11.4 and 12 run them), and
  the fallbacks for `getOriginal()`, `listVisibleRegions()` and
  `RequirementSeverity`.
- The base module's tests are in the package: the submodules' tests use
  its traits, and could not run from a package without them.
- The service `mcp_tools.user_analysis` takes the current user as a third
  argument (`@current_user`). This matters only to code that builds the
  service itself.
- Tests: no PHPUnit 12-only attribute (a double nothing is expected of is
  a stub), and class names imported as Rector writes them.

### Fixed

- Revision lists no longer call `NodeStorage::revisionIds()`, deprecated
  in Drupal 11.3 and removed in 13: an entity query, newest first as
  before.
- `mcp_tools_oauth` calls Simple OAuth's `getClient()`, not the
  deprecated `getConsumer()`, so it needs Simple OAuth 6.1.5 or later
  (before: 6.0).
- Smaller deprecations drupal.org's Upgrade Status found: the list
  builder's cacheability, node's `NodePreviewMode`, and two duplicate keys
  in the update status labels.

### Drupal 12

- **drupal.org's Project Update Bot finds nothing to change.** Its
  analysis (Upgrade Status and Rector on Drupal core 11.x, PHP 8.5) now
  reports only that `mcp_tools_mcp_server`, the bridge to MCP Server 1.x,
  is deprecated, which it is: it stays until MCP Server's Tool Bridge is
  stable. On beta50 it reported 172 errors, all in tests or in code
  already guarded for both versions. The same analysis now runs before
  every release.
- Tested on Drupal 12.0.1: the tests of `mcp_tools_redirect` (Redirect
  1.14.0), `mcp_tools_ai` (Drupal AI 1.6.0) and `mcp_tools_policy` (MCP
  Server 2.0.0-beta9 with its Tool Bridge 1.0.0-beta7) now run and pass
  there, beside the submodules tested before.

## [1.0.0-beta51] - 2026-12-13

### Added

- **The gateway on MCP Server.** `mcp_tools_policy` has the gateway's
  three tools as Tool API tools: `mcp_gateway_find`,
  `mcp_gateway_describe` and `mcp_gateway_run`. `drush mcp-tools:bridge
  --gateway` maps only them into MCP Server's Tool Bridge, and a client
  reaches every MCP Tools tool through them for about 660 tokens a
  connection, in place of some 300 for each tool mapped. The tool that is
  run keeps its own rules, as a call by its own name: its permission and
  access check, the scopes and modes, the limits, the audit line and the
  yes before a destructive tool. They reach MCP Tools' tools only (another
  module's tool is mapped on the bridge's form, or not at all), they are
  not offered on MCP Tools' own server or in Drupal AI, and the role needs
  the new permission `mcp_tools use gateway`. Clients are told run may
  change the site (a write, possibly destructive, not safe to repeat), so
  a client that asks its user before a write asks before run too. Without
  `--gateway` the command maps every tool but these three; `--remove
  --gateway` takes away the three only; `--gateway --read-only` is refused
  (it would leave out run: give the connections the read scope instead).

### Changed

- The Drupal AI gateway's run and the new one share one service,
  `mcp_tools.gateway_runner`. Arguments sent as JSON text are now read,
  and arguments that are not an object run nothing (before, the tool ran
  without them).
- MCP Tools' tool list (`mcp_tools_list_available`) leaves out the
  gateway's tools for MCP Server, as the server's own list does.

### Fixed

- **Audit lines on the newest MCP Server.** MCP Server 2.0.0-beta8 and
  its Tool Bridge 1.0.0-beta6 ask for `mcp/sdk` 0.10, which moved the
  events that say how a call ended. There, `mcp_tools_policy` still
  refused what the rules refuse and asked its yes, but wrote no audit
  line for calls through MCP Server, and a call the SDK refused before it
  ran kept its count in the write limit. It now hears both versions'
  events. Sites on MCP Server 2.0.0-beta7 (`mcp/sdk` 0.9) were not
  affected.
- On PHP 8.5, building a tool list no longer raises a deprecation for
  each MCP Tools tool (`ReflectionClass::getConstant()` of a constant the
  tool does not have), which Drupal logged one by one.
- **Ready for Tool API's next release.** Its 1.0.x branch took
  `isMultiple()` off its input definitions, and every call to it was a
  fatal error there. MCP Tools asks for it only where Tool API has it.
- Tested on Drupal 12.0.0 (unit and kernel tests).

## [1.0.0-beta50] - 2026-12-10

### Added

- **`mcp_tools_field_group`**, a new submodule for
  [Field Group](https://www.drupal.org/project/field_group) (4.1 on
  Drupal 11, 5.x for Drupal 12): group the fields of a form or a display
  in details, fieldsets and tabs, as the content types of Drupal CMS do.
  `mcp_field_group_set` makes or changes a group (label, format, the
  fields and groups it holds, its parent, weight and format settings), and
  `mcp_field_group_list` shows the groups and the fields in none. A field
  is held by one group: put in another, it leaves the first. A tab goes in
  a tabs group. Only fields shown on that form or display can be grouped.
  It needs the write scope and Drupal's access to the form or display.

## [1.0.0-beta49] - 2026-12-09

### Added

- **`mcp_config_enable_module`** (`mcp_tools_config`): enable a module that
  is already in the site's codebase, with the modules it needs, after the
  checks the Extend page makes (the module list read again, Drupal core
  and PHP versions, the versions a module asks of the modules it needs,
  Drupal's checks before an install). It never downloads code: for a
  module that is not there it says `composer require drupal/<name>` (the
  user's) and names close names that are there. It needs the admin scope
  and Drupal's "administer modules", on every site, and is refused in
  config-only mode (an install can make content). The answer names what
  got enabled and the new permissions no role has yet. Uninstalling is not
  offered.
- **A person's yes before every module is enabled, on every site.** Other
  strong calls follow the site's setting for a client that cannot ask;
  this one does not (a new `AlwaysAsksInterface`): a client that cannot
  ask its user, Drupal AI and MCP Server are refused, or the approval
  queue decides.
- **Modules never enabled through MCP**, by this tool or by a recipe
  (`mcp_recipes_create` and `mcp_recipes_apply`, nested recipes too): MCP
  Tools' own, other ways in for AI clients (MCP Server, the mcp module,
  Tool API's AI connector), web APIs an AI client's login could use
  outside MCP Tools' rules (JSON:API, REST, GraphQL), and modules that run
  PHP or show the site's secrets (devel, php, views_php, webprofiler,
  masquerade, backup_migrate and others). The tool also refuses modules
  that bring Tool API tools (which tools an agent gets is the user's to
  choose), experimental modules unless `allow_experimental`, deprecated,
  hidden and test modules. The question for a recipe no person has read
  now names what it installs.

### Fixed

- **Undo no longer writes the module list back** (`mcp_tools_undo`). A call
  that enabled or uninstalled a module or theme (a recipe can) was "undone"
  by putting `core.extension` back: the module dropped off the list with
  its tables and config left, and the site could break. Such a call is now
  refused whole, also on the undo page.
- **A long STDIO session kept a call's yes and approval only until the
  first container rebuild.** After a tool that clears all caches or enables
  a module, a yes the user gave, or an approval a person granted in the
  queue, was missing from the tool's own check: the call was refused again,
  and the queue opened a second request for an approved call. Audit lines
  after such a rebuild had no call ID. The call's state now lasts as long
  as the call.
- **`mcp_tools_check_security_updates` named an output key that is not
  there** ("security"); it is `is_security_update`.
- **The project page said 7 of 10 for the zero-to-one benchmark**; it is 10
  of 10 since 1.0.0-beta48.

## [1.0.0-beta48] - 2026-12-09

### Added

- **`drush mcp-tools:check-tools <module>`**: what a model needs that a
  module's Tool API tools lack (a delete not declared destructive, a
  description naming a tool that is not there, a list whose items are not
  shown, an input with no description, a choice with no values named). It
  reads the definitions and runs nothing. MCP Tools' own 245 tools have no
  finding. For tool authors: docs/TOOL_AUTHORS.md.
- **`drush mcp-tools:bridge`** (in `mcp_tools_policy`): for a site on MCP
  Server, maps every enabled MCP Tools tool into its Tool Bridge in one
  step, where each needed a form (`--read-only`, `--remove`; mappings of
  other modules are left alone). mcp_tools_policy holds them to MCP
  Tools' rules there.
- **docs/STABILITY.md and docs/tool-contract.json**: what holds from one
  release to the next (tool names, inputs, outputs), checked on every
  release.

### Changed

- **Write limits are on for a new site** (120 writes a minute, 2,000 an
  hour, 100 deletes and 300 structure changes an hour: the numbers
  `drush mcp-tools:setup` gives). Safe by default without setup. A site
  that updates keeps its own setting. `drush mcp-tools:setup --no-limits`
  turns off the limits MCP Tools ships with; limits a site set itself
  stay. The development preset (`drush mcp:dev-profile`) turns them off.
- **A tool that works in parts does what the limits allow, and says to
  call again.** An import runs up to 100 rows, or fewer when the limits
  allow fewer now; a content type deleted with its content takes as many
  items as they allow. Before, the whole call was refused with "split it
  into calls", which a caller cannot do for a type.

### Fixed

- **What a small model tripped on in the zero-to-one benchmark** (3 of 10
  runs missed a part): a permission of a content type or vocabulary that
  is not there yet ("create recipe content" before the type) now says to
  create the type first, and names the types there are, where it offered
  unrelated names; a refused "administer nodes" names the type's own
  permissions to grant instead; and a reference given as `{"tid": 1}`
  (or nid, uid, mid, fid, id) is stored as that target, where it was
  dropped while the call said success. A reference item with no id at
  all is refused.
- **A refused key or login token gets `error="invalid_token"` in its 401**
  (RFC 6750). A client takes that as the signal to refresh its token or
  log in again. Found with Claude.ai: after its tokens were revoked it
  sent the old one, got a 401 without the error and waited for a person
  to press Connect. A request that sent no key or token gets no error
  code, as before.
- **The 401 also names the scopes to ask for** (`scope="…"`, the names the
  site mapped, as the protected resource document lists them). MCP's
  authorization spec asks a server for it, and a client asks for those
  scopes before it falls back to the document.
- **A Drupal AI agent's run no longer ends when its model calls a function
  the agent does not have** (`mcp_tools_ai`). Drupal AI 1.5 and 1.6 end
  the run there; local models do it now and then, most often by calling a
  tool by the name the gateway's find gave. An agent with
  `mcp_tools_execute_tool` now runs that tool through it, under its rules;
  any other is told nothing ran, and goes on. A call of a function the
  agent was not given is never run, where a streamed one of an action or
  of another agent's tool ran before. No patch for Drupal AI is needed:
  remove the one the README gave before, which drops the call.
- **The gateway's run function answers arguments it cannot read**
  (`mcp_tools_ai`), as the function call of one tool did: JSON with a
  string left open or a brace too many ended the agent's run in Drupal AI
  ("Malformed inline YAML string"); now the model is told and nothing runs.

## [1.0.0-beta47] - 2026-12-08

### Added

- **`drush mcp-tools:setup`: after `drush en mcp_tools`, one command to
  a connected assistant.** It enables the server (STDIO) and a bundle of tool
  submodules (`site-building` by default, `operations`, or `all`, never
  the ones that change how calls behave: approval, staging, OAuth, the MCP
  Server policy), turns the safety on (a yes before anything destructive,
  the audit log), turns write limits on with room for a site build and an
  import when they are off (120 writes a minute, 2,000 an hour;
  `--no-limits` for local work), and writes `.mcp.json` for Claude Code,
  keeping the other servers in it (`--print` prints it alone and writes no
  file). It only tightens: a site set stricter (read-only, config-only, no
  write scope, limits of its own: the production preset) stays so, and it
  says so. A `drupal` entry already in `.mcp.json` is kept as it is (its
  scope, user, options); setup only adds what is asked for (`--all-tools`
  for other modules, `--uid`).
  `--other-modules=canvas_tools,tool_belt` also offers those modules' Tool
  API tools under the same rules (a project's name stands for its
  submodules), and it names the ones it found on the site. `--http` also
  enables the HTTP endpoint and says how to make a key.
- **Drupal Canvas through MCP Tools:** with Acquia's Canvas Tools,
  `drush mcp-tools:setup --other-modules=canvas_tools` offers its 21
  tools under MCP Tools' rules. Tried with Canvas Tools 1.0.0-beta2 and
  Canvas 1.13 on Drupal 11.4: a Canvas page was listed, created and found
  on the site.

### Fixed

- **A host the HTTP endpoint refuses is logged and explained.** Reached by
  a host name not in Allowed origins, the endpoint answered with the MCP
  SDK's bare 403 "Invalid Host header" and logged nothing, so a site on a
  new address failed after the client's login with no trace. It now logs
  the host and what to set (the drush line adds the host, it does not
  replace the first entry), at the same point and for the same hosts, with
  mcp/sdk 0.9 and later; with older versions the SDK decides alone. The
  settings form no longer calls Allowed origins optional: without it the
  endpoint answers localhost only. `drush mcp-tools:setup --http` says so.

### Tried

- **Claude.ai as a hosted connector over OAuth works**, through a tunnel to
  a test site: Claude.ai made its client from its client ID metadata
  document, the login and the consent page worked, it spoke MCP
  2026-07-28, listed the content types, created an article as a draft, was
  refused publishing it (the test user lacked the right), and refreshed its
  token by itself. On the first try its tool calls were blocked by
  Cloudflare, which stops AI agents (`Claude-User`) on quick tunnels and,
  by default, on new domains: `docs/TROUBLESHOOTING.md` says what to
  allow. The OAuth README now names
  the permission the person approving an app needs ("grant simple_oauth
  codes").

## [1.0.0-beta46] - 2026-12-07

### Added

- **Benchmarks: how MCP Tools compares with the other ways to give an AI
  tools on a Drupal site** ([docs/BENCHMARKS.md](docs/BENCHMARKS.md)),
  measured on one Drupal 11.4 site with MCP Server 2.x and its Tool Bridge
  serving Tool Belt, Droost and Tool Shop side by side: the tokens of each
  tool list (gateway mode starts an assistant at about 660 tokens), a tool
  for 26 everyday site-building tasks (and the 6 tasks others have and MCP
  Tools has not), a safety battery judged by the site (as an
  administrator, MCP Tools ran 0 of 7 harmful calls while it still built),
  the steps to a first tool call, and a site built from one brief by a
  local model (gpt-oss:20b built all of it in 7 of 10 runs with MCP Tools,
  in none with the others). Method, versions and what was not tested are
  in the file.

### Changed

- **The project page on drupal.org is shorter:** four measured reasons, a
  three-command start, the safety that is on from the start, and the
  Drupal 12 steps.

No change to the module's code.

## [1.0.0-beta45] - 2026-12-07

### Added

- **`mcp_tools_approval` (experimental): a strong call that nobody could
  confirm waits for a person's approval in Drupal.** A site that insists
  on a yes refused such a call where the client cannot ask its user (and
  for Drupal AI and MCP Server, where nobody can be asked). With this
  submodule the first call waits as an approval request; someone with
  "Approve MCP tool calls" approves or denies it under Reports, "MCP tool
  call approvals"; and the same call made again, by the same user, from
  the same client, with the same arguments, runs once, with every other
  check as usual. An approval or a denial stands for 24 hours; a request
  waits 7 days. Approvals are kept in a table no tool can reach; the
  person reads the arguments in full but for the values of secrets; an
  account a connection made or changed (one an agent could log in as)
  cannot decide, no MCP tool gives a role that may approve, and the pages
  take a browser login only; and the audit log names who approved, and
  that a call ran on an approval. A call that names an entity by handle
  does not wait. The status report says when calls wait. It works on
  every way in: our server, the Drupal AI bridge, and MCP Server with
  `mcp_tools_policy`, where each call of a POST needs its own approval
  and a POST the door refuses gives its approvals back.

### Deprecated

- **`mcp_tools_mcp_server`, the bridge for MCP Server 1.x.** MCP Server
  1.x never had a release and gets no Drupal 12. MCP Server 2.x serves
  MCP Tools' tools through its own
  [Tool Bridge](https://www.drupal.org/project/mcp_server_tool_bridge),
  with nothing to enable on our side. The submodule still ships and
  works: it stays while that bridge is pre-release, and is removed one
  release after the bridge is stable (that release says so first).

## [1.0.0-beta44] - 2026-12-06

### Security

A full security audit of 1.0.0-beta43, by four read-only reviews (content,
config and files, the transports, the access layer). Each finding below is
fixed with a test that failed on the code before.

- **Uploads are media files, by a user who may make media.**
  `mcp_upload_file` took any extension but a short blocklist, so `.html`,
  `.svg`, `.xml` and `.js` files were saved for good in `public://` and
  served from the site's own address (stored script). It takes the file
  types core's media and file fields take, from a user who may make media
  of some type (or "administer media"), or, for an image, use a text
  format whose editor takes uploaded images. `mcp_fetch_remote_image`
  asks the same before it fetches.
- **The config diff reads config by its name only.** A name with `../`
  read any YAML file the web server could read. Names are checked as core
  checks them.
- **A yes sent before the question is no yes.** On the 2026-07-28 protocol
  revision a client answers a question by sending the call again with the
  answer under the question's name; the SDK names questions by their order,
  so a client sent the yes with its first call and no person was asked.
  Each question is named by a keyed hash of the call. A reply of the text
  "false" or "no" also counted as a yes: only the boolean true does.
- **A person's yes is for the call that asked it, and its tool.** It was
  one flag for the process: a call the STDIO server ran in another fiber
  meanwhile, and a tool a confirmed tool called, took it too.
- **Lists show what the user may see.** The JSON:API list, the content
  lists and search, the scheduled list, the user list (mail, roles, status
  and last access), the file lists (private files), the term lists and
  search, webforms, and the menu tree (IDs of links the user may not
  reach) left nothing out; they count what they leave out (`not_shown`).
  As on Drupal's own pages, menu managers see every link, "access files
  overview" every file, and "view scheduled content" every scheduled
  item. Revision log messages in the moderation history are for those who
  may see the revisions. Internal entity types are not listed by JSON:API.
  The search escapes `_` and `%`, which were wildcards.
- **Reads in another language ask that language:** the revision compare
  and the entity translation read asked view access of the source language
  and showed an unpublished translation.
- **Owner, status and roles ask their field access** however they are
  given: through `fields` in the content and batch tools, and the account
  status and roles in the user and batch tools (core keeps them for
  "administer users"). The translation tools ask the source language's
  update access and every field's. Scheduler's dates ask Scheduler's own
  field access ("schedule publishing of nodes"), metatags the metatag
  field's (Field Permissions), the alt text tool view access and the image
  field's.
- **Grants to every visitor or logged-in user.** A text format that lets
  script through, every account's mail and editing or deleting anyone's
  content are not given to anonymous or authenticated, and a person says
  yes first to any grant to them.
- **An undo a tool asks for gives back permissions and roles only as the
  role and user tools would:** not those never given, not unsafe ones to
  everyone, not a raise of the connection's own account; without the
  structure tools, no permission comes back that way. A person who undoes
  on the tool calls page is held to Drupal's own access.
- **Drupal's pages are not taken.** A view's page at the path of another
  page of the site (as `/user/login` or `/node/%`) is refused, and so is a
  redirect from a sign-in, account or admin page, in any letter case.
- **Recipes from the files directories are not applied by path:** a
  `recipe.yml` uploaded there counted as one a person had read.
- **More of Drupal's permissions:** batch terms ask create access;
  changing which types a workflow covers asks "administer workflows";
  saving the remote settings with another execution account asks
  "administer permissions", as making a key does, and creating the
  executor account also "administer users"; clone with references asks
  view and create access of each referenced item.
- **The remote media fetch** follows redirects itself, each hop asked of
  the address that was checked (DNS rebinding); stops a download at the
  size cap instead of after it; and gives an error's status, not the
  server's answer.
- **The transports.** A running STDIO server's scopes follow
  `access.allowed_scopes` at each call. A Drupal AI function call kept from
  before the site closed an operation does not run. Through MCP Server an
  error while a tool ran keeps the write count and writes a failed audit
  line (only errors before the run give the count back). A server
  profile's permission callback is asked as the account the calls run as.
  The HTTP session folder is named by a keyed hash and private to the web
  server's account. A key's use is noted at most once a minute.
- **The tool discovery** lists only the tools the session may call, as the
  tool list does. A link target outside the web root is not probed.

## [1.0.0-beta43] - 2026-12-05

### Security

- **The migration export shows only what the user may see.** Its query
  is access-checked, and on a site without node access modules that
  leaves unpublished content in: Drupal decides it by each item's own
  view access, which the export never asked. A user who may only read
  published content exported other people's unpublished pages with
  `mcp_migration_export_json` and `mcp_migration_export_csv`, and in
  names mode the titles of unpublished pages they referenced. Items and
  fields the user may not see are left out now, and `not_shown` counts
  the items.
- **The tools that change site settings ask Drupal's own permission:**
  the theme tools "administer themes"; the cache and cron tools
  "administer site configuration"; the sitemap tools "administer sitemap
  settings"; `mcp_config_export` "import configuration", as it
  overwrites the sync directory ("export configuration" is only a
  download), and `mcp_config_changes` and `mcp_config_diff` "synchronize
  configuration", as core's synchronize page;
  `mcp_recipes_apply` "administer modules", as a recipe can install
  modules, and `mcp_recipes_create` "administer site configuration";
  `mcp_templates_apply` the create access of each kind it makes, and
  "administer node fields" for the fields of its content types; the
  Search API index writes the index's own access ("administer
  search_api"); `mcp_ultimate_cron_logs` "administer ultimate cron", as
  Ultimate Cron's logs page, which also keeps a job's last run out of the
  job list and a job's details for anyone else.
- **A migration asks what its user may do with content.** An import
  needs the user's create access for the type ("create article
  content"), update access for each item it would update (what an
  earlier run made, by anyone, and an item matched by uuid, as an export
  imported back), and the access to set each field it sets (the
  published status needs "administer nodes", as on the node form). Its
  undo needs the delete access of each item it would delete. Nothing is
  imported or undone when one is refused.
- **An undo asks Drupal for each change it puts back:** delete for what
  the call made; create for what it deleted, and the access to set each
  field it comes back with (its owner, status, dates); update for what it
  changed, with the access to set each field that changes back, and
  "revert revision" for a node going back to a revision; for a plain
  setting the permission of its own page ("administer themes" for the
  theme settings, "administer modules" for the module list, "administer
  site configuration" for the rest). A deleted field comes back for
  "administer node fields": it has no create access of its own. Undoing one's own
  call deleted what the call made whoever may delete it. This holds for
  an undo from the tool calls page too.
- **Check this:** as in 1.0.0-beta42, a role with a tool permission and
  without Drupal's own loses these tools; give it Drupal's permission if
  it should keep them. A person who undoes calls from the tool calls page
  needs edit access to what the undo puts back.

## [1.0.0-beta42] - 2026-12-03

### Security

- **`mcp_get_webform_submissions` leaves out the elements the user may not
  view.** Webform hides an element marked private from anyone who may not
  view every submission, and an element can be shown to some roles only.
  The tool gave every element of each submission it listed, so a user who
  may read their own submissions read the private staff note on them
  too. The data now holds what Webform would show that user. Which
  submissions are listed was right before: Webform's access holds there.
- **The webform tools ask Drupal whether the user may make the change.**
  `mcp_delete_webform_submission`, `mcp_delete_webform`,
  `mcp_update_webform` and `mcp_create_webform` checked the connection's
  scope and nothing of the webform or submission: a user who may only
  read their own submissions deleted another person's, and could delete,
  change or make a webform. They now hold to Drupal's access, as the
  content tools do on a site with `access.entity_access` (on for new
  sites since 1.0.0-beta23; a site that updated from before keeps the old
  way until it is ticked).

- **Every tool that writes a menu, redirect, view, image style, block,
  role, field, content type, vocabulary, term, paragraph type, Pathauto
  pattern, media type, Layout Builder display or Ultimate Cron job asks
  Drupal's own permission.** They asked the connection's scope and the
  tool permission ("mcp_tools use menus") only, so a role with the tool
  permission changed things it may not touch on the site. Where the tools
  follow entity access (`access.entity_access`), each write now asks what
  Drupal asks: "administer menu", "administer redirects", "administer
  views", "administer image styles", "administer blocks", "administer
  permissions", "administer node fields", "administer node display" or
  "form display", "administer content types", "administer taxonomy" or
  "create terms in" a vocabulary, "administer paragraphs types",
  "administer pathauto", "administer media types", "configure any
  layout", "administer ultimate cron" and "run cron jobs". **Check this:**
  a role that has the tool permission without Drupal's own loses these
  tools; give it Drupal's permission if it should keep them. The tools
  that change settings rather than an entity (themes, the sitemap's
  settings, cache, cron, config, site templates) are next.
- **Three more of Drupal's own rules, from a review of the above.**
  Webform elements given as properties are Webform's source: they need
  "edit webform source", and a Twig template "edit webform twig", as
  Webform's source editor does (taking an element away stays an
  update). `mcp_pathauto_generate` needs "bulk update aliases" or
  "administer pathauto", as Pathauto's bulk form. A menu link goes only
  where the user may link: "link to any page", or access to the page, as
  core's link field asks. A refused delete no longer tells the caller
  how many items or users it would have touched.

### Changed

- **Drupal 12: `mcp_tools_ai` needs no lenient step any more.**
  `field_validation`, a dependency of Drupal AI, allows Drupal 12 since
  3.0.1. The README and the project page no longer tell you to add it to
  `drupal-lenient`'s list. A new Drupal 12 site built with the README's
  steps, with Drupal AI 1.6.0-beta1, `field_validation` 3.0.1 and only
  Tool API on the lenient list, enables `mcp_tools_ai` and offers its
  function calls. Tool API still needs the lenient step and the patch.

### Fixed

- **A link by a page's path alias counts as a use of the page.** An
  editor pastes the address they see, and that is the alias
  (`/about-us`, not `/node/5`). The deletes of 1.0.0-beta40 did not look
  for it, so a page linked only that way was deleted with "nothing points
  at it". The page's current aliases are looked for now, at most five, as
  its path is: in text, with a language in front or a query after, and
  in link fields. A longer alias (`/about-us-team`), a page under it
  (`/blog/post-x` for `/blog`), a path that only ends in it
  (`/about/team` for `/team`) and another site's page with the same
  alias are no hit. Only the site's own languages count as a prefix in
  front of a path or an alias.
- **`mcp_paragraphs_delete_field` says what goes with the field,** as the
  other config deletes do since 1.0.0-beta41. A view of a paragraph field
  depends on the field's storage, and Drupal deletes it with the
  storage's last field. The answer has `also_deleted` and `changed`, and
  the question before the delete names them. The other deletes that have
  none (a placed block, a Pathauto pattern) take no other config with
  them.
- **`mcp_search_api_search` no longer says there are more results after
  the last one.** `has_more` was counted on the results shown, so a
  result the user may not see (an unpublished page, say) made it say
  "more" on the last page, and a client that follows it asked again for
  nothing. It is counted on what the search returned. `total` is a number
  from the service too: the database backend gave it as text. Found by a
  test on a real index (a database server, pages, a user who reads).
- **`mcp_ultimate_cron_logs` reads a job's log through Ultimate Cron.**
  It read the database logger's table, so a job set to Ultimate Cron's
  cache logger had run and the answer said it had no runs. It asks the
  job's own logger now, and `limit` is held to the 1 to 500 the tool
  says.

## [1.0.0-beta41] - 2026-12-02

### Fixed

- **A role a site template makes has its permissions.** The roles were
  made before the content types, so a permission of a type the template
  itself makes ("create article content") was not there yet: the blog
  template's Author role came without its content permissions, and the
  note said a module was missing. Roles are made after the types now.
- **The documentation template makes its table of contents.** Its view
  asked for a "tree" style, which Views does not have, so the view was
  never made and every apply of the template ended in part.
- **A tool that deletes config says what other config goes with it.**
  Config that depends on what is deleted is deleted too, or changed, and
  Drupal's own delete forms list it before a person says yes. The tools
  said "deleted successfully": a view's placed block went with the view,
  a menu's block with the menu, and a view that lists a content type was
  deleted with the content type. Now the answer of `mcp_delete_view`,
  `mcp_menus_delete_menu`, `mcp_structure_delete_content_type`,
  `mcp_structure_delete_field`, `mcp_structure_delete_role`,
  `mcp_delete_media_type`, `mcp_image_styles_delete`,
  `mcp_paragraphs_delete_type` and `mcp_delete_webform` has
  `also_deleted` and `changed`, and the question before the delete names
  both. A type's
  own fields and displays are not listed: they are what deleting it means.
  A view of a field is named too where the field is the last of its
  storage: the view goes with the storage.
- **Two tools ask a person first where they did not.** `mcp_theme_disable`
  where the theme has placed blocks, and `mcp_scheduler_publish` for a
  page that is live. With `confirm_destructive_tools` on, a client that
  cannot ask is refused for these calls.
- **`mcp_sitemap_update_settings` refuses a value of the wrong kind.**
  The global settings went into Simple Sitemap's config as they came: a
  word where a number is read, any text as the address every link of the
  sitemap starts with. They are held as Simple Sitemap's own form holds
  them, all before any is saved.
- **A clone is unpublished in every language.** `mcp_entity_clone_clone`
  and the clone with references made the clone unpublished in the page's
  first language only: the clone of a page with a translation was live
  in the other language, under the same title.
- **`mcp_scheduler_publish` says when it takes a live page off the
  site.** Scheduler unpublishes content that gets a date to be published
  on. The tool said "scheduled for publication" of a published page, and
  the page was gone until its date. The answer has `unpublished_now` and
  says so, and a person is asked first. A date to unpublish on that is
  not after the date to publish on is refused, as Scheduler's own form
  refuses it.
- **`mcp_cron_run_queue`: one item that fails no longer holds up the
  queue.** A failed item was put back at once and given out again as the
  next item: the run tried it ten times, did none of the items behind
  it, and said that every item failed. It is put back when the run is
  over. An item the worker asks to requeue counts toward the limit, so
  it is not tried again and again until the time is up.
- **`mcp_theme_disable` says which blocks go with the theme.** The blocks
  placed in a theme are deleted when it is uninstalled. The answer has
  `also_deleted` and `config_changed`, and the question before the
  uninstall names them.
- **`mcp_image_styles_delete` asks Drupal what uses the style.** It looked
  in the displays itself, so a responsive image style made of the style
  was deleted with it with no word, and it failed on a site without the
  Field module. Without `force` a style that config depends on is refused,
  with the names.
- **A content type that could not get all its fields is not kept.** A
  field type the site lacks stopped the type's fields; the type stayed
  half made, and a second apply skipped it as there, so the missing fields
  never came. A type made in the call is taken back now, and a second
  apply makes it whole.

## [1.0.0-beta40] - 2026-12-02

### Changed

- **The tools that delete content say what the delete leaves behind.**
  Drupal deletes a page that other pages point at and says nothing: the
  id stays in their fields, and they show nothing there, or a link to
  nowhere. It also deletes things with the page that nobody named.
  `mcp_delete_content`, `mcp_jsonapi_delete_entity` and `mcp_delete_media`
  now answer with `used_by` and `used_by_count` (what pointed at it) and
  `goes_with_it` (what Drupal deleted with it), and the question a person
  is asked before the delete names both.
- **What counts as pointing at it:** every field that names its type as
  what it points at, a link field, a link in formatted text by the path
  Drupal gives it (`/node/5`, also with a language in front) or by its
  UUID, an embed, and the site's front page. A comment on another page
  that links to it is found too. Not looked for: a link by a path alias
  (an alias changes), a link with the site's address in front, and a
  field of Dynamic Entity Reference.
- **What goes with it** is what Drupal deletes, asked the way Drupal asks:
  the menu links to it (also one by its alias), its path aliases, its
  comments, a comment's replies, the terms a term leaves with no parent,
  and the Redirect module's redirects to it. Where the Trash module keeps
  the content, the delete is a move to the trash and nothing goes with it:
  the answer then says nothing went.
- **The rules of the media delete hold** (1.0.0-beta38): drafts count and
  are marked, a paragraph or a block of a layout is its page, content the
  user may not see is counted and not listed, and a user who may not
  delete is told nothing. For the JSON:API delete that is its own rule:
  writing on, a type it takes, and Drupal's yes to the delete. At most 500
  rows of a field are asked and 200 pieces of content looked at, and the
  count then says "at least". A title is cut to 80 characters.
- **The question is limited:** 30 a minute and client
  (`rate_limits.where_used.max_per_minute`). It is asked before the
  delete's own limit is counted. Past the limit the question is the plain
  one. The delete that follows a question does not search again.
- **`mcp_batch_delete_content` gives a count for each page,**
  `used_by_count`: how many reference fields of other content point at
  it, from one count for all the pages. Links in text and drafts are not
  looked for in a batch, and the answer always says so.
- **What it costs,** measured on a test site with 10,000 pages of five
  long text fields and three revisions each (SQLite): 222 ms for a page
  nothing points at, 378 ms for one that 49 pages point at, and 1 ms for
  the counts of a batch of 50.

## [1.0.0-beta39] - 2026-12-02

### Changed

- **Drupal 10 is no longer supported.** MCP Tools needs Drupal 11 or 12.
  Drupal 10's own support ended on 2026-12-09. A site on Drupal 10 stays
  on 1.0.0-beta38: Composer does not offer it this release. Nothing
  changes for a site on Drupal 11 or 12. PHP 8.3 is still the oldest PHP
  allowed, and is still tested, on Drupal 11.
- **`mcp_delete_media` finds more of what uses an item.** Every field that
  points at media is asked, of whatever field type (a field of Entity
  Reference Revisions was not). A media item in a block of a page's layout
  (Layout Builder) is reported as the page, not as the block.

## [1.0.0-beta38] - 2026-12-02

### Changed

- **Deleting a media item says where the item is used.** Drupal deletes an
  item that pages use and says nothing, and the pages then show nothing in
  its place. `mcp_delete_media` now counts the content that points at the
  item (reference fields, link fields) or embeds it in formatted text. The
  question before the delete names that content to the person who is
  asked, and the answer has it as `used_by` and `used_by_count`. Content
  the user may not see is counted and not listed. A use only in a revision
  newer than what is live (a draft that waits) counts too, and is marked
  as a draft. A paragraph counts as its page, while the page holds it. At
  most 500 pieces of content are looked at: past that the count says "at
  least". A user who may not delete the item is told nothing by the
  question.
- **`mcp_generate_alt_text` makes a revision,** by the user of the call,
  every time: what the item was before can be read and put back. It wrote
  into the revision that was there. Where the result is a draft (the item
  had one waiting, or the user may only make drafts), the answer says that
  it is not live.
- **`mcp_generate_alt_text` takes `langcode`.** On a translated site each
  language has its own alt text, and the tool reached only the source
  language's. Where the image field is not translated there is one alt
  text for every language, and a `langcode` is refused.

### Fixed

- **A file made by `mcp_upload_file` or `mcp_fetch_remote_image` belongs to
  the user of the call.** It belonged to nobody (uid 0). On a private file,
  the owner is who may see it before something uses it.

## [1.0.0-beta37] - 2026-12-01

### Security

- **A refused call leaves an audit line**, named `refused_call`, with the
  tool, its provider, the reason and the values, secrets redacted. It is a
  warning (a notice when a person had confirmed the call). The reasons:
  `access`, `limit`, `confirmation`, `staged` and `unavailable` for what
  the site's rules refuse before the call, `declined` when the client's
  user said no to the question, and `tool_access` for what Tool API
  denies: the permission a tool declares, or the tool's own access check.
  MCP Tools' own tools hold the scopes, read-only mode and config-only
  mode in that check, so `tool_access` is the line of a session that tries
  what it may not. A refusal left no line before.
  - The lines are bounded: a value over 500 characters is cut to its start
    and its size, and one client gets 60 refusal lines a minute, then one
    line that says the rest of the minute is left out.
  - Not every "no" is such a line. A call with bad input is a mistake and
    leaves none. A tool that ran and answered with a refusal of its own
    (config-only mode for a change that takes content with it, a read
    limit) leaves none. Behind `mcp_tools_policy` in front of MCP Server,
    the rules' own refusals have their line; a denial inside MCP Server's
    bridge (`tool_access`) has one only once Tool API has its call events
    (next entry).
- **The audit log hears of tool calls that never came through MCP Tools,**
  once Tool API has its call events (Tool API issue #3583131, not in a
  release yet; nothing changes until then). A write or trigger tool that
  an ECA model, an agent or `drush tool:run` ran leaves a line with the
  caller's name (`invoker`), and so does a call Tool API denied.

### Fixed

- **On a site with Workspaces and a workflow, an edit in Live builds on
  the draft that waits in Live.** Since 1.0.0-beta33 the tools took the
  published version there, so that what a workspace stages is never taken,
  and the edit buried the waiting draft. What a workspace stages is still
  left alone.
- **A content type or media type with items in the trash is not deleted**
  (the Trash module). The count of its items did not see the trash, and
  the type was deleted from under what a person could still restore. With
  `force`, a content type's nodes go to the trash, as every delete does on
  such a site, and the type stays: a person empties the trash first.

- **`mcp_recipes_applied` answers with a list,** as its output schema
  says. Once a recipe had been applied it sent an object, and the JS and
  Python SDKs refused the answer.

## [1.0.0-beta36] - 2026-12-01

### Security

- **Config-only mode refuses every recipe while content is not allowed.**
  A recipe can bring content, itself or in a recipe it includes, and its
  config actions can change any setting, this mode among them. Nothing is
  applied. It needed the admin scope.
- **Config-only mode holds for content a config change takes with it:** a
  content type deleted with force, a field with values, a comment field
  (Drupal deletes its comments on every type), a role that users have, a
  menu with links, a webform with submissions or a purge setting, custom
  layouts switched off, and an undo that deletes config made since. Drafts
  and items in the trash count. With no such content the change runs as
  before.
- **Rate limits count per API key or OAuth client,** from any address.
  They counted per address and key. A refund gives back only a count of
  its own window.
- **The audit log** redacts a few more secret names (`pwd`,
  `authorization`, `bearer`, `dsn`, `creds`), the Key module's
  `key_value`, and a password in an address, as the config diff does now
  too. A line with deeply nested arguments, or a number JSON cannot hold,
  keeps its details, and so do the arguments in the question before a
  destructive call.
- **Messages of other modules' tools** reach MCP clients as plain text, not
  HTML-escaped.

### Fixed

- **`mcp_tools_analyze_watchdog` with mode `errors` failed on every call**
  when a log entry held an object, such as a `TranslatableMarkup` some
  modules log as a placeholder value
  ([#3613071](https://git.drupalcode.org/project/mcp_tools/-/work_items/3613071),
  reported by gooney0). The message now keeps the object's text, and
  anything it still cannot read falls back to the raw message.
- **The observability log showed the theme tool's `updated_keys` as
  `[REDACTED]`.** They are the names of the settings changed, not
  secrets.

### Changed

- **`mcp_tools_metatag` can be enabled on Drupal 12** with Metatag 2.2.8,
  the first Metatag release that allows it. Its tests pass on Drupal
  12.0.0-rc1, and the README no longer lists it as waiting.

## [1.0.0-beta35] - 2026-11-29

### Fixed

- **The translate README named a page that is not there**
  (`/admin/config/services/mcp-tools/api-keys`). Keys are made at
  `/admin/config/services/mcp-tools/remote` ("Make a key") or with drush;
  the remote README and the client guide say so too.

### Changed

- **`mcp_menus_add_menu_link` says where a link landed,** at the top level
  or under its parent, and how to nest the next link under it. A model
  asked to nest links often left `parent` out, and every link landed at
  the top level. With gpt-oss:20b on two nested menu tasks: 16 more
  passes and 1 fewer over 64 runs, no change on 9 other tasks.
- **`drush mcp:server-info` says which other modules' tools a profile
  offers** (`other_modules` in its JSON): those ticked, every module while
  none was chosen, or none.
- **The README says plainly that MCP Tools' own server is the way on
  Drupal 12,** and that `mcp_tools_policy` is a third-party integration
  for sites where MCP Server takes the connections.
- **The README says how to tick no module with drush, and how to go back
  to every module.** drush 13 fails on `'[]'` with `--input-format=yaml`.

## [1.0.0-beta34] - 2026-11-28

### Added

- **Choose which other modules' tools are offered.** "Expose all Tool
  API tools" offered every module's tools at once, and a module enabled
  later was offered without a word. The MCP Tools settings page lists
  each module that has tools, with how many. The HTTP endpoint, server
  profiles, `--all-tools` on STDIO and the Drupal AI function calls offer
  the ticked ones. A site that never saved the choice keeps every
  module's, as before. A module that is uninstalled leaves the list. Only
  modules inside MCP Tools' own folder count as ours: another project's
  module named `mcp_tools_something` is one of the other modules now.
- **Make an API key on the HTTP endpoint's page.** Keys were made with
  drush only. Under "Make a key" at
  `/admin/config/services/mcp-tools/remote`: a label, the scopes the site
  allows, and when it ends. The key is shown once, with the Claude Code
  command and an `.mcp.json` entry to copy, and is kept only hashed (not
  in the form cache, not in the session). Each key in the list has a
  Revoke button. Making a key there needs "Administer permissions" too: a
  key runs tools as the execution user, which can be uid 1. A label in use
  is refused, so a page sent twice makes no second key.

### Changed

- **The README starts with "Pick your path":** which modules to enable
  for a server with tools, for MCP Server 2.x with `mcp_tools_policy`,
  for Drupal AI, or for your own code.
- **The tests run clean on PHPUnit 12 (Drupal 12).** Core's PHPUnit
  config on Drupal 12 fails a run on a PHPUnit notice, and ours gave one
  for each mock that no test checks. Those are stubs now; no assertion
  changed.
- **Plain words for client ID metadata documents:** a hosted AI app that
  no admin added first. The OAuth README says it is not yet tried with a
  real hosted app.

## [1.0.0-beta33] - 2026-11-28

### Security

- **An author who may only make drafts could publish an edit through
  the tools.** With a workflow, an edit of published content keeps its
  state, and keeping "published" is a transition the author may not use.
  Content Moderation says so when the content is validated, but the
  tools' check before a save left out what the unchanged content fails
  too, and it fails the same way. The edit went live with no review
  (`mcp_update_content`, `mcp_content_edit_text`, the batch update, the
  translation update). Now an edit becomes a draft where the user may
  not keep the state, as on Drupal's own form, and the answer says it
  waits; a save in a tool call that keeps a state the user may not use
  is refused. This was in earlier releases too. No report of use is
  known.
- **The revision tools showed content a user may not see.** Drupal
  gives "view all revisions" on the permission alone, and shows a
  revision's content only to a user who may see it. The list gave every
  revision's title and the compare gave field text on the permission
  alone: a user with "view article revisions" read the drafts of an
  unpublished page of someone else. The list now leaves out the titles
  of revisions the user may not see, and the compare needs "view
  revision" on both. No report of use is known.
- **A page on another port of the site's host passed the Origin check.**
  With no Origin list set, the HTTP endpoint took an Origin as this site
  when its host matched, whatever its port, and a browser sends a site's
  cookies to every port of it. The port counts now; the scheme does not,
  so a site behind a TLS proxy Drupal is not told of keeps working. The
  same check guards MCP Server's endpoint with `mcp_tools_policy`. No
  report of use is known.
- **The JSON:API tools let a caller say who made a revision, and when.**
  `revision_user` and `revision_created` could be given as fields, so a
  revision of a term, a media item or a block was credited to another
  user and dated back (a node keeps them from everyone). The audit log
  still named the real user. They are refused now: the site sets them.
  No report of use is known.
- **The translate tools read and translated content a translator may
  not see.** They asked for the translate permission only. A translator
  read the text of an unpublished page of someone else, and could make a
  published translation of it. To read an item for translating, or to
  make a translation of it, the translator now has to be able to see it,
  as on Drupal's own translation pages. No report of use is known.
- **The remote file tools refused fewer inner addresses than they
  should.** The check knew the private and loopback blocks. It did not
  know the shared address space 100.64.0.0/10, where one cloud keeps its
  metadata service (100.100.100.200), nor the benchmarking, documentation
  and multicast blocks. A fetch to such an address was made; its answer
  was saved only if it was an image or a file of an allowed type. All of
  RFC 6890's special blocks are refused now.
  No report of use is known.

### Changed

- **Ready for what Drupal 11.5 deprecates and Drupal 13 removes.** The
  hooks are classes (`src/Hook`), with `#[LegacyHook]` functions for
  Drupal 10: code in a .module file is deprecated from 11.5. The security
  update check asks the update manager where it can (update_get_available()
  and update_calculate_project_data() go in 13). Every browser test runs
  in its own process, which Drupal 12 requires. Drupal13ReadyTest holds
  the first and the last. Found in the Drupal 12.0.0-rc1 trial.
- **Simple OAuth 6.1.5:** the OAuth login reads the token's client through
  getClient(), as getConsumer() is deprecated there.

- **Shorter search results.** Each match gives the tool's first sentence
  and the sentences that name its inputs or other tools; the structured
  content and `mcp_tools_get_tool_info` keep the whole description. With
  gpt-oss:20b, 13 to 18% fewer prompt tokens on our 12 plain tasks, the
  same tasks done; on 12 harder tasks within the runs' own spread.

### Fixed

- **An undo of a call that published a draft left it published.** The
  journal named the draft as what came before, and the undo made a new
  draft of it, so what the call published stayed live, and the undo said
  "Undone". Now what was live before is live again, and the draft waits
  again on top of it. This came in with beta33's undo of drafts; it was
  never released.
- **Another module's tools that pass entities could not be used through
  the server.** Tool Belt's tools give an entity from call to call. With
  `--all-tools` the server told a client to "pass an ID or a handle
  token" for such an input, and took neither ("This input must be an
  entity"); an entity that a tool returned came back as its PHP class
  name. About a third of Tool Belt's tools were out of reach. An entity
  now goes out as Tool API's handle, with a line on what it stands for,
  and a handle given back is the entity again. An ID or a handle nobody
  gave is refused with the way on; an empty optional one is not given.
  Seen with Tool Belt 1.0.0-alpha7 behind the server, before and after;
  tool_layout_builder 1.0.0-beta5 works through it too.
- **A null for an optional input was refused.** Clients written in
  typed languages send every field of a call, with null for the ones
  left out, and models do it too. The server answered "limit: The data
  (null) must match the type: integer". A null for an optional input now
  means it was not given, as in Tool API's own schema. A null for a
  required input is still refused.
- **An import run again wrote past a draft that waited.** A second run
  of an import updates what the first run made. Where an editor's draft
  waited on such an item, the update of what is live was public at once
  and the draft was left behind it. That row is now left as it is, with
  the reason and the way on (publish the draft or take it back, or change
  the draft); the other rows run. A plan (`dry_run`) says the same.
- **Drupal 11.5: a body is not built on the deprecated summary type.**
  11.5 moved `text_with_summary` to a core module of that name and left
  a deprecated copy in the text module, which Drupal 12 removes. A new
  content type's body, or a field asked for with a summary, was built on
  that copy where the new module is not enabled: no schema for its
  settings, and no field type after the move to 12. There it is a long
  formatted text now, as on Drupal 12, and the answer says so. Found in a
  first run of the whole suite on 11.5.0-beta1. On Drupal 12 the type is
  a contrib module, `drupal/text_with_summary`: with it enabled, a field
  asked for with a summary gets it (tested on 12.0.0-rc1).
- **The scheduler tools refuse moderated content.** There the workflow's
  state decides the status, so a date from Scheduler does nothing by
  itself, and the tools' save made a new live revision over a draft that
  waits. The answer names `mcp_moderation_set_state`.
- **Undo takes back the one change, on a draft and in one language.**
  For an edit of a draft that waits, the undo was refused ("changed
  since"); for an edit of one language it put back the source language,
  which had not changed; a deleted item came back with one language. It
  now puts back the version the change was made on, in its language, and
  a deleted item comes back with every language it had. A change saved
  without a new revision (a term, a paragraph, a menu link) is undone in
  the language it was made in, and a language version the call added is
  taken away again.
- **`openWorldHint` says what is known.** Every tool was announced as
  working on the site alone. `mcp_fetch_remote_image` fetches from
  outside and says so; a tool of another module gets no hint, since
  nothing is known of it.
- **A change made by a tool says who made it and when.** Most tools
  made a new revision without the acting user and the time, so the
  revision history showed the author and the date of the revision before.
  One rule now stamps every new revision a tool call saves; what a caller
  sets itself, and every save outside a tool call, is left alone.
- **A long STDIO session no longer lives at the time it started.** Drupal
  dates what is made and changed, and tells what has expired, by the
  request time, and the server kept the one it started with: an hour in,
  a new account was an hour old and an update was dated before the
  content it changed. Nodes, media and terms had been given the clock one
  service at a time. Each call now starts with the request time of now.
- **`mcp_jsonapi_update_entity` keeps revisions and waiting drafts.** It
  saved into what is live with no new revision: a change left no history
  where the content type asks for one (Drupal's own JSON:API makes one),
  and on moderated content with a waiting draft the change was public at
  once. It now makes the revision the type asks for, stamped with the
  user and the time, and edits the draft that waits.
- **`mcp_batch_update_content` goes to the draft that waits.** On
  moderated content with a waiting draft it edited what is live: the
  change was public at once and the draft was left behind. The single
  update was fixed for this in beta27; the batch was not. Each such item
  is marked `draft`, and the answer says how to publish.
- **Metatags can be set on an entity type without revisions, such as a
  user.** The tool asked every content entity for a new revision and
  failed with "does not support revisions", since the first release.
- **A new layout section says what goes in it.** `mcp_layout_add_section`
  gives its `regions` and says a field is a block too, with one of the
  type's own (`field_block:node:<type>:<field>`). Two models made a
  two-column section, put a block in it, and never the field they were
  asked for.
- **A new menu says how to show it.** `mcp_menus_create_menu` gives
  `block_plugin_id` (`system_menu_block:<id>`), and placing the block of
  a menu not made yet says to make the menu first. A model that tried the
  block too early took it that custom menus have none.
- **A view's block can be placed with what the answer says.**
  `mcp_create_view`, `mcp_create_content_list_view` and
  `mcp_add_view_display` give `block_plugin_id`; a model guessed
  `view:...`. `mcp_place_block` names the block meant when an id is off
  by its first part or lacks its display (`views_block:newest_recipes`). `mcp_create_view` takes `content_type` (a model that
  took it made a list of every type) and the entity type as its base
  table (`node` was refused); an unknown content type is refused.
- **A field of cardinality 0 is refused** in `mcp_structure_add_field`
  and `mcp_structure_scaffold_content_type` (before the type is made). It
  took no value, and the first content was refused with "exactly 0
  elements". The answer says 1 or more, or -1 for no limit.
- **A menu link with `parent: 0` is refused.** 0 was taken as no parent:
  the link went to the top and the answer said nothing.
- **A view sort such as `created:DESC` or `title asc` is taken** as the
  sort it names; the refusal of an unknown sort names all of them.
- **The README's table of submodules gave five wrong counts.** The docs
  check reads that table now.
- **A waiting draft on a site with more languages is edited, not lost.**
  An update with `language` edited what is live, so visitors saw the
  change and the waiting draft was buried (a model gave "en" with its
  edit). The tools also took the newest revision of all languages, which
  can hold another language's draft: publishing or editing one language
  could put another's draft live. Each language now has its own newest
  version, and an edit is made as Drupal's own form makes it
  (`createRevision()`). Status in a translation update on moderated
  content is refused, as it is without a language.
- **An edit of a waiting draft was refused on any content type that can
  be translated:** "the content_moderation_state does not pass Drupal's
  validation". The check before a save no longer validates Content
  Moderation's own record; the state is checked on the content.
- **A dry run of an import needs no yes.** The imports say they are
  destructive, so with "Strong calls need a confirmation" on (the
  default) a dry run was refused where nobody can be asked, and a client
  that can ask asked about a preview. A dry run writes nothing; the
  import itself still needs a yes. A tool says so with the new
  `DryRunInterface`.
- **A new translation of moderated content waits as a draft.**
  `mcp_translate_content` made it in the state of its source, so with the
  source published it went live at once, past the review the workflow is
  for. It waits now, and the answer says how to publish it.
- **A referenced clone is not live.** `mcp_entity_clone_with_refs` saved
  the clones of referenced content with their source's status, so a
  published page went live a second time under the same title. They are
  unpublished now, as the clone itself.
- **Webform's own check before a save.** `mcp_update_webform` and
  `mcp_create_webform` checked only that an element has a type. They now
  run Webform's elements validator, as its source editor does: names,
  nesting, properties, and no element removed from a webform that has
  results (their data would no longer show). The answer names Webform's
  ways on.
- **An alias pattern for a bundle that is not there is refused.**
  `mcp_pathauto_create` and `mcp_pathauto_update` saved it, and it
  matched nothing. The answer names the bundles there are.
- **The clone tool says a clone is unpublished.** Its status text said
  "unless the source was not"; a clone is always saved unpublished.
- **Content by state on a big site.** `mcp_moderation_get_content_by_state`
  put every id in the state into one query, past the database's limit
  with tens of thousands of items (SQLite about 32,000 values). It goes
  in parts now, counted whole, listed in id order.
- **A write in a workspace says where it went.** With staging on (or a
  person working in a core workspace), a write answered with the tool's
  own words, which read as live, and `mcp_update_content` named the
  staged title as the live one and pointed to moderation. Each write
  there now says which workspace holds it and that a person publishes it
  from there.
- **Ready for Drupal AI 1.6 and 2.0.** The function calls give Drupal AI
  its data type converter manager, which it warns about from 1.2.0 and
  requires in 2.0.0. The bridge tests pass on Drupal AI 1.5.3 and
  1.6.0-beta1 (Drupal 11), and on Drupal 12.0.0-rc1 with 1.6.0-beta1,
  whose `field_validation` dependency needs the lenient plugin there too.
- **The settings forms keep their services when Drupal caches them.**
  The AI, JSON:API and remote settings forms held their services in
  private readonly properties, which Drupal's serialization cannot put
  back: a cached form (an AJAX button, a rebuild) had none. They are
  protected now, as in core's forms.
- **Each value of a list of formatted text gets a format the user may
  use.** One value was moved to such a format; a list kept the formats it
  was given (Drupal then refused the save) and plain strings in it got
  none.
- **The batch tools say when a workflow decides the status.** On
  moderated content, `mcp_batch_publish`, and `status` in
  `mcp_batch_update_content` and `mcp_batch_create_content`, were refused
  as a permission ("no argument changes that"), or, with entity access
  off, set and put back by Content Moderation while the answer said
  published. The item is refused now with the reason and the way on,
  `mcp_moderation_set_state`, as the content tools do.
- **A new alias pattern is answered as Pathauto stored it.**
  `mcp_pathauto_create` gave the pattern as sent; Pathauto trims it and
  puts a slash in front.
- **The two setup tools do what they are given, or say what they
  cannot.** `mcp_structure_setup_taxonomy` left out a parent that is not
  among its terms, and a term or a parent that failed, and said success.
  A parent it does not know is refused before anything is made; a failure
  is in the answer. `mcp_structure_scaffold_content_type` dropped a field
  key it does not take (`settings`, `default_value`, a typo): refused now,
  before anything is made, with the keys it takes.
- **The config tools say what the site uses.** `mcp_tools_get_config_status`
  answered "no changes", with success, when the comparison with the sync
  directory failed: it fails now, with the reason. `mcp_tools_get_config`
  gave the stored values without a word when settings.php (or a module)
  sets another value: it names those keys in `overridden` now. Their
  values are not given, as settings.php often holds secrets.
- **A field name that is there already keeps its type.** One field name
  is one storage per entity type, and the storage holds the type.
  `mcp_structure_add_field` asked for another type, or a reference to
  another kind of thing, on a second bundle added the field with the old
  type and said nothing. It is refused now, with the type there is. A
  reference given no target points where its storage points (it was set
  for content).
- **A type deleted with force takes its content, or is refused.**
  `mcp_structure_delete_content_type` with `force` deleted the type alone
  and said its content was deleted: the nodes stayed, of a type that was
  gone. Now it deletes the content first, up to 200 items a call, each
  one only with the user's delete access and counted against the write
  limits; the type goes when none is left. `mcp_paragraphs_delete_type`
  refuses a type that paragraphs use, with `force` too, as the form of
  Paragraphs does: its paragraphs sit inside content.
- **The permissions lists read "Array" for the text format permissions,**
  with a PHP warning, on any site with text formats: core describes them
  with a render array. `mcp_tools_get_permissions` and
  `mcp_structure_get_role_permissions` give the words now.
- **An API key sent as `Authorization: Bearer` works on a site with Simple
  OAuth.** Simple OAuth took every Bearer request and refused our key as a
  broken OAuth token (a 401), so the HTTP endpoint failed on any site with
  it, as sites with MCP Server's OAuth or Agent Access have. The
  `X-MCP-Api-Key` header was not affected.
- A content list's block shows the number of items it was given
  (`block_items`). It showed the page's 10.
- `items_per_page: 0` shows all items, as the view tools say. A 0 was
  taken as "not given", so the list showed 10.
- A content list asked for as a block only no longer also gets a page at
  `/<id>`. With neither a path nor a block, it still gets that page.
- The Layout Builder tools say to turn Layout Builder on with
  `mcp_layout_enable` when it is off, instead of "Display for node.page not
  found". A content type that is not there gets the list of those that are.
- A field block asked for by a wrong id, such as `field_code` or
  `field_block:page:field_code`, gets the id it needs:
  `field_block:node:page:field_code`.
- Removing a placed block, a layout section or a layout block counts
  against the delete limit, as other deletes do since beta31. It counted as
  a plain write.
- Content listed by moderation state says which languages are in that
  state, and shows that translation's title. A French draft under an English
  page that is live was listed with the English title and no word of the
  language.
- Uninstalling MCP Tools removes the list of accounts a connection made
  and the rate limit counters. They stayed in the database.

### Added

- **A hosted AI app can connect without an admin adding it first
  (experimental, off by default):** `mcp_tools_oauth` takes a client by
  its client ID metadata document, the way MCP 2026-07-28 names in place
  of dynamic client registration. Simple OAuth has neither, so every client was made by
  hand. The site names the hosts it takes documents from and the scopes
  such a client may ask for; with neither, nothing is taken. The fetch
  goes only to a public address, follows no redirect and reads 5
  kilobytes at most; only public clients with PKCE and https or localhost
  redirect addresses are taken; the consent page shows where the client
  is from and where the login goes. The module's README says what turning
  it on opens. Needs Simple OAuth 6.
- **Language versions of terms, menu links and media:**
  `mcp_translate_get_entity` and `mcp_translate_entity`. The translate
  tools knew nodes; a site in two languages has its terms and its menu in
  two languages too. One language at a time, by field name; a new version
  starts from the source; Drupal's translate permissions decide, and a
  field the user may not edit is not set; on moderated content a new
  version waits.
- **The text in configuration, in another language:**
  `mcp_translate_get_config` and `mcp_translate_config`. The site name, a
  menu's title, the label of a content type or a field are configuration,
  and no tool reached their translations. Only what the configuration's
  schema calls text can be set; the configuration itself does not change;
  an empty text takes a translation back. Needs the core module
  Configuration Translation and its permission, as Drupal's own pages.
  245 tools.
- **More tools take `language`:** `mcp_content_edit_text` changes a part
  of one language's text; the two metatag tools read and set one
  language's tags (tags of a field that is not translatable are the same
  in every language, and the tool says so); `mcp_get_translatable_content`
  names a draft of the source that waits.
- **A tool that says it cannot work here is not offered.** Tool API lets
  a tool of any module say that what it needs is missing, such as an API
  key (`checkRequirements()`). Such a tool is left off the tool list, and
  a call by name is refused with the tool's own reason.
- **`mcp_update_view`:** change a view that is there: the content type
  it lists, its sort, how many items a page shows, its page path, its
  label. A view could be made but not changed, so a list with the wrong
  filter could only be deleted (which asks a person) and made again.
- **`mcp_list_available_blocks` takes `query` and `theme`:** only the
  blocks a word finds, and the theme's regions to place them in. It took
  no inputs, and models that gave one ran out of turns.
- **`mcp_structure_set_field_widget`:** how a field is edited on the
  form: its widget (a select list, checkboxes), the widget settings, its
  place, or hidden from the form. The display tool set how a field is
  shown; the form had no tool. A required field with no default value
  cannot be hidden, as the form could not be saved.
- **`mcp_batch_publish` takes `language`,** as single publish does: the
  French versions of many items in one call. An item with no such
  version is named with the languages it has.
- **Recent content says each item's language** on a site with more than
  one: `language` and `translations` (the other languages it has). A
  French page and an English page with a French version looked the same.
- **`mcp_moderation_set_state` takes `language`.** Moderation is per
  translation; the tool moved the source only, so a waiting translation
  could not be published with it.
- **Put content types under a workflow** (editor lead 8, its safe part):
  `mcp_moderation_set_workflow_types` adds or removes content types of a
  content moderation workflow. It asks first, needs the admin scope, and
  refuses a type in another workflow, or taking a type out while its
  content waits in a draft. Text formats and editor toolbars stay with a
  person: a wrong format lets scripts into text. 239 tools.
- **A review queue** (editor lead 6): `mcp_moderation_review_queue` lists
  what waits for a person in the moderation workflows, every state that
  is not published and not a default revision, oldest first, with the
  moves out of it and the roles that may make each. 238 tools.
- **Revisions** (editor lead 5): `mcp_content_list_revisions`,
  `mcp_content_compare_revisions` and `mcp_content_restore_revision`. Undo
  covers what a tool call did; an earlier version made by a person had no
  way back. Restoring makes a new revision from the old one, under
  Drupal's revision permissions; on moderated content it waits as a
  draft. Content in more than one language: each tool takes `language`,
  the list holds the revisions that changed that language, and a restore
  puts that one language back (a revision that did not change it is
  refused, with the language it did change). 237 tools.
- **Media and links in text, as the editor puts them** (editor lead 4).
  `mcp_content_embed_markup` gives the markup of a media embed or a link
  to content, for an item that is there and the user may see, and says
  whether a text format shows a media embed. A save now names an embed or
  a `/node/N` or `/media/N` link that leads nowhere. 234 tools.
- **`mcp_content_edit_text`: change part of a text.** To fix one sentence a
  model sent the whole body back, and a long one came back cut short or
  changed elsewhere. The tool finds words and replaces them (once, or
  every place with `all`), or adds text at the end or the start, and saves
  as `mcp_update_content` does: access, drafts, the text warnings, a new
  revision. 233 tools.
- **MCP Server's endpoint checks the Origin** (with `mcp_tools_policy`):
  a request a browser on another site sends is refused, as MCP Tools'
  own endpoint refuses it and the MCP specification asks. MCP Server took
  one with a valid session cookie. Other sites are allowed through MCP
  Tools' `allowed_origins`.
- **An OAuth token works only for the clients a site names.** Simple
  OAuth does not bind a token to the server it is for (RFC 8707), so a
  token another app of the site got would work on the endpoint too. The
  OAuth settings form lists the site's clients; none is named by default.
- **Tool API's AI connector keeps this site's rules.** With
  `tool_ai_connector` on, its function calls ran every tool past the write
  limits, the audit line, staging and the operations opened to Drupal AI.
  With `mcp_tools_ai` on, they run through ours, under the same names.
- **A patch for a Drupal AI crash** (`docs/patches`, steps in the
  `mcp_tools_ai` README): when a model calls a function the agent does not
  have, Drupal AI 1.5 and 1.6 end the whole run; patched, it skips that
  call.
- **The text warning names Markdown and images a reader will not see.**
  Text that reads as Markdown in a format that shows it as typed, and an
  image "Restrict images to this site" replaces with an error mark (not a
  file of the site), are said in the answer of every tool that writes
  formatted text, with the way on. The images are found by running the
  format's own filter.
- **A settings form for the OAuth scope map** at
  `/admin/config/services/mcp-tools/oauth`: it lists the site's Simple
  OAuth scopes for write and for admin. It was config only.
- **`mcp_update_user` sets the account's own fields,** such as a phone or a
  bio field, by name. Base fields (name, password and the rest) stay out of
  reach; field access is checked; mail, status and roles keep their checks.
- **New submodule MCP Tools - OAuth (experimental): a login per Drupal
  user** for the HTTP endpoint, on Simple OAuth. A call with a token runs
  as the token's user, with that user's permissions as the token's scopes
  allow; our write and admin scopes only through scopes the site names. A
  401 says where to log in (RFC 9728 and RFC 8414 documents). API keys work
  as before.
- **Drupal 12.** The module and its submodules allow Drupal 12. Tool API
  1.0.0-beta12 does not yet: the README has the steps, with two Composer
  plugins and a patch of Tool API we made from its own Drupal 12 merge
  request (`docs/patches/tool-1.0.0-beta12-drupal-12.patch`). Tested on
  Drupal 12.0.0-beta2: a site built with those steps, our server over
  STDIO and HTTP with the official JavaScript and Python clients, and the
  unit and kernel tests. Not yet: every tool, and other modules, on 12.
- **New submodule MCP Tools - Workspaces (experimental):** AI tool calls
  write into a core Workspace the site names, so a person looks at the
  content before it goes live and publishes or discards it in Drupal's
  Workspaces screens. Config cannot be staged, so MCP Tools' config tools
  are refused while staging. A named workspace that is gone stops the calls.
- **Three Drupal AI function calls reach every tool:** find, describe and
  run, as an MCP client in gateway mode does. A run keeps the rules of one
  tool's function call, and only the operations the site opened to Drupal
  AI. With gpt-oss:20b an agent with these three did 60 of 72 tasks, one
  with the function calls of seven modules 71 of 72: use them when the
  tasks need tools beyond a list that fits.
- **`mcp_structure_set_field_display`** sets how a field is shown: its
  formatter, its label (above, inline, hidden), its place in the order, or
  hidden, and the formatter's own settings (such as the image style). The
  answer gives the formatter's summary and the order. With Layout Builder on
  it refuses and points to the layout tools.
- **`mcp_structure_update_term`** renames a term, moves it under another
  term (by id or name) or to the top, and changes its description or
  weight. A move under the term itself or one of its children is refused.
- **The batch, JSON:API, translation and import tools say what a text
  format does not let through,** as the content tools do since beta32. A
  batch names each item, a translation each paragraph, an import each row.

## [1.0.0-beta32] - 2026-11-24

### Security

From a second review of the access code. No report of use is known.

- A connection no longer makes an account with more permissions than its
  own user has, also with "administer permissions". Nor does it give such
  a role to an account it made or whose address it changed, or fill a role
  that account has. Accounts made before this version are not tracked.
- A connection gives no permission its user lacks to a role its user has,
  or to "authenticated". This held for trusted-role permissions only.
- The e-mail address of an account with permissions the connection's user
  lacks is not changed.
- A blocked user 1 is not activated.
- Config-only mode blocks the JSON:API and metatag write tools, the
  taxonomy setup tool, and an undo of content. A tool category on no list
  counts as content, so a tool of your own may need `MCP_WRITE_KIND`.
- The remote settings form takes user 1 only with its box ticked, and does
  not tick it by itself.
- Tool messages are escaped on web pages. MCP clients get them as before.
  PHP code that reads them as text calls `McpToolsToolBase::plainMessage()`.
- The audit log redacts the same secrets as tool events, in JSON text too.
- Calls at the same time no longer get past a rate limit together.

### Added

- **Creating or updating content says what its text format does not let
  through,** such as a table or a heading in Basic HTML, and when a format
  the user may not use was replaced. The text is stored as before.

## [1.0.0-beta31] - 2026-11-24

### Security

From a review of the access code. No report of use is known.

- The question before a strong call is about the values that will run, and
  a flag set by the model does not take its place. No answer is a no.
- With no default scope set, a connection gets read, not every scope the
  site allows. Check `access.default_scopes` if you had left it empty.
- A blocked execution user stops the HTTP endpoint.
- Noting the use of an API key no longer writes back a key that was
  revoked in the meantime.
- Each API key has sessions of its own. Sessions open at the update end.
- Remote setup does not take an account that is there already, unless it
  has the role.
- A role with permissions the connection's own user lacks is given to
  another account only with Drupal's "administer permissions". If your
  execution user assigns such roles, give it that permission.
- Structure and role changes count against the structure limit, and every
  delete against the delete or the structure limit.
- Secrets in lists, maps and JSON text are redacted in tool events and in
  the question.

### Fixed

- **A long failure text with a long run without spaces keeps its start and
  its end.** The cut backed up to the nearest space and dropped the run.
- **An import without a key names the columns the rows have,** up to 20,
  names only, and says a column can be added.
- **`mcp_structure_add_field` refuses a bundle that is not there and names
  the ones there are.** Its check never fired, and the answer was Drupal's
  own "Missing bundle entity". Given `node_type`, it says to use `node`.

## [1.0.0-beta30] - 2026-11-24

### Changed

- **A refusal names the way on.** A tool with no inputs, given one, says
  it takes none and to call it with `{}`. An unknown field on a content
  type names the fields the type has. `mcp_configure_block` with nothing
  to change lists its options.
- **`mcp_list_webforms` takes `search` and `limit`.** A model asking for
  fewer was refused 7 times in 96 task passes of a webform set. `total`
  stays all webforms; `matching` comes with a search.
- **`mcp_update_webform` says how to change one field:** `set_elements`
  changes the fields you send and keeps the others. On a set of webform
  tasks it cut the tokens a model writes by 16 in 100.
- **An unknown permission names the ones it may mean,** by name or by
  title: "use contextual links" is answered with "Did you mean: access
  contextual links?". A metatag `group` of `all` means no filter.
- **A long failure text is cut in its middle for the model:** over 1,500
  characters, the text keeps its start and its end (where the way on is)
  and says how much was cut. The structured content keeps the whole text.
  A node of a type that is gone gave 4,153 characters (every typed data
  plugin id).
- **`mcp_list_webforms` refuses a `limit` below 1.** It gave every webform.

### Documentation

- The README says which mode to choose, from 304 test tasks: no mode did
  more tasks, gateway is the cheapest, `--grow` takes fewer turns for a
  few more tokens.
- `docs/ARCHITECTURE.md` had the submodule counts wrong (38, 32 with
  tools, 202 tools); they are 39, 33 and 205.
- The webform README says `set_elements` changes single fields; it told a
  model to read every element first.
- `CONTRIBUTING.md` says only declared outputs reach the client, and that
  an error should say how to go on.

## [1.0.0-beta29] - 2026-11-24

### Added

- **A tool list that grows with the session** (gateway mode, off by
  default): `drush mcp-tools:serve --gateway --grow`, or `grow_tools` in a
  server profile. A session starts with the three gateway tools and five
  core ones; a tool joins its list when the model reads it with get info,
  always at the end of the list, and the client is told
  (`tools/list_changed`). A client that does not listen
  works as in gateway mode.
- **The five core tools are marked to load up front** (`_meta`
  `anthropic/alwaysLoad`) in the full list, for clients that load the rest
  on demand, as Claude Code does.

### Changed

- **Fewer tokens in what a model reads.** Sizes on a site with 87 modules:
  - `mcp_tools_get_permissions`: titles without markup, a title only when
    it says more than the name, a description only when there is one,
    `restrict_access` only when set: 43,302 to 31,713 characters. New
    inputs `search` and `provider` give a slice (`article`: 1,181). An
    unknown module is refused with the ones there are.
  - `mcp_metatag_list_tags`: each tag once (it was in `by_group` and in
    `all_tags`); `by_group` names its tags by id: 19,166 to 7,417. New
    input `group`; an unknown group is refused.
  - `mcp_config_mcp_changes`: each change once, with an ISO time; 9,242 to
    6,638. `by_operation` names the config of each operation.
  - `mcp_jsonapi_discover_types`: no `null` bundle labels or `false`
    flags: 8,598 to 5,826.
  - `mcp_tools_list_available`: no label beside each id: 42,000 to 36,943.
  - Gateway search (`mcp_tools_discover_tools`): its text is one line a
    tool, in words, 37 to 55% shorter on five queries. Get info's text is
    the name, what it does and the input schema. The structured content of
    both is as before.
  - Every answer's text gives the message once, then the data as compact
    JSON. An input error gives its problem once.
  - On our 12 test tasks in gateway mode (`gpt-oss:20b`, 4 seeds,
    2026-11-24): 1,827 tokens a call against 2,326.
- **The gateway search says the list is not all there is:** its
  description gives the site's count of tools, and says to look before
  saying a tool is missing. In grow mode a model that saw eight tools told
  a user there was none to make a content type.

- **Blocks use the region list of Drupal 11.4,** where it exists.
  `system_region_list()` is deprecated in 11.4 and removed in 13; on
  Drupal 10 and 11 before 11.4 the tools use it as before.

### Fixed

- `mcp_tools_list_available` put 229 of 230 tools in "other" (each
  tool's category is a protected constant its sibling class could not
  read), so a category found nothing.
- `mcp_tools_get_permissions` said each permission has an `id`; the key
  is `name`.
- **The batch tools refuse a field the type does not have.**
  `mcp_batch_create_content` passed it to Drupal, which ignores names it
  does not know, and `mcp_batch_update_content` skipped it: both said
  success with nothing set. The item is now refused with the type's
  fields, as `mcp_create_content` does, and the other items go on.
  `tags` still finds `field_tags`.
- **`mcp_menus_update_menu_link` moves and hides a link, and refuses a
  key it does not read.** It read five keys and ignored the rest, so
  `{"parent": ...}` or `{"enabled": false}` changed nothing and it said
  the link was updated. It now takes `parent` (a plugin id or id, or
  empty for the top) and `enabled`, and refuses any other key.
- **The sitemap tools refuse a key they do not read.**
  `mcp_sitemap_set_entity` dropped a misspelled key and set the rest, and
  `mcp_sitemap_update_settings` ignored any key but `global`, `enabled`
  and `label`, and unknown keys under `global`. Each said success.
- **`mcp_image_styles_add_effect` refuses a setting the effect does not
  have.** It stored what it was given: a scale with `widht` had no width,
  did nothing, and the tool said it was added. The error names the
  effect's settings.
- **An unknown choice is refused, not taken as the default.**
  `mcp_tools_analyze_watchdog` gave its summary for a mode it does not
  have and named the mode asked for, so `"error"` read as the errors.
  `mcp_tools_get_recent_content` sorted by `changed` for any `sort`.
  The exports took any `references` but `names` as `ids`, which mean
  nothing on another site.
- **A total counts all that match, not the ones shown.**
  `mcp_tools_search_content`, `mcp_tools_get_terms` and
  `mcp_tools_find_orphaned_files` gave as their total the items a limit
  let through: 5 of 12 matches read as "total": 5, so a model took the
  first page for all there was.
  The watchdog's error and recent lists now give `total` beside
  `total_returned`.
- **Output texts name the keys the answer has.** Six named keys that
  were not there: `filemime` and `filesize` for `mime` and `size` (files,
  orphaned files), `total_items` and the like for `total`, `indexed` and
  `remaining` (Search API status), `installed_version` for
  `current_version` (security updates), `item_count` for `items` (queues),
  `free_space` for `size` (file system status). Eighteen more, found by a
  new check in our test sweep: among them `nid` for `id` (search, recent
  content), `mail` for `email` (users), `vid` for `id` (vocabularies),
  `parent` for `parent_ids` (terms), and the revision, cron log, theme
  and metatag lists. The keys are as they were.
- **`mcp_image_styles_create` gives back the new style's `id` and
  `label`.** It declared `success` and `message` only, so the id never
  reached the model, which then had to guess it for
  `mcp_image_styles_add_effect`.
- **The cache and cron status tools say what they found.**
  `mcp_cache_get_status` and `mcp_cron_get_status` wrapped their answer
  twice, so every output (bins, last run, overdue) was empty and they said
  success.
- **A password made up for a new user is not given back.**
  `mcp_create_user` returned it, and only chance kept it from the client.
  A model's answer goes into transcripts and logs; the answer now says a
  password was set and how the person sets their own.
- **A tool that says what it found in its data is heard.** A service
  that put its message in `data.message` was answered with "Success.":
  "the entity has no metatag field" read as no tags. It is now the
  answer's message (metatag, config changes, config diff, import status,
  orphaned files).
- **Four outputs a model uses next reach it:** the scheduler's
  `pagination` (with `has_more`), the new content's `url`, a webform's
  `submission_count`, and the moderation `workflow_id`. The services
  returned them; the tools did not declare them, so they were dropped.
- **What a tool returns, it declares.** Keys tools returned and did not
  declare never reached the client. Facts a model uses are declared now,
  among them the count of content deleted with a type, whether the content
  is published after a moderation change, the field type a field was made
  with, the cron interval and run times, whether an index is done, a view's
  page path, and the paging of searches. Echoes of what was sent (`type`,
  `bundle`, `index_id`) and "done at" times are out of the answers.
- **The structure create tools give the admin link,** as the get tools
  do: `admin_path` for a new content type, role or vocabulary, and
  `add_content_path` for a content type.
- **`mcp_structure_create_term` takes a parent by name,** as the tools
  that make several terms do. Its input was an integer, so
  `"parent": "Food"` was refused by the input check. An id given as a
  number still works.

- **The server's opening text named thirteen areas,** and a model took
  them for all there are: asked about redirects, it answered that there
  is no tool for them, with no call. The areas are now examples, the text
  names some that modules add, and it says to look before saying there is
  no tool.
- **Paths came with a backslash** in the JSON a model reads (`\/about`),
  and a model copied it into its calls. Tool results, errors and the
  gateway's lists now write slashes and accented letters as they are.
- **`mcp_create_content` and `mcp_batch_create_content` name the
  import,** for many rows or a list to import again.
- **`mcp_structure_create_term` says where the term went:** under its
  parent, or at the top level when no parent was given.
- **A site template applied in part says why.** `mcp_templates_apply`
  answered "Tool execution failed." and nothing else when one component
  could not be made: the reasons were in its data, which a failed tool
  does not pass on. The error now names what was made and each one that
  was not, with why.
- **One way from a model's field value to a stored one.** The content,
  batch and import tools each had their own copy, and they drifted. The
  import turned a CSV `"false"` or `"no"` into TRUE and `"abc"` into 0,
  and saved them. Only the import took a link given as `/about`. Now all
  three share one: a link may be a path, `"false"` and `"no"` are FALSE,
  numbers given as text are numbers, and a value with no plain meaning
  is left as given, so Drupal's validation refuses it and says why.
- **The batch tool fills a paragraphs field,** with each paragraph given
  inline, as the content tool does. It made the node and left the
  paragraphs out.
- **A field a paragraph does not have is refused.** In a paragraph given
  inline, a field its type does not have was dropped, and the call said
  success. It is now refused with the fields that type has; `body` finds
  `field_body`, as it does on the node.
- **An empty object is an object.** `"updates": {}` was refused with "The
  data (array) must match the type: object", and a model then sent
  `[{}]`. The tool now gets it and says that nothing was given to change.

## [1.0.0-beta27] - 2026-11-23

### Security

- **The tools follow Drupal's field access, not only its entity access.**
  Where tools follow entity access (new sites), a content or batch tool
  that creates, updates or publishes a node checks each field it sets.
  On a node, the owner, the published status, the dates, promote and
  sticky are for "administer nodes", as on Drupal's node form. Before, a
  writer could create content owned by user 1, give their node to
  someone else, or publish without that permission. Sites that updated
  from before 1.0.0-beta23 keep the old behavior until they turn
  `access.entity_access` on.

### Changed

- **One field type table for both field tools.** `mcp_paragraphs_add_field`
  had its own copy: it did not take `timestamp`, took a type whose module
  is off (Drupal then failed), and its text named 6 types and "etc.".
  It now takes the same types as `mcp_structure_add_field`, refuses one
  whose module is off with the ones the site has, and names them all.

- **Each submodule owns its permission.** The base module defined the
  permission of every category, so the permissions page listed all 36,
  also for submodules that are off, and uninstalling a submodule left its
  permission on the roles. Now each submodule defines its own
  (`mcp_tools use metatag` in MCP Tools - Metatag, and so on), and the
  base module the six its own tools use. `drush updb` takes from roles the
  permissions of submodules that are off and saves each role, so an
  uninstall revokes the submodule's permission from then on.

- **One group on the Extend page.** The base module and its submodules
  were under "AI", "MCP" and "MCP Tools"; all are under "MCP Tools" now,
  each named "MCP Tools - X". Machine names are as they were.

- **The export is the mirror of the import.** `mcp_migration_export_json`
  and `mcp_migration_export_csv` take `entity_type` (node, taxonomy_term,
  redirect) and give the rows the import of that type reads back. With
  `references: "names"`, tags and a term's parent go by name, so an export
  from one site imports into another, a term tree included.

### Removed

- Six category permissions that let nothing through: `mcp_tools use
  site_tools`, `content_tools`, `config_tools`, `user_tools`,
  `structure_tools` (older names of five categories, which no code
  checked) and `workflows` (no tool used it). `drush updb` takes them from
  the roles. The remote setup no longer grants them.

### Deprecated

- **`mcp_structure_list_content_types`**, to be removed in a later
  release. `mcp_tools_list_content_types` gives the same, with each type's
  fields, and now its `content_count` too, counted with access checked
  (the structure tool counted all content, also what the user may not
  see). One tool for one question.

- **`mcp_migration_validate`**, to be removed in a later release. Use
  `mcp_migration_import_json` (or `_csv`) with `dry_run`: it runs the
  checks the import itself runs (the key, references by id or name, a
  term's parent), so it cannot drift from the import, and writes nothing.
  The tool says so in its description and in its answer.

### Added

- **A field that holds paragraphs.** The `paragraphs` field type in
  `mcp_structure_add_field`, `mcp_structure_scaffold_content_type` and
  `mcp_paragraphs_add_field`: paragraphs on a content type, or inside a
  paragraph type. No tool could add one before, so a model could make
  paragraph types but not use them. It is an entity reference revisions
  field with the Paragraphs widget, holds many by default, and
  `target_bundles` names the paragraph types. Offered when Paragraphs is
  on.

- **MCP Tools - Undo** (`mcp_tools_undo`, new): undo what one tool call
  changed. While it is on, each call's changes are kept:
  content made, changed or deleted, and config. `mcp_undo_call` puts them
  back, newest first: what the call made is deleted, what it changed gets
  the revision before as a new revision (or its values), what it deleted
  is made again, and config gets its data back. When anything was changed
  again since, the undo is refused and nothing is undone. It asks first.
  `mcp_undo_recent` lists the recent calls.
  - Each call is an **MCP tool call** record (an entity), kept 30 days by
    default (`keep_days`) and removed on cron.
  - **Reports > MCP tool calls** shows people what the AI changed, with
    an Undo button on each call. Permissions: "See what MCP tool calls
    changed" and "Undo MCP tool calls". The records have Views data.

### Fixed

- **A redirect's new destination broke it.** `mcp_redirect_update` stored
  `internal:/internal:/node/2` and answered success: the redirect led
  nowhere after the first change of its destination. It now stores it as
  the create and import tools do.
- **A menu link's parent could only be guessed.** A wrong parent is
  refused with "give the plugin_id or the id", and
  `mcp_tools_get_menu_tree` showed neither. Each link in the tree now has
  `plugin_id` and `id`.
- **An edit of a waiting draft says it is the draft.** The answer of
  `mcp_update_content` gave the draft's title only, so a model that had
  found the live title "corrected" it back. It now says `draft`, gives
  `live_title`, and says the draft's changes are its own.
- **The import's key follows the column mapping.** With a `field_mapping`
  that renames the key column, the key given as the CSV has it failed
  every row, and the call answered success with nothing made. Both names
  work now, and a key no row has is refused with the columns there are.
- **The term tools take a parent by name.** `mcp_structure_create_terms`
  and `mcp_batch_create_terms` took an id only: given a name, the first
  answered "Tool execution failed." and nothing else, the second stored a
  parent that was no term. A parent may now be a term's id or name, also
  of a term made earlier in the same call, and a term that is not made
  is named in the error with why.

- **An import run again makes again what was deleted by hand.** Migrate's
  record still said the row was imported, so a rerun skipped it and
  answered success with nothing made.
- **New content on a moderated type says why a status is refused.**
  `mcp_create_content` with `status` on a type under a moderation workflow
  answers `MODERATED` and points to `mcp_moderation_set_state`, as an
  update does. The workflow's state decides the status.
- **The CSV export keeps every value of a reference field,** joined by
  `|`. It kept the first one only.
- **A yes/no or a whole number is taken only when its meaning is plain.**
  Before the input check, a boolean input turned anything it did not
  know ("garbage", `2`, `"1.0"`) into FALSE, and an integer input cut
  `"1.9"` to 1 and read `"1e3"` as 1000. The call then went on with a
  value nobody sent. Now only plain values are cast (`true`, `"1"`,
  `"no"`, `"5"`, `5.0`), and anything else is refused by the input
  check as it was sent.

## [1.0.0-beta25] - 2026-11-23

### Changed

- **The import runs on Drupal's Migrate API, and needs a key.**
  `mcp_migration_import_json` and `mcp_migration_import_csv` take `key`,
  required: a column whose value names a row for good, such as an id
  from the source, or `uuid`. An import with the same content type and
  key is one migration (migrate_plus), so a second run updates what the
  first made instead of making copies, and `drush migrate:import
  <import_id>` (migrate_tools) runs it too. mcp_tools_migration now
  requires migrate_plus.
  **Updating a site that has MCP Tools - Migration on:** Composer does
  not bring migrate_plus. Run `composer require drupal/migrate_plus`
  before `drush updb`, and the update turns on migrate and migrate_plus.
  Without it the site works, the exports and field tools work, and the
  import says what to run.
  - `dry_run` says for each row whether it would be created or updated,
    and writes nothing.
  - 100 rows run a call; the answer has `remaining` and `done`. Up to
    1000 rows an import.
  - Every node is checked by Drupal's validation before it is saved.
  - Reference fields take ids or names, several with `|`. A name that
    matches nothing refuses its row.
  - `mcp_migration_import_status` reads the import's own record (made,
    failed, why), for one `import_id` or for all.
  - `mcp_migration_rollback` (new, asks first) deletes what one import
    made. Nodes it only updated are kept.
  - The exports take `offset`, go in id order, and give `uuid`,
    `total` and `next_offset`, so an export imports back as updates.
- **Terms and redirects go through the same import** (`entity_type`
  `taxonomy_term` or `redirect`). Terms are keyed by name and redirects
  by source when no key is given. A term's `parent` may name another row,
  in any order, so a whole tree goes in one call. A term or redirect that
  was there and not made by the import is left as it is and listed under
  `existing`. A redirect to nowhere is made and said under `warnings`.
  `mcp_batch_create_terms` and `mcp_redirect_import` stay for sites
  without migrate_plus.

### Fixed

These all answered success:

- A CSV value with a quoted comma lost its row.
- A row with too few or too many columns was dropped without a word.
- A column the content type does not have was dropped. It is refused
  now, with the fields there are.
- The same import twice made everything twice.
- A tag given by name was stored as 0, and `1|2` as 1 only.
- The export stopped at 100 and could not go further.
- `mcp_redirect_import` ran any number of redirects in one request. Use
  the import for long lists; it runs 100 a call.
- **A tool does not change a layout someone is editing.** Layout Builder
  keeps an editor's unsaved changes, and their save writes the whole
  layout back, so a section or block a tool added in between was lost.
  The layout tools now refuse with `LAYOUT_BEING_EDITED` until the editor
  saves or discards.
- **A name where an id goes is said as such everywhere.** JSON:API writes,
  and every save Drupal's validation checks in a tool call, answer "give
  its id, not its name". On PostgreSQL they answered with a database
  error.

### Removed

- `BatchService::createMultipleRedirects`, which no tool called. Many
  redirects at once are `mcp_redirect_import`, which also checks that
  each destination leads somewhere.

## [1.0.0-beta24] - 2026-11-23

### Security

- **Clone with references takes real field names, counts every clone,
  and is all or nothing.** A field name that is not a reference field was
  skipped, so the clone shared the original's references while the answer
  said success. It is refused now with the fields there are. Each clone
  counts against the write limits, and a failure halfway undoes the
  clones made so far.
- **A template counts every part it makes against the limits.**
  `mcp_templates_apply` made dozens of content types, fields, roles and
  views as one write. Each part counts now. A queue run still counts as
  one: its items are the site's own queued jobs.
- **Translation writes follow Drupal's translation access.** Where tools
  follow entity access, creating or updating a translation also needs
  Drupal's "create content translations" or "update content
  translations", as its translation forms do. The tools asked only for a
  translate permission.
- **Two calls at once cannot both get under the write limit.** The
  limiter read and wrote its counters in two steps. The check and the
  count run under one lock per client now; a call that cannot get it is
  refused as busy, not let through uncounted.

### Fixed
- **Every entity a tool saves passes Drupal's validation.** The tools
  saved without it, so a user's email "nope", an image effect with no
  width, or a title longer than its field was stored, and the call said
  success. Now, during a tool call, each entity is checked before it is
  saved: its fields, its references, its config schema. Only what the
  save adds is refused, so a value that was wrong before does not stop
  an unrelated change, and saves outside a tool call are not touched.
  The answer names the field and what is wrong.
- **The sitemap is generated when the tool says so.**
  `mcp_sitemap_regenerate` started Simple Sitemap's form batch, which
  nothing ran: it said "regeneration started" and no sitemap changed. It
  now generates in Simple Sitemap's backend mode, for a few seconds a
  call, and answers with `remaining` and `done`. `continue: true` goes
  on where the last call stopped. A generation that cannot get its lock
  is refused, not skipped.
- **Alias generation reaches every entity.** `mcp_pathauto_generate`
  took the first 500 entities in no order on every call, so on a bigger
  site the rest never got an alias. It now goes in id order, 50 a call,
  and answers with `next_after`, `remaining` and `done`: give `after`
  to the next call. Each alias counts against the write limits.
- **Search indexing does a bounded part and says when nothing
  happened.** `mcp_search_api_index` took any limit (100000 ran the
  whole index in one request), and answered "Indexed 0 items" with
  success when another run held the index or the backend failed. A call
  does at most 200 now, a server that is not available is refused, and
  a call that indexed nothing while items wait is a failure that says
  where to look.
- **A queue is run as Drupal's cron runs it.** `mcp_cron_run_queue`
  counted a worker's "requeue" or "delay" as a failure, went on after a
  worker suspended the queue, left an item claimed for an hour after a
  PHP error, ran as the tool user, and answered success with
  "Processed 0" when every item failed. It now handles a queue the way
  core's cron does, as the anonymous user, for at most 200 items and 20
  seconds a call, and a run in which every item failed is a failure with
  the workers' errors.
- **The cron interval goes where Drupal reads it.**
  `mcp_cron_update_settings` wrote `system.cron:threshold.autorun`, a
  Drupal 7 key that nothing reads (and that has no schema), and said
  "updated". `mcp_cron_get_status` read it. Both use Automated Cron's
  interval now. Without Automated Cron the update is refused, and says
  that cron then runs only from outside.
- **The cron status says the real interval under Drush.** Drush sets
  Automated Cron's interval to 0 in its own requests, so over the STDIO
  server `mcp_cron_status` said cron never runs by itself. It reads the
  stored interval, the one web requests run cron by.
- **A hidden block label is hidden.** `label_display: "hidden"` was
  stored as is, and Drupal shows any value that is not empty. Hidden is
  `'0'` now; another value is refused.
- **A menu link's parent must be there, in the same menu.** Drupal put
  a link with an unknown parent at the top, and one with a parent in
  another menu into that menu, while the answer named the menu asked
  for. Both are refused, and a parent can be given by its link id.
- **Clearing an entity's cache clears its own tags,** and is refused for
  an entity that does not exist (it said "cleared"). A config entity
  gets its real tag, such as `config:user.role.editor`.
- **Turning custom layouts off asks first.** `mcp_layout_allow_custom`
  with `allow: false` deletes every custom layout of the bundle for good
  (Drupal drops their field), and did not ask. When there are custom
  layouts, it now asks like a destructive tool, and says how many.
- **Webform status and settings are webform's own.** Any status but
  exactly "open" closed the form, "Open" too. Now open, closed or
  scheduled, and anything else is refused. A setting webform does not
  have was stored and did nothing; it is refused with the settings meant
  most likely.
- **"No security issues" is not said when Drupal could not look.**
  `mcp_tools_check_security_updates` left out the projects Drupal could
  not check, so a site whose update data could not be fetched read as
  having no security issues, and a fetch that failed outright was a
  success with the error inside. The answer now has `complete`,
  `not_checked` and `last_checked`, and a fetch that failed is a
  failure.
- **Unused fields on vocabularies are found.**
  `mcp_analysis_find_unused_fields` filtered terms on `type` (their
  bundle key is `vid`): the query failed, the field was skipped, and the
  answer was "All configured fields are in use". Each entity type's own
  bundle key is used now, and a field that could not be checked is
  listed, not skipped.
- **The SEO check reads Metatag 2.** It read the meta tags with
  `unserialize()`, and Metatag 2 stores JSON, so every node was
  "missing a meta description". It asks Metatag's own manager now,
  defaults included.
- **An Ultimate Cron job that failed is not "executed successfully".**
  Ultimate Cron catches what a job throws, logs it and answers FALSE,
  as it does when it cannot get the job's lock. `mcp_ultimate_cron_run`
  ignored the answer. It fails now, with the job's last log message.
- **Theme settings go to an installed theme, and fit its schema.**
  `mcp_theme_update_settings` saved settings for a theme that was not
  installed, which made its config ahead of time and then stopped the
  theme from being installed. And it stored any key and any value. It
  refuses an uninstalled theme now, and settings the theme's config
  schema does not take.
- **A draft waiting over published content is what the tools work on.**
  The moderation, content, metatag and media alt-text tools loaded the
  published revision. With a newer draft waiting, `published` answered
  "already published" and left the draft, and an edit was saved on top
  of the published text, burying the draft. They load the newest
  revision now, as Drupal's "Latest version" tab does. On moderated
  content, `mcp_publish_content` and a `status` given to
  `mcp_update_content` are refused with the moderation tool to use:
  Content Moderation reset the status, and the tool said "published".
- **A recipe's inputs are used.** `mcp_recipes_apply` never collected
  them, so Drupal had none and every `${name}` placeholder was stored as
  written. It takes `inputs` now (by name; one not given gets its
  default), and refuses a name the recipe has no input for.
- **A recipe that installs a theme is valid.** `mcp_recipes_validate`
  checked every `install` entry as a module, so core's own
  `core_recommended_front_end_theme` failed ("Required module olivero is
  not available") and `mcp_recipes_apply` refused it. Themes count now,
  and validation also runs Drupal's own checks
  (`Recipe::createFromDirectory()`), the ones applying would run.
- **Config export writes what `drush config:export` writes.**
  `mcp_config_export` copied the raw active storage: the site's
  `config_exclude_modules` (and config_split, config_ignore) were not
  applied, and translations were never written. It exports through
  Drupal's export storage now, every collection.
- **A view Views refuses is not saved.** `mcp_create_view` and
  `mcp_add_view_display` saved what Views itself calls broken: a page
  display with no path, a feed with a style it cannot use. Views' own
  check runs before the save now, and its words are the answer.
- **A field block in a layout knows which entity it shows.**
  `mcp_layout_add_block` saved only the block's id, so a field block had
  no context mapping and a page of that bundle could not render it. It
  saves the block as Layout Builder's own form does now. A section added
  past the end answers with the position it really got.
- **A media type is made the way Drupal's form makes it.** The template
  tool made a media type with no source field, so nobody could add media
  of it, and the media tool skipped the form and view displays, so the
  add form had no file widget. Both use one builder now: the type, its
  source field, and the displays the source prepares, undone again when
  a step fails.
- **A template role gets its permissions in one save.** It was saved
  first, and a permission the site lacks then failed the second save:
  an empty role, which a second apply skipped. The role is made with the
  permissions the site has, and the answer names those it has not.
- **A paragraph field a translation does not have is refused.**
  `mcp_update_content` with `language` and `paragraphs` skipped a field
  the paragraph does not have, counted it as updated and said success.
  Such fields are refused now, before anything is saved.
- **A term's parent must be a term of the same vocabulary.**
  `mcp_structure_create_term` stored any parent id: a term whose parent
  is not there dropped out of the vocabulary's tree and overview.
- **Sitemap entity settings keep what was not given, in every variant.**
  `mcp_sitemap_set_entity` filled in defaults for what it was not given
  (setting `changefreq` alone turned indexing back on and reset the
  priority), wrote only the first sitemap variant, and "updated" a bundle
  that does not exist or a type Simple Sitemap does not index. Now only
  the given settings change, in every variant, and the others are
  refused.
- **An image effect is added with a weight.** `mcp_image_styles_add_effect`
  gave the effect none, which Drupal's validation refuses, so with every
  save checked nothing was saved. It gets the next weight after the
  effects there are, as Drupal's form does, and its id is no longer stored
  in its settings.
- **Content types and vocabularies without a description are saved
  with none,** not with an empty text, which Drupal's schema refuses.
- **Text is saved in a format the user may use.** The tools picked
  `basic_html` whenever the site had it, also for a user who may not
  use it, and Drupal refuses that. Such a user gets the fallback format.

## [1.0.0-beta23] - 2026-11-22

### Security

- **The remote image fetch checks every address it is sent to, and
  cleans an SVG whatever the server calls it.** `mcp_remote_fetch_image`
  checked that the first address was not internal, then followed up to
  three redirects without a check: a public server could send the fetch
  on to 127.0.0.1 or a cloud metadata address, and what came back was
  saved as a file. Each redirect is checked now, and the first request
  goes to the address that was checked. An SVG was cleaned only when the
  server sent it as `image/svg+xml`: sent as `image/png`, it was saved
  with its scripts. The file's content now decides how it is cleaned
  and what extension it gets.
- **A tool may do to an entity what its user may do in Drupal.** The
  content, media, scheduler, metatag, clone, moderation, user and batch
  tools checked the connection's scope and the tool's permission, not
  the entity: an editor who may edit only their own articles edited
  anyone's through a tool. Now Drupal's own access check decides, as on
  the site's forms. **A new site has it on. A site that updates keeps
  what it had** until someone ticks "Tools follow Drupal entity access"
  on the settings form: give the tool user the Drupal permissions it
  needs first. `drush mcp-tools:remote-setup` now grants the content and
  media permissions for the categories it sets up.
- **No secrets where a read session or a log can see them.**
  `mcp_config_get_diff` returned secrets raw (get_config redacted them),
  `mcp_cron_get_status` returned the cron key, the tool log put full
  arguments and results in the logger context (syslog and monolog keep
  them), and the watchdog tool returned backtraces with absolute paths.
- **New views are not open to everyone.** `mcp_create_view` saved a view
  with no access rule: a page of users was a public list of user names.
  A template's views listed unpublished titles at `/articles`.
- **Read tools show only what the user may see.** Search results,
  the content audit, the duplicate finder and the link scan gave out
  titles of unpublished content.
- **The JSON:API tools hold to their allowlist and to field access,**
  and validate what they save.
- **A new User-Agent is not a new rate limit bucket.**
- **A batch counts each item against the write limits.** With three
  writes a minute allowed, one batch made fifty nodes: a call counted as
  one write. The batch tools, the content import and the redirect import
  count their items now, and batch delete counts against the delete
  limit. A call bigger than what is left is refused with how many items
  fit.
- **Our tools hold the "ask first" rule on every way in.** On a site
  that insists on a yes, a strong call (a tool that declares itself
  destructive, a restricted permission, an unreviewed recipe) was
  refused by our server, our Drupal AI bridge, and MCP Server with
  `mcp_tools_policy`. Through MCP Server's tool bridge without that
  submodule, Tool API's own AI connector, or another module's agent,
  our tools ran it. Tool API tells a tool who called it (the invoker).
  Our tools now refuse such a call themselves when the caller is not a
  person and nobody said yes. A person stays free: Drush, a form such
  as Tool Explorer's, and the site's own code. The rule covers our 227
  tools. Other modules' tools are theirs: that would need a place in
  Tool API where any rule can refuse a call.

### Measured

On a site of 24 content types and 33 items, twelve harder tasks, the
local model `gpt-oss:20b`, ten runs each: 1.0.0-beta22 did 100 of 120
with 631 tool calls, this release 118 of 120 with 501.

### Fixed

- **Content can be counted.** `mcp_tools_get_recent_content` takes
  `status` ("published" or "unpublished") and answers with `matching`,
  how many items match in all, also beyond the limit. Asked how many
  articles are published, a local model took `total` (the items in the
  answer) for the count, and could not filter by status at all.
- **The content type list can be asked for one field.**
  `mcp_tools_list_content_types` takes `field` and lists only the types
  that have it. On a site with 24 types a model read the whole list four
  times and then asked for each type on its own: 14 calls for one
  question.
- **A tool name with the wrong module part runs the tool, when only one
  can be meant.** `mcp_tools_list_field_types` for
  `mcp_structure_list_field_types`, `mcp_tools_get_role_permissions`
  for `mcp_structure_get_role_permissions`. With the first word after
  `mcp_` taken off, the rest (two words at least) must end exactly one
  real name. Where two could be meant, the closest names answer as
  before. The same checks as for the full name.
- **A number or a yes/no given to a text input arrives as text.** A
  model sent `status: 1`, and the input check refused it before the
  tool could read it. `status` takes 1, 0, true and false as well.
- **A list or an object sent as its JSON text is read as one.** Two
  local models sent structured inputs as a string of JSON:
  `nemotron-3.5-lightning` its `fields` and `updates` (37 refused calls
  in four runs), `mimo-v2.6` a permission list, which then read as one
  permission called `["access content"]`.
- **Tools that said "success" and changed nothing now refuse the
  input, and say what they take.** Found with a linter of our own that
  reads every tool's inputs: eleven list inputs did not say what an item
  is. Six of them had a fault behind them.
  - `mcp_configure_block` wanted its `visibility` in another shape than
    `mcp_place_block`, and given the place tool's shape it stored the
    wrong thing. Both now take one shape, keyed by condition:
    `{"request_path": {"pages": "/about"}}`, `{"user_role": {"roles":
    ["authenticated"]}}`, or `{"entity_bundle:node": {"bundles":
    ["article"]}}` (`node_type` works too). The old shape still works.
  - The flat shape the release took for a page, `{"pages": "/about"}`,
    is read too (and `roles`, `bundles`). A page that is not a path (it
    must start with `/`, or be `<front>`) is refused; `\/user` is read
    as `/user`.
  - Both block tools took a `settings` key the block does not have.
    Now refused, with the settings it does have.
  - `mcp_create_webform` and `mcp_update_webform` read only plain
    element keys (`type`), though their descriptions and README showed
    `#type`. Such an element was stored empty. Both are read now, every
    property is kept, and an element with no type is refused.
    `mcp_update_webform` takes `set_elements` and `remove_elements`, to
    add, change or remove one element and keep the others: a local model
    that had to send every element back to add one often could not
    write that call.
  - `mcp_structure_add_field` and `mcp_paragraphs_add_field` stored a
    `target_bundles` name that does not exist, or a label. Now refused,
    with the bundles there are.
  - `mcp_paragraphs_add_field` failed on options given as
    `{"value": ..., "label": ...}`. Both field tools now read
    `allowed_values` the same way.
  - `mcp_templates_apply` applied nothing for a `components` name that
    is not one of its six kinds. Now refused, with the six.
- **A reference to something that is not there is refused.**
  `mcp_create_content`, `mcp_update_content`, `mcp_batch_create_content`
  and `mcp_batch_update_content` saved a reference field as given. A
  tag given by its name ("Technology"), or by an id that does not
  exist, was saved with "success", and the page showed no tag. Drupal's
  own reference check now runs before the save (the item exists, its
  bundle is allowed, it may be referenced), and only that check: every
  other value is taken as before. The answer names the field and the
  tool that finds the ids.
- **A redirect import says which redirects lead nowhere.**
  `mcp_redirect_import` now gives each such redirect a `warning`, as
  `mcp_redirect_create` does, and says how many in its message.
- **A menu link to a path where nothing is says so.**
  `mcp_menus_add_menu_link` and `mcp_menus_update_menu_link` stored any
  path and said success, the same as the redirect tools did before
  1.0.0-beta22. The link is still made, and the answer has a `warning`
  that nothing answers there and how to find the content that was
  meant. The redirect tools and the menu tools now ask one shared check.
- **The transports enable on Drupal 12.** Drupal 12 no longer calls a
  plain `hook_requirements()`. The STDIO and remote modules still had
  one, so enabling any module failed there with "Class
  mcp_tools_stdio_requirements does not exist". They now have the
  install-time class and the status report hook Drupal 11.3 brought,
  and the old function is kept, marked legacy, for Drupal 10 and early
  11. Found by running our STDIO E2E check on Drupal 12.0.0-beta2.
  It passes there now, and so do the HTTP check and the official JS and
  Python clients over HTTP. Drupal 12 is still not supported: Tool API
  does not allow it yet.
- **An empty search says where to go.** `mcp_tools_search_content`
  refused it with "Search query is required". It now says that the tool
  finds content by title, and that `mcp_tools_get_recent_content` lists
  and counts it.

## [1.0.0-beta22] - 2026-11-22

### Security

- **A new site refuses a strong call where nobody can be asked.** Three
  kinds of call run only after a person said yes: a tool that declares
  itself destructive, a grant of a permission for trusted roles only,
  and a recipe that no person has reviewed. A client that can ask its
  user is asked, as before. A client that cannot was given the call all
  the same, unless the site had "Strong calls need a confirmation"
  ticked. A site installed with this release has it ticked. **A site
  that updates keeps what it had, which is off.** 30 tools declare
  themselves destructive. To
  run such calls without a question, untick the setting, or:
  `drush config:set mcp_tools.settings access.confirm_destructive_tools 0 -y`
- **The rule holds where nobody can be asked, not only in our own
  server.** Through the Drupal AI bridge, and through MCP Server with
  the submodule `mcp_tools_policy`, nobody was asked and such a call
  ran whatever the site had set. The setting decides there now too:
  ticked, the call is refused. It is one rule in the policy that these
  ways share. Through MCP Server without `mcp_tools_policy` nothing of
  ours stands in front of the call, and it runs as before.
- **The lowest MCP SDK is 0.6.** `composer.json` allowed 0.2.2 to 0.5,
  which no test runs. Composer picks 0.10 on a new site, and 0.9 next
  to MCP Server.
- **`SECURITY.md`** says how to report a problem in private.
- **What counts as destructive: what loses something.** The five cache
  tools and `mcp_sitemap_regenerate` no longer declare themselves
  destructive, because what they clear is rebuilt. Nor do
  `mcp_disable_view`, `mcp_theme_disable` and
  `mcp_ultimate_cron_disable`, because what they switch off can be
  switched on again. `mcp_layout_disable` still does: turning Layout
  Builder off deletes the layouts of the items.
  `mcp_jsonapi_delete_entity` now does: it deletes, and it was the one
  deleting tool that did not say so, so it was never asked about. A
  test checks both rules for every tool. 30 tools declare it.

### Fixed

- **A translation includes the body.** `mcp_get_translatable_content`
  offered only the title and fields named `field_...`. The body field
  of core is called `body`, so it was not offered and not asked for,
  and `mcp_translate_content` left the source body in the new language.
  A field with another prefix was left out the same way. Every
  translatable text field a site builder added is offered now. If you
  made translations with these tools, check their body text.
- **A summary is translated with its text.** A field that has a summary
  comes with `summary` next to `value`, and takes
  `{"value": "...", "summary": "..."}`. A summary that is not given is
  left empty in the new language, and the answer says so. It used to be
  dropped without a word.
- **A translation is saved with a text format the site has.** A text
  given as `{"value": "...", "format": "..."}` with a format the site
  does not have was saved with it, and Drupal shows such a text as
  nothing. It gets the format of the field it comes from.
- **A content type that is not enabled for translation is not
  translated.** `mcp_translate_content` made a translation of any node.
  It refuses now and says where translation is enabled.
- **A text that does not fit its field is refused.** A string longer
  than its field allows was cut to that length without a word, so a
  long translated title lost its end. Nothing is saved now, and the
  answer names the field and both lengths.
- **`mcp_publish_content` names the language it changed.** Each language
  version of a node is published on its own. The tool changed the
  source language and said "unpublished", while the other versions
  stayed public. It takes `language` now, and the answer says which
  version changed and which other versions are still in the other
  state. The result has `language` and `languages`.
- **`mcp_tools_search_content` shows the language version that
  matched.** A match in a translated title came back with the title and
  the address of the source language. Each result has `language` now.
- **The hints in refusals name tools that exist.** 21 messages named 11
  tools that are not there ("Use mcp_list_users or mcp_find_user to
  locate users"). A model that is told a name calls it. Each message
  names the real tool now, or none.
- **The two file tools say why they have nothing on a site without the
  File module.** `mcp_tools_get_files` and
  `mcp_tools_find_orphaned_files` answered "Tool execution failed: The
  "file" entity type does not exist." They say now that the File module
  is not enabled.
- **`mcp_structure_setup_taxonomy` makes child terms.** With a parent
  it made the vocabulary and every term at the top level, and then
  stopped with a type error. A second try could not work, because
  everything was there by then.
- **Options given as `{"value": ..., "label": ...}` items are stored as
  options.** `mcp_structure_add_field` stored such a list as one option
  called "Array" and said success. An item that is no option is refused
  now, and nothing is made.
- **`allowed_values` on a field type without options is not dropped.**
  "integer" with options made a plain number field and said success. A
  `string` or `integer` field with options is made as `list_string` or
  `list_integer`, and the answer says so. Any other type is refused.
- **`mcp_structure_scaffold_content_type` keeps `target_bundles`.** It
  dropped them, so a reference meant for one vocabulary took terms of
  any.
- **The field type inputs name all 19 types.** The text of
  `mcp_structure_add_field` named 6, so a model picked `text_long` for
  plain long text and did not know `list_integer` exists.
- **A redirect to a path where nothing is says so.**
  `mcp_redirect_create` and `mcp_redirect_update` took any path as the
  destination and said success. A model that was asked to send a path
  to a content item it knew by title made the path up. The redirect is
  still made, because a page can come later. The answer now says that
  nothing answers there (no page, no path alias, no file) and how to
  find the content that was meant. It is in `message` and in a new
  output `warning`. Another site's address is not looked at.

### Changed

- **A tool name with only `tools_` put in runs the tool too.** The
  reverse: `mcp_tools_redirect_create` for `mcp_redirect_create` (3
  failed calls in 34 runs of the same model). The same checks apply.
- **A tool name with only `tools_` left out runs the tool.** 23 tools
  are named `mcp_tools_...` and 204 are not, and a model follows the
  many: it calls `mcp_search_content` right after it was shown
  `mcp_tools_search_content`. In 161 runs of the local model
  `gpt-oss:20b` in gateway mode, 64 of the 78 calls to a name that does
  not exist were this one mistake. Up to 1.0.0-beta21 the answer was
  "Unknown tool. Did you mean ...?" and nothing was run, which cost a
  call each time. Now the tool is run, because no other tool can be
  meant. It is the same call as one by the full name: the same scope
  and permission checks, input checks and limits, and what the site
  records of the call names the real tool. It goes for a call by the
  short name itself, for a short name given to `mcp_tools_execute_tool`
  or `mcp_tools_get_tool_info` in gateway mode, and for the run tool
  called as `mcp_execute_tool`. The 23 tools named `mcp_tools_...` only
  read. Any other name that does not exist is answered with the closest
  names, as before, and nothing is run for it. That goes for
  `mcp_discover_tools` and `mcp_get_tool_info` too: no run had them.
  Measured with the same model, ten runs each way: 9 failed calls
  without the change and 4 with it, 119 of 120 tasks done both ways,
  and no change in the number of calls.
- **The server's instructions say where the Drupal version is.** They
  named the tools by area and ended with "config, cache and site
  health". Asked for the Drupal version, the local model `gpt-oss:20b`
  looked in config first in 13 of 40 runs, and 8 runs had a failed call
  (a config that is not there, a made-up tool). They now end with "site
  status (Drupal and PHP version, cron)". In 40 runs with that, the
  model went to the status tool every time: no failed call, and 2.5
  calls a run where it had been 3.6. The answer was right in all 80
  runs.
- **The instructions name the things the tools work on.** They said
  "structure (content types, fields, taxonomy, roles)", and the model
  searched for "structure", which finds 22 tools and not the content
  type ones. Now: "content types, fields, taxonomy, roles". Over 28 runs
  each way the tasks done were the same, with a few fewer calls and
  failed calls.
- **What breaks on Drupal 12 in our code is fixed.** Drupal 12 is not
  a supported version yet: no release of Tool API allows it. We ran our
  tests on Drupal 12.0.0-beta2 with the branch of Tool API's own Drupal
  12 merge request, and nothing failed in Tool API. In our code: three
  severity constants that are gone (the status tool, and the checks of
  the two transport modules), a file constant in the media upload, the
  Drupal AI bridge's `execute()`, and the body field. Drupal 12 moved
  the field type `text_with_summary` out of core, to a module of that
  name. On a site without it a new content type gets a long formatted
  text as its body, and a field asked for as `text_with_summary`
  becomes `text_long`, and the answer says so. All of it works on
  Drupal 10 and 11 as before.

### Documentation

- Six module READMEs and the use cases page listed 41 tool names that
  do not exist (`mcp_users_block_user` for `mcp_block_user`). A test
  now compares every tool name in the docs and in the code's messages
  with the tools.
- The README lists the submodules once, not three times, and its
  security part says what 1.0.0-beta21 does.
- The quick start's test command answered with an error. It uses
  `drush mcp:server-smoke` now.
- The examples no longer start the server with `--server=development`,
  which asks for a scope a new site does not allow.

## [1.0.0-beta21] - 2026-11-21

### Security

These tighten what a connection can do to accounts, roles and
permissions, and how the STDIO server gets its scopes. They are in
1.0.0-beta20, and the code is as old as the first releases, so assume
that every earlier release has them. If the account your MCP connection
runs as is not a full administrator, if you hand the write scope to an
agent you do not fully trust, or if you start the STDIO server with a
server profile, update.

- **A role cannot be given the permissions of MCP Tools itself, and a
  permission for trusted roles only needs the admin scope.** The role
  tools refused a list of 19 permissions by name. A connection with the
  write scope could give a role, its own too, the permissions that say
  which MCP tools a user may call, and permissions that Drupal marks
  "restrict access" and the list did not name. MCP Tools' own
  permissions are refused now, with every scope, next to the list. A
  "restrict access" permission is granted by a connection with the admin
  scope only. Even then it is not granted to the roles "anonymous" and
  "authenticated", and not to a role the connection's own user has,
  unless that user has the permission already. A person can still grant
  any of them on the permissions page.
- **A connection does not give its own user a role that raises it.**
  The user and batch tools refused administrator roles and gave out any
  other. So a connection could make a role with a strong permission and
  then take that role. For the user the connection runs as, a role that
  would add a permission is now left out, and the answer says why. Roles
  for other users are assigned as before.
- **The STDIO server gets no more scopes than the site allows.**
  `access.allowed_scopes` limited the scopes of an API key, a header and
  the environment. `--scope` on the command line and the scopes of a
  server profile were used as given. The shipped "development" profile
  has the admin scope, so `drush mcp-tools:serve --server=development`
  ran with the admin scope on a site that allows read and write only.
  Both are limited now, and the command says on stderr which scope it
  left out and how to allow it. To allow the admin scope, tick it under
  "Allowed scopes" on the settings form.
- **An administrator role is one by its flag, not only by its name.**
  The user tools refused roles called "administrator" or "admin". On a
  site whose administrator role has another name, that role could be
  given to a user, and its users could be blocked. The batch tool
  refused the exact name "administrator" only. They all go by Drupal's
  own flag now, and by the names as before.
- **`mcp_update_user` does not change an administrator.** It protected
  user 1 only, and changed the e-mail address, the status and the roles
  of other administrators. It refuses now, as `mcp_block_user` does.
  `mcp_activate_user` does not switch a blocked administrator on again.
- **An administrator role cannot be deleted.** The description of
  `mcp_structure_delete_role` said so. The code refused the anonymous
  and the authenticated role only.
- **The client's user is asked before the two strongest calls.** With
  the admin scope a connection grants a permission for trusted roles
  only, and it writes a recipe with any content and applies it in the
  next call. A recipe changes any config and grants any permission, past
  the rules of the other tools. Both ran without a question. Now the
  server asks the user of the client first, where the client can ask
  (MCP elicitation), as it does before a destructive tool. A no runs
  nothing. A recipe is asked about until a person has read it and
  deleted the file `UNREVIEWED.txt` in its folder.

Good to know before you hand out the admin scope: a client that cannot
ask gets these calls run, and the audit log says so with a warning. To
refuse them for such a client, tick "Strong calls need a confirmation"
on the settings form. Nobody is asked when a tool is called through MCP
Server or through the Drupal AI bridge. And a recipe that has run can
have changed any setting, the ones of MCP Tools among them. So give the
admin scope only to an agent you would let change any config of the
site.

### Fixed

- **`mcp_create_content` says whether the new item is published.** The
  `status` input was described as "Defaults to true". The code has
  always saved a draft when no status is given, and the result did not
  carry the status. A model that was asked for a published item left
  the input out, read "created successfully" and reported a published
  item. Nothing changes in what the tool does: without `status` it still
  saves a draft. The description now says so, the result has `status`
  ("published" or "draft"), and the message of a draft names
  `mcp_publish_content`.

- **`mcp_create_content` says when only the title was set.** Asked for
  an item with a body text, a model sent the title and no field values,
  read "created and published" and reported the body as set. The result
  now says "Only the title was set" and names the fields the content
  type has, with `mcp_update_content` to set them. The `fields` input
  shows a whole example, `{"body": "The text"}`: a text field takes a
  plain string.
- **A text is saved with a format the site has.** A plain string for a
  text field was saved with the format `basic_html`, on every site. A
  site without that format (the minimal profile, or a site with formats
  of its own) stored the text and showed nothing: Drupal renders a text
  whose format is missing as empty. The same happened to a format a
  model named because our descriptions show it. Now: the format that
  was asked for if the site has it, else `basic_html` if the site has
  that, else the site's fallback format. A site with `basic_html` sees
  no change. This covers content, batch, migration and translation
  tools and term descriptions.
- **`mcp_update_user` takes `mail`, as its description says.** The code
  read `email` only, so a change sent as described did nothing and was
  reported as done. Both are taken now, and a field the tool does not
  change is refused. `mcp_assign_user_roles` says in its answer which
  roles it left out and why.
- **`mcp_list_text_formats` says who may use a format.** It read the
  roles from a property that Drupal leaves empty once a format is
  saved. So every format had no roles, and `default_format` was
  "plain_text" on every site. The roles now come from the permissions,
  and the default is the first format an anonymous user may use.
- **The server's instructions no longer promise a confirm flag for every
  deleting tool.** They said "Deleting asks for an explicit confirm
  flag". Of the 18 deleting tools one has such an input. A model that
  had read the sentence passed `confirm` to `mcp_delete_view` ten times
  in one run and was refused each time. The sentence now says to pass
  one only when the tool has such an input.
- **`mcp_tools_ai`: an argument a model got wrong is answered.** Drupal
  AI reads a model's arguments into the function call before it runs
  it, and throws for a value it cannot read: a word where an object
  belongs, or JSON with a brace too many. Nothing caught that, so the
  whole agent run ended with an exception. The model now gets an answer
  that names the input and the problem, and can call the tool again.
  Nothing is run for such a call. `mcp_tools_ai` is experimental.

### Changed

- **A recipe written through MCP is marked, and the site says when it
  was applied unread.** A recipe that `mcp_recipes_create` writes gets a
  file `UNREVIEWED.txt` in its folder. While the file is there, the
  audit lines of each apply name the recipe as unreviewed, also when
  another recipe pulls it in, the answer says so, and Drupal's status
  report lists the recipe. Read `recipe.yml` and delete the file once
  you have. Recipes you put on the server yourself have no such file.
- **The audit line for a recipe is written before the recipe runs.** It
  was written after. A recipe changes any config, so one that switched
  `access.audit_logging` off left no line of its own run. Now a line
  `apply_recipe_start` comes first, and when a recipe switched the audit
  log off, the answer says so and a warning goes to the site's log.
- **The audit log says whether a person said yes.** A line for a call
  the client's user confirmed carries `confirmed_by_user`. A grant of a
  permission for trusted roles only and an apply of an unreviewed recipe
  are written as warnings when nobody confirmed them.
- **The setting "Destructive tools of other modules need a
  confirmation" is now "Strong calls need a confirmation".** It covers
  the two calls above too. And it says what the server has done since
  1.0.0-beta20: every tool that declares itself destructive is asked
  about, MCP Tools' own tools too. The code meant to leave those out and
  never did.
- **A tool name that does not exist is answered with the closest real
  names.** A model often makes a name up from what it expects: the module
  left out (`mcp_list_content_types`), the words the other way round
  (`mcp_config_get`), a letter missing. "Unknown tool" alone sent it
  searching again. The answer now says "Did you mean
  mcp_tools_list_content_types?", and in gateway mode it also names the
  tool to search with. Only tools the connection may call are offered.
  Nothing is run for the model: it gets names and calls the one it meant.
  A name close to one of the gateway's own three tools
  (`mcp_execute_tool`) gets that tool.
- **Descriptions name other tools by their real name.** 114 tools said
  things like "Use ListContentTypes to see available types". That is the
  name of the PHP class. A client only sees tool names, so a model made
  one up from it (`mcp_list_content_types`). The descriptions now say
  `mcp_structure_list_content_types`. The module's help page lists the
  base tools by their real names too, and no longer carries tool counts
  that had gone stale. Twelve descriptions no longer end in "This is a
  write operation": the tool's hints already say so.
- **Gateway mode: a found tool comes with the names of its inputs.** A
  model that has found a tool often calls it at once and guesses the
  argument names ("title" where the search tool takes "query"). In the
  runs of five local models that was half of all failed calls. Each match
  of `mcp_tools_discover_tools` now has `inputs`, with the required and
  the optional names. `mcp_tools_get_tool_info` still has the full schema.
- **Gateway mode: the best match comes first.** Matches came in the
  order of the catalog. A model that asked for "view" with a limit of ten
  got the config tool first ("View a specific configuration object") and
  did not see the tool that makes a view of a content type. Tools with
  the search words in their name now come first, then the ones with the
  words in their label, then the rest. Nothing is dropped.
- **Gateway mode: a plural finds what its singular finds.** The tools
  are named `..._view`, `..._user` and `..._content_type`, and a model
  asks for "views", "users" and "content types". A plural found only
  the tools that happen to have it in a description, in catalog order.
  It now finds and orders what the singular does.
- **A search for "health" finds the site status tool.** The server's
  own instructions call that group of tools "site health", and a model
  that searched for the word found the cron tool only.
- **Gateway mode: one of the gateway's own tools, named in
  `mcp_tools_execute_tool`, gets a plain answer.** It said "Unknown tool"
  and advised the tool that had just been named.

## [1.0.0-beta20] - 2026-11-21

### Added

- **`mcp_tools_policy`: the rules of MCP Tools on MCP Server's HTTP
  endpoint (experimental).** For a site that serves tools through MCP
  Server 2.x and its Tool Bridge. MCP Server runs a Tool API tool for
  any user who has the tool's permission. With this submodule on, a
  tool of any module that is called there also answers to the default
  scopes, read-only mode and config-only mode, counts against the write
  limits, and leaves an audit line. A refused call does not reach MCP
  Server: the client gets a tool result that says "Access denied", or
  the limit and how many seconds to wait. It is a middleware in the
  place MCP Server documents for such rules. Not covered: MCP Server
  over STDIO, a confirmation before destructive tools, and callers
  other than MCP Server. Its README lists what else it cannot see.
  Tested with the official JS client against MCP Server 2.0.0-beta7 and
  Tool Bridge 1.0.0-beta5.

### Changed

- **The tool list is what the connection may call.** Until now every
  tool was listed and a call was refused at the door: a read-only key
  was shown more than a hundred write tools it could never run. The list
  now follows the same rule as the door: the scope the tool's operation
  needs, read-only mode, config-only mode and the category permission of
  the user. The server's instructions tell the model how many tools are
  not listed, and why. In gateway mode, discovery leaves the same tools
  out. A tool that is not listed is still refused with "Access denied"
  when called by name. The STDIO server builds its list at start.
  To get the whole list back: `access.list_all_tools` (a checkbox on the
  settings form).
- **Tools of other modules are rate limited and audited.** With "all
  tools" on, the server runs Tool API tools of other modules. Scopes and
  modes already held for them. Now a write or trigger tool of another
  module also counts against the write limits (a tool that declares
  itself destructive counts as a delete), and each one that ran has a
  line in the audit log.
- **Gateway mode: the "run a tool" tool says read-only when the
  connection can only read.** It can run every tool, so it was always
  described as one that may change the site. A client that asks its
  user before such a call asked before every call in gateway mode, also
  for a read, and refused them all when nobody was there to ask (seen
  with Codex CLI). A connection without the write and admin scopes
  cannot change anything through it, and no connection can while the
  site is in read-only mode: its hints now say so.
- **Gateway mode: a tool can be called by its own name.** Gateway mode
  lists three tools: find, describe, run. A model that has found a tool
  often calls it by the name it found, and not through the run tool. The
  server answered "Tool not found", and a small model tried the same call
  again until it gave up. Such a call now runs, through the same checks
  as every other call: access, scopes, limits and the audit log.
  Arguments sent in the run tool's shape (`tool_name` and `arguments`)
  are accepted too. The tool list still shows the three tools.

- **The site status tool says what it has.** Its description now names
  the Drupal core version and the PHP version, and the gateway's overview
  points to it. "Which version of Drupal core does this site run" was the
  question a local model failed most: it searched "core" and never found
  the tool.

- **Gateway mode: the tool search finds a tool by a question in the
  model's own words.** It took the whole query as one piece of text, so
  "node type" found nothing and a local model gave up on a task that
  the content type tools would have done. When the phrase is nowhere,
  the words are now tried one by one: first the tools that have all of
  them, then the ones that have some. An answer with no tools says so
  and names the groups there are.
- **A destructive tool of another module asks first.** When the client
  can ask its user (MCP elicitation), a tool of another module that
  declares itself destructive runs after the user said yes. A no runs
  nothing, uses nothing of the limits and leaves no audit line. A client
  that cannot ask gets the tool run, as before; with
  `access.confirm_destructive_tools` (a checkbox on the settings form)
  it is refused. Only what a tool declares counts: Tool API also calls
  every undeclared write tool destructive. MCP Tools' own tools keep
  their confirm flags.

- **Tools run through Tool API's runner. Requires Tool API 1.0.0-beta12
  or later.** The server and the Drupal AI bridge used to drive a tool
  by hand: make it, set its inputs, ask it for access, execute it. Tool
  API has one sequence for that since beta12 (`tool.runner`), and its
  plan is to remove the by-hand methods before its 1.0.0. What changes
  for a tool: it is told who called it (`mcp_tools`, or `mcp_tools_ai`
  from the AI bridge), a permission it declares is checked before it is
  made, and Tool API checks the inputs before it asks the tool for
  access. What a client gets back has the same shape as before. Composer
  updates Tool API with the module. The new floor also settles the
  hints: on Tool API beta9 a write tool that declares nothing looks the
  same as one that declares itself harmless, so it could not be sent as
  destructive.
- **The rules for other modules' tools are one piece.** Scopes,
  read-only mode, config-only mode, the write limits and the audit line
  were written twice, in the server and in the AI bridge. They are one
  service now, `mcp_tools.tool_policy`, that knows Tool API and nothing
  of MCP. It holds for calls through MCP Tools: the server, the gateway
  and the AI bridge. The new `mcp_tools_policy` submodule puts it in
  front of MCP Server's HTTP endpoint. A call that reaches a tool
  another way (ECA, code of the site) does not pass through it, because
  Tool API has no place yet where a rule can refuse a call for every
  caller.

- **Docs: Codex CLI, local models, and the MCP Server 2.x section.**
  `docs/CLIENT_INTEGRATIONS.md` has the line that adds the server to
  Codex CLI, tried with Codex CLI 0.166.0 (it lists the tools, reads
  and writes, and asks you before a tool that can change the site). It
  also says how to use a model on your own machine (gateway mode) and
  what we measured with two local models under Ollama. The
  MCP Server 2.x section had three stale lines: the install command,
  the endpoint (`/mcp`, not `/_mcp`), and a note that the bridge drops
  unknown arguments, which it no longer does.

### Removed

- **Webhook notifications, which never sent anything.** The settings
  form, the config and the documentation offered them since the first
  release, but nothing called the service that would send one. The
  service, its form section and its settings are gone. An update removes
  the old `webhooks` block from `mcp_tools.settings`, the signing secret
  with it: run `drush updb`. To get notified of tool calls, subscribe to
  the tool execution events, as the `mcp_tools_observability` module
  does.

- **`drush mcp:scaffold`, `hook_mcp_tools_components()` and the profile
  setting `component_public_only`.** The hook was documented as a way to
  add tools without Tool API and was never invoked, so a scaffolded
  module added nothing, and its "service" variant named an interface
  that does not exist. The switch that went with it did nothing. All
  three are gone, and the Quickstart no longer has that step. To add
  tools, write a Tool API plugin. An update removes the setting from the
  server profiles: run `drush updb`.

### Fixed

- **Enabling a transport in the same step as the base module stopped
  with "Class not found".** In 1.0.0-beta19, `drush en mcp_tools
  mcp_tools_stdio` in one command, or `drush en mcp_tools_stdio` or
  `drush en mcp_tools_remote` on a site without `mcp_tools`, failed with
  `Class "Drupal\mcp_tools\Mcp\Sdk" not found`. Nothing was changed
  when that happened, and enabling `mcp_tools` first, as the docs say,
  worked. The transports check for the MCP SDK when they are installed,
  and since beta19 that check used a class of the base module, which
  cannot be loaded in the same step. It can now. Before a release the
  modules are now enabled in six ways on a new site, where the tests
  only enabled them one after the other.

- **`mcp_tools_ai`: no tool call of a real model reached a tool.** A
  model answers with a function name. Drupal AI looks that name up and
  makes the plugin by the ID in its definition, and ours all carried the
  base ID. So every call ended in "The mcp_tools_tool plugin does not
  exist". The module's tests made the function calls by their full ID
  and never took that path. It showed with the first run of a real
  model through AI Agents. Each definition now carries its own ID.

- **The gateway's tool provider ran a tool without its inputs and without
  an access check, and reported success.** This is
  `DrupalToolProvider::execute()`, a method for code that uses the
  gateway library's own classes. The server never called it: gateway
  calls went through the call handler, which checked both. It runs
  through the same path as every other call now.

- **A server profile with a name of your own had no config schema.**
  Only `default`, `development`, `staging` and `production` were
  described, so strict config validation refused any other profile. The
  profiles are a list keyed by name now.
- The audit log called every call through drush "http", the STDIO
  server included. It says "cli" for those now.
- **Hints for tools of other modules.** A tool was called read-only only
  when its operation was "read". Tool API has two more operations that
  change nothing, explain and transform; other modules' tools that use
  them were advertised as tools that may modify the site (15 of Tool
  Belt's). And a write tool that declares it destroys nothing was sent
  without a destructive hint, which a client reads as destructive. Both
  hints now say what the tool declares.

## [1.0.0-beta19] - 2026-11-20

### Security

- **A default Composer install is clean again**
  ([#3613061](https://git.drupalcode.org/project/mcp_tools/-/work_items/3613061)).
  Three things kept the module on packages with advisories, and recent
  Composer versions refuse to install those by default:
  - mcp/sdk was capped at 0.6, and code-wheel/mcp-tool-gateway 1.2.0
    pinned exactly 0.6.0. CVE-2026-53965 affects 0.5.0 up to 0.7.0. It is
    in the SDK's client code, which this module does not use. mcp/sdk
    0.7.1, 0.9 and 0.10 are now allowed and the gateway is required at
    ^1.2.1.
  - enshrined/svg-sanitize was capped at 0.22.0, which has three
    advisories (CVE-2026-107379, CVE-2026-107380, CVE-2026-107381). 1.x is
    now allowed. It sanitizes SVGs fetched by `mcp_tools_remote_media`.
  - mcp/sdk 0.8 has an advisory of its own (fixed in 0.9.0), so it is
    skipped.

  A fresh install resolves to mcp/sdk 0.10.0 and svg-sanitize 1.1.1, and
  `composer audit` reports nothing. Run `composer update drupal/mcp_tools -W`.
- **`mcp_tools_ai` ran tools without the access check.** The bridge to
  Drupal AI called the tool directly, and neither Drupal AI nor Tool API
  checks access at that point. A user who could reach an AI assistant or
  agent with these tools could run the exposed ones (read tools by default)
  without the tool's `mcp_tools use ...` permission. The bridge now checks
  access first and refuses with no data.
- **Resources and the site brief prompt had no access check.** Only tools
  were gated. `drupal://site/status`, `drupal://site/snapshot`,
  `drupal://system/requirements`, `drupal://config/{name}`,
  `drupal://node/{nid}` and the `mcp_tools/site-brief` prompt now need the
  read scope and the permission of the matching tool category
  (`site_health`, `config`, `content`). In the snapshot, the content
  types, role names and changed config names need the `structure`, `users`
  and `config` permissions.
- **Other modules' tools skipped scopes, read-only mode and config-only
  mode.** With "all tools" on (`--all-tools`, or `include_all_tools` in a
  server profile) the server also runs Tool API tools of other providers.
  Those three checks sat in MCP Tools' own tool base class, so such a tool
  ran without them: on a site with Tool Belt, a session with
  `--scope=read` could create a node. The server now applies the same
  rule to them, by the operation a tool declares. `mcp_tools_ai` had the
  same gap and has the same fix. "All tools" is off by default.
- **Three tools that change the site were declared as read
  operations:** `mcp_block_user`, `mcp_activate_user` and
  `mcp_layout_allow_custom`. The server told clients they change nothing,
  and some clients run such tools without asking. Config-only mode did
  not stop the two user tools: with that mode on, a session with the
  write scope could still block or activate an account. A read-only
  session was refused all along, by a second check. All three are write
  operations now.

### Added

- **The 2026-07-28 revision of MCP**, with mcp/sdk 0.9 or 0.10. That revision has
  no handshake and no sessions: every request stands alone. The same
  `drush mcp-tools:serve` command and the same HTTP URL now answer both
  kinds of client:
  - `server/discover` tells a client what the server supports.
  - Lists say how long a client may keep them: five minutes, and only
    for the client that asked.
  - The delete confirmation comes back as an "input required" result, and
    the client answers on a retry of the call.
  - Progress for bulk calls arrives with the call's own response.
  - Over HTTP no session is created, and API key scopes apply to each
    request.

  Clients on the older revisions keep working as before. The server still
  runs on mcp/sdk 0.6 and 0.7.1, where it speaks the older revisions only.
- **MCP Tools installs next to MCP Server 2.0.0-beta7 and later**, which
  require mcp/sdk 0.9.
- **mcp/sdk 0.10.** It renames the SDK's server class, keeps nested JSON
  objects in tool arguments as objects, and fails a request when Drupal
  suspends its Fiber. All three are handled; the module runs on 0.6, 0.7.1,
  0.9 and 0.10 from one code base.
- **Browser-based clients on an allowed origin keep working on mcp/sdk
  0.9.** That SDK version compares the `Origin` header with a list of its
  own; the `allowed_origins` setting keeps deciding.

### Fixed

- **Tools that failed on every call, or on every real site.** Their unit
  tests mocked the Drupal classes and stopped at the refusals. Each now
  runs for real in a test:
  - `mcp_theme_enable` and `mcp_theme_disable` called methods the theme
    handler lost in Drupal 9.
  - `mcp_add_view_display` called a method the view executable does not
    have. The title and page size it sets are now used by Views.
  - `mcp_redirect_create`, `_get`, `_find`, `_list` and `_update` failed as
    soon as one redirect existed, and a create failed after it had saved
    the redirect. They asked the redirect for a hit count it does not
    keep. `count` is gone from the output of `mcp_redirect_get`.
  - `mcp_pathauto_create` failed for a pattern limited to one bundle,
    `mcp_pathauto_update` saved a pattern Pathauto could not read, and the
    bundles of patterns made in Pathauto's own form were listed wrong. A
    pattern for one bundle now gets weight -5, as in Pathauto's form.
  - `mcp_moderation_get_content_by_state` failed on every site with a
    workflow. Content now counts under the state of its newest revision.
  - `mcp_layout_add_block` and `mcp_layout_remove_block` failed on
    Drupal 10: they called a method that is only public from Drupal 11.
  - `mcp_cache_rebuild` failed for the type `theme` on Drupal 11: it
    called a function that Drupal 11 removed. The other three types
    worked.
  - `mcp_create_view` and `mcp_create_content_list_view` made views that
    were not what was asked for. The sort values the tools document
    (`newest`, `oldest`, `title`, `changed`) were not understood, so
    every view sorted newest first. A view of taxonomy terms failed on
    its first query. A field of the content type, such as `body`, gave a
    view that could not be shown. All of these work now. A sort or a
    field the view cannot have is refused, and nothing is created. The
    `show_title` input of the content list did nothing: the title now
    leads the list as a link, or is left out when it is switched off.
  - `mcp_structure_add_field` and `mcp_paragraphs_add_field` crashed on a
    list of numbers (`allowed_values: [1, 2]`).
  - `mcp_structure_list_field_types` offered field types the site cannot
    create because their module is off, such as list fields without
    Options. It now lists the types the site has, and adding another is
    refused with that reason.
  - `mcp_create_media_type` told clients to pass `audio` or `video`.
    Drupal calls these sources `audio_file` and `video_file`, so both
    failed. The description names the real ones, and the short names
    are accepted too.
- **`mcp_scheduler_publish` and `mcp_scheduler_unpublish` answered
  "scheduled" for content Scheduler would never touch.** Scheduler only
  acts on content types that have scheduling switched on. Both tools now
  refuse the others, and `mcp_scheduler_get_schedule` reports
  `scheduling_enabled` truthfully.
- **The batch tools answered "success" when every item failed.** The six
  batch tools and `mcp_redirect_import` listed the errors inside a result
  that said success. A batch in which nothing could be done is now a
  failure that names the first error. A batch in which some items worked
  is still a success with its errors listed.
- **A user was asked to confirm a deletion that was then refused.** With a
  client that can ask its user, `mcp_delete_content` put the question
  before the access check. A session that may not delete is now refused
  without a question.
- **`mcp_create_content` dropped unknown fields without a word** and
  reported success. It now names them and creates nothing, as
  `mcp_update_content` already did.
- **In a long STDIO session a field added elsewhere was unknown.** The
  server kept the field list of a content type as first read. A field an
  admin added in the UI did not show, and a value sent for it was
  dropped. Field lists are now read fresh on each call.
- **`mcp_analysis_performance` returned empty table names on MySQL 8**,
  with a PHP warning for each row. MariaDB was not affected.
- **`drush mcp-tools:client-config` named a drush that does not exist** on
  a site built from `drupal/recommended-project`: it looked for `vendor`
  inside the web root. A client given that config could not start the
  server.
- **Saving the remote endpoint's settings form removed the execution
  user**, and the form could not enable the endpoint: it always answered
  "An execution user is required". Sites set up with drush were not
  affected until someone saved the form. "Use site admin (uid 1)" is now
  ticked only when uid 1 is the user in use.
- **Clients built on the official JS SDK did not get our error
  messages.** That client checks every result against the tool's
  `outputSchema`, error results included, and replaces a result that does
  not match with "Structured content does not match the tool's output
  schema". Three kinds of result failed the check. Error results (bad
  input, access denied, exceptions) had `error` but not the `message` the
  schema requires; they carry both now. `mcp_tools_get_site_status`
  returned `maintenance_mode` as 0 or 1 once core's maintenance form had
  been saved. An empty map went out as `[]` (`mcp_tools_get_files` on a
  site with no files); it goes out as `{}`.
- **System status had no core checks on Drupal 11.2 and later.** Drupal
  11.2 moved its runtime checks to `hook_runtime_requirements()`, which
  the service did not call. On a Drupal 11.4 test site
  `mcp_tools_get_system_status` reported 1 check and no errors where the
  status report page had 29 checks and 2 errors. The requirements and
  snapshot resources and the site brief prompt read the same data.
- **`drush mcp-tools:serve --server=<profile>` ignored the profile's
  `gateway_mode` and `include_all_tools`.** The shipped staging and
  production profiles turn gateway mode on; the server started with the
  full tool list.
- **In a long STDIO session, changes made elsewhere took too long to
  show.** A mode switched on in the settings took effect one call late.
  A permission removed from the user's role stayed in force until the
  server was restarted. A node read as a resource stayed as it was until
  some tool call reset it. All three are read fresh on the next call.
- **Progress updates and sampling stopped after `mcp_cache_clear_all`** in
  a STDIO session.
- **Gateway discovery pointed at `get-tool-info`**, a tool name that no
  longer exists.
- **`mcp_translate_content` could overwrite the source text of
  paragraphs.** It assumed each language has its own copy of the node's
  paragraphs, as Layout Paragraphs makes when the paragraph field is
  translatable. In the usual Paragraphs setup the languages share the
  paragraphs, and the translated text was written over the source text
  with no translation created. `mcp_update_content` with `language` did the
  same to a shared paragraph that had no translation yet. Shared
  paragraphs now get their own translation. Sites with per-language copies
  are not affected. **If you used these tools on shared paragraphs since
  1.0.0-beta16, check the source text of those paragraphs.**
- **`mcp_paragraphs_list_types` and `mcp_paragraphs_get_type` failed** for
  every paragraph type without an icon.
- **Tools failed on Tool API 1.0.0-beta10 and later.** Tool API now checks
  every result against the tool's declared outputs and fails the call when
  a required output is missing. MCP Tools results only fill the outputs
  that apply, so tools like `mcp_cache_clear_all`,
  `mcp_tools_check_cron_status` and `mcp_cron_get_status` failed after they
  had already run. All MCP Tools outputs are now optional, as the
  advertised outputSchema already said; values that are set are still
  type-checked.
- **`mcp_get_translatable_content` failed on every call** with Tool API
  1.0.0-beta10 and later: `existing_translations` was declared as a string
  but is a list
  ([#3613068](https://git.drupalcode.org/project/mcp_tools/-/work_items/3613068),
  patch by julien).
- **`mcp_metatag_set_entity` reported success but saved nothing.** It
  picked Metatag's read-only computed `metatag` field and stored the tags in
  the wrong shape. It now finds the metatag field by type and stores the
  tags the way Metatag does
  ([#3613060](https://git.drupalcode.org/project/mcp_tools/-/work_items/3613060),
  fix by longwave).
- **The SDK filled the site logs.** It logged every registered tool,
  resource and prompt at debug level on each request (177 watchdog rows
  for one short session on the reporter's site). The SDK now only logs
  warnings and above. On Drupal 11 it also logged a warning on most HTTP
  tool calls, because Drupal pauses and resumes work in a way the SDK did
  not expect; those are gone too
  ([#3613065](https://git.drupalcode.org/project/mcp_tools/-/work_items/3613065),
  patch by julien).
- **Tool messages showed up as strings to translate.** Every distinct
  result message was stored in `locales_source`. Messages now use one fixed
  source string; clients get the same text as before
  ([#3613064](https://git.drupalcode.org/project/mcp_tools/-/work_items/3613064),
  patch by julien).
- **Stale State in the STDIO server.** `drush mcp-tools:serve` kept the
  State values from its first read, so `check_cron_status` reported cron
  runs from hours ago. Each tool call now starts from fresh State
  ([#3613067](https://git.drupalcode.org/project/mcp_tools/-/work_items/3613067)).
- **The STDIO server lost its scopes after `mcp_cache_clear_all`.** That
  tool rebuilds Drupal's container inside the running server, which
  replaced the service holding the session's scopes. A session started
  with `--scope=read,write` then refused every later write until it was
  restarted.
- **Calling another module's tool with a list argument crashed** in
  `--all-tools` mode, the same way listing such tools did.
- **Stale config and content in the STDIO server.** The same long-running
  process also kept config objects, loaded entities and cache tag counts
  from its first read. A site name or a node title changed by an editor
  stayed stale until the client restarted the server. Each tool call now
  starts from fresh copies; the caches all requests share are left alone.
- **`--all-tools` stopped the server from starting** when another module's
  tool declared a list input (Tool Belt does). MCP Tools can now serve
  other modules' Tool API tools next to its own.
- **Validation errors had unfilled blanks**, such as "The required
  properties ({missing}) are missing". They now name the property and the
  problem: "nid: The data (string) must match the type: integer".
- **Gateway mode rejected a tool call with an empty `arguments` object**,
  which is what most clients send for a tool with no inputs.
- **Write tools could report failure after they had worked.**
  `mcp_update_content` returned `revision_id` as a string where it declares
  an integer, and `mcp_create_content` could do the same with `nid`. A
  client that checks results against the tool's output schema rejects
  that, and so does mcp/sdk 0.9: through MCP Server 2.0.0-beta7 an update
  changed the node and then answered "Invalid structured output". Tools
  now return scalar outputs in the type they declare.
- **`mcp_tools_get_site_status` reported 0 installed modules** on every
  site.
- **System status printed "Array"** for status report entries that
  modules give as render arrays (Drupal 10's update status is one), with a
  PHP warning each time. They are rendered to plain text now. This also
  covers the `drupal://system/requirements` and `drupal://site/snapshot`
  resources and the site brief prompt.
- **`mcp_cache_get_status` listed cache backends as cache bins**
  ("backend.memory", "backend.apcu" and so on) and failed on SQLite. It
  lists the site's real cache bins now.
- **`mcp_analysis_performance` failed on every database but MySQL and
  MariaDB.** Its table size query is MySQL's. Other databases now get the
  rest of the analysis and a note that table sizes are not read there.
  Tested on SQLite and PostgreSQL 16.
- **Error text from an exception reached MCP clients HTML-escaped**
  (`&quot;` for a quote). It arrives as thrown now.
- **The module files said Drupal `^10.3 || ^11 || ^12`.** Tool API, which
  this module needs, supports `^10.5 || ^11`, so that is what they say now.
  Composer already enforced it. Drupal 12 follows when Tool API supports it.
- **The "mcp/sdk is missing" messages told you to install mcp/sdk 0.2**,
  the oldest line. They name the current one.
- **`mcp_tools_get_system_status` failed** when any module reported a
  requirement's severity as the `RequirementSeverity` enum that Drupal 11.2
  added. Drupal 12 only has the enum. The `drupal://system/requirements`
  resource and the site brief prompt use the same code.
- **The server advertised features it does not have** (logging,
  completions, resource subscriptions, list-changed notifications). It now
  declares tools, plus resources and prompts when it has any.
- Two refusal messages told the caller to pass `language: '<code>'`.
  Clients that render messages as HTML dropped the tag. They now spell it
  out.
- **`mcp_structure_scaffold_content_type` always failed** with a
  TypeError (MR !6 by ggerard).
- **Tools whose inputs are all optional rejected a call with no
  arguments** (MR !7 by ggerard).
- The field type list returned "Array" as the description of some field
  types.
- **An empty string for an optional filter matched nothing.** Clients
  often send `""` instead of leaving a field out; `content_type`, `bundle`,
  `role`, `theme`, `prefix` and similar filters now treat it as "no filter"
  (MR !5 by ggerard).
- **`mcp_tools_sitemap` was uninstallable with simple_sitemap >= 4.2**:
  the service depended on the removed `simple_sitemap.manager`
  (SitemapManager) API. Ported to the current API: SimpleSitemap config
  entities for variants, the entity manager for bundle settings, the
  queue worker for queue status, and `setSitemaps()->rebuildQueue()->
  generate()` for regeneration.

### Changed

- **The three gateway tools have new names:** `mcp_tools_discover_tools`,
  `mcp_tools_get_tool_info` and `mcp_tools_execute_tool`. The old names
  (`mcp_tools/discover-tools` and so on) contained a slash, which the MCP
  tool naming rule does not allow. Update any client setting or prompt
  that names them.
- **The server now sends instructions** with `initialize`: what the tools
  cover, how scopes and delete confirmation work, and how to use gateway
  mode. Some clients load only this and the tool names at first.
- **Requires Tool API 1.0.0-beta9 or later, and so Drupal 10.5 or
  later.** Tool outputs are declared with Tool API's `OutputDefinition`
  instead of core's `ContextDefinition`, which is deprecated in tool
  1.0.0-beta9 and removed in 1.0.0-rc1. With every submodule enabled this
  removes one deprecation notice for each of the 963 outputs on every
  plugin cache rebuild
  ([#3613062](https://git.drupalcode.org/project/mcp_tools/-/work_items/3613062)).
- **Converted tool schemas are cached persistently** (keyed by plugin
  ID, cleared on `drush cr`). The stateless HTTP transport rebuilds the
  server per request; caching cuts the schema-conversion portion of that
  build from ~700 ms to ~5 ms at ~190 tools, also speeding STDIO boot.
- Gateway responses use compact JSON (~30% smaller).
- **Gateway discovery without a query returns a compact overview**:
  provider groups with counts and example tool names (~460 tokens)
  instead of the full catalog (~5,700 tokens at 32 tools), with a hint
  to query. Query-scoped discovery gains a `limit` parameter (default
  25, max 100) and reports `total_matches` with a truncation hint.
  Matching now also covers the provider name.

## [1.0.0-beta18] - 2026-07-24

### Added

- **`mcp_generate_alt_text` (sampling).** Generates image alt text with the
  connected MCP client's own model: the image is sent to the client via an
  MCP sampling request, the description comes back, and it is stored as the
  image field's alt text (audit-logged; refuses politely on clients without
  the sampling capability). 227 tools total.
- **Parameterized resource templates.** `drupal://node/{nid}` (read-only
  node summary honoring view access) and `drupal://config/{name}` (through
  the redacting config reader) join the static resources.
- **Progress notifications for bulk operations.** When the client attaches
  a progressToken to a tool call, the batch tools (create/update/delete
  multiple) stream per-item MCP progress notifications. Implemented via a
  new request-scoped `mcp_tools.client_bridge` service the call handler
  arms during execution. Services report progress unconditionally and it
  no-ops outside an MCP request (cron, drush, other Tool API runtimes).

## [1.0.0-beta17] - 2026-07-24

### Added

- **Native user confirmation for destructive deletes (elicitation).** When
  the MCP client supports elicitation, a bare `mcp_delete_content` call asks
  the actual human through the client's own UI instead of returning the
  refusal round-trip: accept proceeds as a confirmed full delete, decline
  cancels cleanly. Clients without the capability keep the beta15
  refusal-based guardrail unchanged. Requires mcp/sdk >= 0.6 and a
  streaming transport.
- **`outputSchema` in `tools/list`.** All tools now advertise their typed
  structured-output envelope ({success, message, data}) built from their
  Tool API output definitions.
- The weekly Bridge Compat job now registers **every** available Tool API
  tool through mcp_server_tool_bridge and requires every derivative and
  generated schema to materialize.

## [1.0.0-beta16] - 2026-07-24

### Added

- **`mcp_tools_translate` submodule**: content translation workflows
  ([#3611087](https://www.drupal.org/project/mcp_tools/issues/3611087),
  patch by julien). Three tools: `mcp_get_translatable_content` (all
  translatable text from a node and its paragraphs, in reading order),
  `mcp_get_translation_status`, and `mcp_translate_content` (creates a
  complete linked translation; incomplete payloads are rejected before
  anything is saved). `mcp_update_content` with `language` now updates a
  single existing translation, including a `paragraphs` map keyed by
  source paragraph ID; non-translatable (shared) fields and unknown
  fields are rejected. Gated by Drupal's per-bundle content translation
  permissions plus a new `mcp_tools use translation` permission.
  Adjustments to the contributed patch: paragraph reference fields are
  discovered dynamically instead of hardcoded, translations keep the
  source field's text format instead of a hardcoded one, the paragraphs
  module is now a soft dependency (plain node translation works without
  it), and the per-language update path (`updateTranslation()`) was
  completed. Kernel-tested with and without paragraphs.

### Fixed

- **`mcp_tools_paragraphs` fataled on paragraphs >= 1.18**: the service
  called `ParagraphsType::getIconUuid()`, which current paragraphs
  releases do not provide. Now uses `getIconFile()?->uuid()`.

- **Tools with conditional outputs broke external Tool API consumers.**
  Declared outputs a result did not populate (e.g. `language` on a full-node
  delete, the translate-only outputs on `mcp_update_content`) made Tool
  API's `getOutputValues()` throw after the tool had already executed,
  surfacing as an error response from
  [mcp_server_tool_bridge](https://www.drupal.org/project/mcp_server_tool_bridge)
  even though the operation succeeded. `McpToolsToolBase` now backfills
  unset declared outputs with NULL and conditional outputs are marked
  optional. mcp_tools' own transports were unaffected (they fall back to
  raw context values). Found by running the content tools end-to-end
  through mcp_server 2.x + mcp_server_tool_bridge.

## [1.0.0-beta15] - 2026-07-24

### Changed

- **BREAKING: `mcp_delete_content` requires explicit confirmation**
  ([#3612659](https://www.drupal.org/project/mcp_tools/issues/3612659),
  patch by julien). Deleting a node now requires `confirm_delete_all: true`;
  a bare `{nid}` call is rejected with a list of the node's language
  versions. A new optional `language` parameter deletes a single translation
  instead, with source-language protection and a new revision as a recovery
  path. When the Trash module soft-deletes nodes, the result message says the
  node is restorable.
- **Unknown tool parameters are now rejected**
  ([#3612659](https://www.drupal.org/project/mcp_tools/issues/3612659),
  patch by julien). All generated tool schemas declare
  `additionalProperties: false`, and validation errors list the allowed
  parameters. Previously an undeclared key passed validation and was silently
  dropped: a `mcp_delete_content {nid, language}` call fell through to a
  destructive full-node delete instead of failing loudly. The same policy
  now covers tools with no declared inputs (stray arguments are rejected
  rather than skipped past validation) and the gateway meta-tools
  (`mcp_discover_tools`, `mcp_get_tool_info`, `mcp_execute_tool`).
- `mcp_update_content` rejects unknown field names before saving and reports
  the affected language and updated fields. Passing `language` explains that
  per-language updates need the upcoming `mcp_tools_translate` submodule
  ([#3611087](https://www.drupal.org/project/mcp_tools/issues/3611087)).
- **Requires drupal/tool >= 1.0.0-beta2** (constraint was `^1.0@alpha`).
  Tool API alpha9's normalizers fatal on Drupal core 11.4 (its
  `SchematicNormalizerTrait::normalize()` signature changed). Composer's
  prefer-stable already resolves beta2 on fresh installs; the constraint
  now rules out the broken alphas for everyone.

### Fixed

- **Config deployments broke on `mcp_tools_servers.settings`**
  ([#3613059](https://www.drupal.org/project/mcp_tools/issues/3613059)).
  Simple configuration must be prefixed with the owning module's name; the
  old name declared a dependency on a nonexistent `mcp_tools_servers`
  extension, so `drush cim` refused to import. The config object is now
  `mcp_tools.servers` and an update hook migrates existing sites.
- **Remote SSE streams executed tools as the anonymous user**
  ([#3611082](https://www.drupal.org/project/mcp_tools/issues/3611082),
  patch by julien). The execution account was switched back before a
  streamed (SSE) response ran the MCP request loop; the streaming callback
  now re-applies the configured account.
- **Public remote deployments were rejected with "Forbidden: Invalid Host
  header"** ([#3611083](https://www.drupal.org/project/mcp_tools/issues/3611083),
  based on julien's patch). mcp/sdk >= 0.3 enables DNS-rebinding protection
  with a localhost-only allowlist. Hostnames extracted from the configured
  `allowed_origins` are now passed to the middleware. Add your public
  hostname or origin to the Origin allowlist in the remote settings.
- **Audit logger TypeError on list values**
  ([#3612659](https://www.drupal.org/project/mcp_tools/issues/3612659)).
  Integer array keys crashed `sanitizeDetails()` under strict types.

### Added

- **`entity_reference_revisions` field support with Layout Paragraphs
  awareness** ([#3611085](https://www.drupal.org/project/mcp_tools/issues/3611085),
  patch by julien). Content tools can create paragraphs inline (items with a
  `type` key), preserve `behavior_settings`, and resolve `parent_ref`
  aliases between sibling paragraphs to real UUIDs. Plain
  `['target_id' => ...]` references keep working unchanged.

## [1.0.0-beta14] - 2026-06-12

### Fixed

- **PHP 8.4 `date()` TypeError on database-sourced timestamps.** Timestamps
  read from database queries arrive as strings, which PHP 8.4's `date()`
  rejects, breaking tools across the analysis, watchdog, cron, user and other
  services (47 call sites in 17 files). The timestamp argument is now cast to
  int. Affects all sites on PHP 8.4 / Drupal 12.

## [1.0.0-beta13] - 2026-06-12

### Added

- **Drupal AI ecosystem integration** (`mcp_tools_ai`, optional): exposes
  MCP Tools' Tool API tools to [drupal/ai](https://www.drupal.org/project/ai)
  and [AI Agents](https://www.drupal.org/project/ai_agents) as native Function
  Calls, so in-site AI agents can use the same library MCP clients use. Curated
  by operation (read-only by default; write/trigger opt-in) and configurable at
  `/admin/config/services/mcp-tools/ai`.

### Note

- Includes everything from the unreleased beta8 to beta12 line: the `/_mcp_tools`
  route-level access check (#3587523), mcp/sdk 0.3 to 0.6 support (#3589053),
  Drupal 12 compatibility, and a fully restored CI/release pipeline.

## [1.0.0-beta4] - 2026-02-25

### Fixed

- **ApiKeyManagerTest failures on Drupal 11**: The beta3 frozen REQUEST_TIME fix changed `DrupalClock::now()` to use `getCurrentTime()`, but the test only mocked `getRequestTime()`, causing 4 failures on Drupal 11
- **CI dependency resolution**: Consolidated `composer require` steps with `-W` flag to resolve transitive conflicts between `mcp/sdk` and Drupal core packages

## [1.0.0-beta3] - 2026-02-25

### Fixed

- **Frozen timestamps in server mode**: `getRequestTime()` returns the process start time in long-running `drush mcp-tools:serve` sessions, causing all entities to share the same timestamp. Replaced with `getCurrentTime()` across 7 services: ContentService, MediaService, BatchService, TaxonomyManagementService, ModerationService, SchedulerService, and DrupalClock ([#3575317](https://www.drupal.org/project/issues/mcp_tools/3575317), reported by [guillaumeg](https://www.drupal.org/u/guillaumeg))

## [1.0.0-beta2] - 2026-02-06

### Changed

- Bump dependencies: `mcp-error-codes ^1.2`, `mcp-schema-builder ^1.1`, `mcp-tool-gateway ^1.1`
- Refactor DefaultToolErrorHandler to use McpError fluent builder
- Migrate all module services from hardcoded error strings to `ErrorCode::*` constants
- Fix list schema rejecting complex objects in batch tools

### Removed

- Remove dev-only `DRUPAL_ORG_DESCRIPTION.html` from public release

## [1.0.0-beta1] - 2026-01-09

### Added

- **DrupalToolProvider**: New adapter implementing `ToolProviderInterface` from mcp-tool-gateway for standardized tool discovery and execution patterns
- **Full MCP PHP ecosystem integration**: Now leverages 5 standalone Composer packages:
  - `code-wheel/mcp-error-codes: ^1.2` - ErrorCode constants + McpError fluent builder
  - `code-wheel/mcp-schema-builder: ^1.1` - TypeMapper, SchemaValidator, McpSchema presets
  - `code-wheel/mcp-tool-gateway: ^1.1` - ToolProviderInterface, middleware pipeline
  - `code-wheel/mcp-http-security: ^1.0` - API key validation, IP allowlist, scopes
  - `code-wheel/mcp-events: ^2.0` - Tool execution events

### Changed

- **DefaultToolErrorHandler**: Refactored to use `McpError` fluent builder for cleaner, more maintainable error responses
- **ErrorCode standardization**: All 24+ service files now use `ErrorCode::*` constants instead of hardcoded strings
- **ToolApiGateway**: Now uses DrupalToolProvider internally for consistent tool discovery

### Developer Experience

- **223 tools** across 35 submodules (up from 154)
- **741 unit tests** passing on Drupal 11 + PHP 8.4
- **Full CI pipeline** with Drupal 10.3 and 11.0 matrix testing

## [1.0.0-alpha26] - 2026-01-09

### Added

- **New standalone packages** for the PHP MCP ecosystem:
  - [code-wheel/mcp-error-codes](https://github.com/code-wheel/mcp-error-codes) v1.1 - Standardized error codes with helper methods
  - [code-wheel/mcp-events](https://github.com/code-wheel/mcp-events) v2.1 - Tool execution events with JsonSerializable support
- **Service interfaces**: Added `AccessManagerInterface`, `AuditLoggerInterface`, `RateLimiterInterface` for better testability
- **MenuManagementService**: Renamed from MenuService with proper interface
- **TaxonomyManagementService**: Renamed from TaxonomyService (in mcp_tools_structure) with proper interface

### Changed

- **External package dependencies**: Now uses external Composer packages instead of bundled code:
  - `code-wheel/mcp-error-codes: ^1.1` - Error code constants
  - `code-wheel/mcp-events: ^2.0` - Tool execution events (decoupled from mcp/sdk)
- **Service architecture**: Core services now implement interfaces for dependency injection
- **TemplateService**: Refactored for cleaner architecture with ComponentFactory
- **WriteAccessTrait**: Improved dry-run handling and confirmation flow

### Removed

- **Bundled event classes**: Removed `src/Mcp/Event/Tool*Event.php` (now in external package)
- **Duplicate services**: Removed duplicate TaxonomyService from mcp_tools_structure (uses core TaxonomyService)

### Fixed

- **McpToolsRemoteController**: Improved error handling and response formatting
- **SchedulerService**: Fixed service injection and method signatures

## [1.0.0-alpha25] - 2026-01-08

### Added

- **`mcp_tools_jsonapi` submodule**: Generic entity CRUD via JSON:API (6 new tools)
  - `mcp_jsonapi_discover_types` - Discover all available entity types/bundles
  - `mcp_jsonapi_get_entity` - Retrieve entity by UUID
  - `mcp_jsonapi_list_entities` - List entities with filtering and pagination
  - `mcp_jsonapi_create_entity` - Create any entity type
  - `mcp_jsonapi_update_entity` - Update entity by UUID
  - `mcp_jsonapi_delete_entity` - Delete entity by UUID
  - Configurable allowlist/blocklist for entity types
  - Security: user, shortcut, shortcut_set always blocked
  - Settings form at `/admin/config/services/mcp-tools/jsonapi`
- **`mcp_search_api_search` tool**: Search content via Search API indexes with keywords, filters, and pagination (added to `mcp_tools_search_api`)
- **`mcp:dev-profile` command**: One-command setup for development - applies development preset and enables recommended submodules
- **Grouped submodule display**: Status page and `mcp:status` now show all 35 submodules grouped by category (core-only, contrib-dependent, infrastructure)

### Security

- **UserService**: Added admin role protection to `blockUser()` - users with administrator role cannot be blocked via MCP
- **UserService**: Added input validation (username max 60 chars, email max 254 chars, email format validation)
- **RoleService**: Expanded `DANGEROUS_PERMISSIONS` from 10 to 19 entries including `administer blocks`, `administer views`, `create url aliases`
- **MenuService**: Enhanced URI validation to decode URL-encoded characters and prevent bypass attempts (e.g., `%6Aavascript:`)

### Fixed

- **ContentTypeService**: Fixed critical infinite recursion bug in `getEntityFieldManager()` that called itself instead of the service container
- **TaxonomyService**: Fixed N+1 query issues with new `getTermCountsByVocabulary()` and `batchLoadParents()` methods
- **mcp:status**: Tool counts now queried dynamically instead of hardcoded

### Changed

- **Bloat cleanup**: Removed Policy engine, Component system, telemetry module, workflows module, and example module
- **Config cleanup**: Removed `policy` section from `mcp_tools.settings.yml` and schema
- **Documentation**: Removed WordPress references, updated tool counts, removed COMPONENTS.md
- **Lifecycle consistency**: Added `lifecycle: experimental` to 9 submodules missing it
- **Package standardization**: Standardized `package: MCP Tools` across all submodules
- **Test updates**: Updated ToolSchemaKernelTest tool count (156 → 154), removed deleted modules from test lists

## [1.0.0-alpha24] - 2026-01-08

### Changed

- **Execution user configuration** for remote HTTP endpoint:
  - Added "Use site admin (uid 1)" checkbox for simple development setup
  - Added "Create MCP Executor Account" button to create dedicated service user/role
  - Removed automatic user creation on module install (now user-initiated)
  - Removed runtime block on uid 1 execution (now allowed via checkbox)
- Updated documentation to reflect execution user options

### Fixed

- Release workflow now installs `mcp-http-security` package before tests

## [1.0.0-alpha23] - 2026-01-08

### Fixed

- **Restored 4 unit tests** that were incorrectly marked as testing debt:
  - `RedirectServiceTest` - fixed assertion to match actual API (success=true, found=false)
  - `ContentTypeServiceTest` - fixed with proper DI for EntityFieldManagerInterface
  - `FieldServiceTest` - updated for new addField() signature and getFieldTypes() format
  - `WebformServiceTest` - fixed method names (listSubmissions→getSubmissions), removed dead tests
- `ContentTypeService` now uses proper dependency injection instead of static `\Drupal::service()` calls

## [1.0.0-alpha22] - 2026-01-07

### Added

- **New standalone package**: [code-wheel/mcp-http-security](https://github.com/code-wheel/mcp-http-security) extracted for the PHP MCP ecosystem
  - API key management with secure hashing (SHA-256 + pepper)
  - IP allowlisting with CIDR support (IPv4/IPv6)
  - Origin/hostname allowlisting with wildcard subdomains
  - PSR-15 SecurityMiddleware for any PHP framework
  - Multiple storage backends: Array, File, PDO
- **Drupal adapters** for the extracted package:
  - `DrupalStateStorage` - bridges Drupal State API to StorageInterface
  - `DrupalClock` - bridges Drupal TimeInterface to PSR-20 ClockInterface

### Changed

- `mcp_tools_remote` now delegates to `code-wheel/mcp-http-security` package
- Backward compatible: existing API keys continue to work unchanged
- Cleaner architecture with proper separation of concerns

### Dependencies

- Added `code-wheel/mcp-http-security: ^1.0` requirement

## [1.0.0-alpha21] - 2026-01-07

### Added

- **100% service test coverage**: All 48 services now have unit or kernel tests
  - New kernel tests for contrib-dependent services: EntityClone, Metatag, Pathauto, Scheduler, SearchApi, Sitemap, UltimateCron
  - Extended StructureServicesKernelTest with TaxonomyService coverage
  - Added kernel tests for Redirect, Webform services
  - ToolSchemaKernelTest expanded with MCP contract validations
- **Admin UI improvements**:
  - Permissions tab showing tool access by scope/category
  - Remote settings tab for HTTP endpoint configuration
- **Docker development environment**: `docker-compose.yml` + setup scripts for contributors
- **Strategic roadmap**: Community-driven roadmap items for post-adoption phase

### Fixed

- `date()` type errors in AnalyzePerformance and other analysis tools
- Unit tests no longer require contrib module dependencies

### Changed

- Clarified contrib module extraction plans (separate module, not submodule)

## [1.0.0-alpha20] - 2026-01-04

### Added

- **Configuration mode presets**: Development, Staging, Production modes with sensible defaults
  - Development: Full access, no rate limiting
  - Staging: Config-only mode, rate limited, audit logging
  - Production: Read-only mode, strict limits, full audit
- **Compound operations** in `mcp_tools_structure`:
  - `mcp_structure_scaffold_content_type` - Create content type + fields in one call
  - `mcp_structure_setup_taxonomy` - Create vocabulary + terms with hierarchy
- **Text format tools** in base module:
  - `mcp_list_text_formats` - List available text formats
  - `mcp_get_text_format` - Get format details including allowed HTML
- **Architecture documentation**: New `docs/ARCHITECTURE.md` with design patterns, security model

### Changed

- **idempotentHint** now set for read operations (TRUE for safe-to-retry ops)
- ROADMAP.md updated with completed P1 items

## [1.0.0-alpha19] - 2026-01-04

### Added

- **6 new schema discovery tools** in `mcp_tools_structure` for AI introspection:
  - `mcp_structure_list_content_types` - List all content types with field counts
  - `mcp_structure_get_content_type` - Get full field schema with types, cardinality, and allowed values
  - `mcp_structure_list_vocabularies` - List all vocabularies with term counts
  - `mcp_structure_get_vocabulary` - Get vocabulary details with terms and hierarchy
  - `mcp_structure_list_roles` - List all roles with permission/user counts
  - `mcp_structure_get_role_permissions` - Get permissions grouped by provider module
- **`destructive: TRUE` flag** added to 6 more tools: DisableTheme, DisableView, DisableJob, DisableLayoutBuilder, CancelSchedule, RevokePermissions (38 total destructive tools)
- **Remediation hints** added to 32 error messages across 12 services, guiding Claude to the correct discovery tools

### Changed

- **181 tool files updated** with rich, meaningful descriptions for all inputs and outputs
- All empty `TranslatableMarkup('')` entries replaced with helpful descriptions explaining:
  - Expected formats and valid values
  - Field type documentation (entity_reference, text_with_summary, etc.)
  - When to use each tool and relationships between tools
- ROADMAP.md cleaned up and simplified, removing completed phases

### Fixed

- Error messages now consistently reference discovery tools (e.g., "Content type 'blog' not found. Use mcp_structure_list_content_types to see available types.")

## [1.0.0-alpha18] - 2026-01-04

### Added

- Expanded unit test coverage for analysis/config/templates/batch/migration services to improve reliability and raise overall coverage.

### Changed

- Batch and migration operations now create entities via injected storages (instead of static `::create()` calls) to improve testability and consistency.

### Fixed

- Template application now logs audit events with the correct parameters (avoids runtime errors when audit logging is enabled).

## [1.0.0-alpha17] - 2026-01-04

### Added

- Optional Origin/Host allowlist for the remote HTTP endpoint (`mcp_tools_remote.settings.allowed_origins`) as defense-in-depth against DNS rebinding.
- JS MCP SDK STDIO smoke test (`scripts/mcp_js_sdk_compat.mjs`, in the development repository) wired into CI to catch strict-client schema regressions early.
- HTTP transport E2E coverage for Origin/Host allowlist behavior.

## [1.0.0-alpha16] - 2026-01-04

### Added

- Regression coverage for tools with no inputs to ensure MCP JSON Schemas encode empty `properties` as `{}`.

### Changed

- STDIO usage docs/examples now include `--uid` and recommend a dedicated execution user for shared environments.

### Fixed

- Tools with no inputs now return an MCP `inputSchema.properties` value that encodes as an object (`{}`), improving compatibility with strict MCP clients (Codex/Claude Code).

## [1.0.0-alpha15] - 2026-01-04

### Added

- DrupalCI (`.gitlab-ci.yml`) configuration to test across a broader core/PHP matrix.
- `drush mcp-tools:remote-setup` to create a dedicated remote execution user/role and configure `mcp_tools_remote.settings.uid`.
- Expanded config preview support: role create/delete, grant/revoke permissions, delete content type, and delete field preview operations.
- `DRUPALCI.md` and local testing notes to make CI failures easier to triage.

### Changed

- Audit logs now include a per-tool-call correlation ID, transport, client identifier, and active scopes.
- Status page now shows the remote HTTP endpoint (when enabled) and warns on risky remote settings (uid 1, empty allowlist, include-all-tools).
- CI "full tool registration" now validates schema conversion for all tools (not just registration count).

### Fixed

- STDIO E2E sets a known baseline for read-only/config-only so local reruns are deterministic.

## [1.0.0-alpha14] - 2026-01-04

### Changed

- Remote HTTP transport now refuses to execute as uid 1 (runtime enforcement, not just UI validation).
- HTTP transport E2E now validates IP allowlist enforcement and runs as a dedicated service user with only the required `mcp_tools use …` permissions.
- Drupal.org description and README now highlight read-only default scopes and include recommended starter bundles.

## [1.0.0-alpha13] - 2026-01-04

### Added

- Remote HTTP hardening: optional IP allowlist (`mcp_tools_remote.settings.allowed_ips`) and API key TTL support (`drush mcp-tools:remote-key-create --ttl=...`).
- Kernel coverage to ensure all core tool definitions convert cleanly to MCP tool annotations + JSON schemas.
- HTTP transport E2E now validates config-only mode (config writes allowed, ops writes denied).

### Changed

- Default connection scopes are now read-only by default (`access.default_scopes: [read]`).
- Admin-scope tools are now declared as `ToolOperation::Trigger` so they can be gated by admin scope at the Tool API access layer (recipes/templates/config export).
- Rate limiting now ignores the client-provided `X-MCP-Client-Id` header by default; opt-in via `rate_limiting.trust_client_id_header`.

## [1.0.0-alpha12] - 2026-01-03

### Added

- MCP-scoped config-change tracking via a tool-call context and a `config.save/delete/rename` subscriber (enables `mcp_config_mcp_changes` to reflect real tool activity).
- Unit/kernel coverage for previously untested core services: Analysis (broken links), Recipes, and Structure (content types + fields).
- `codecov.yml` to enforce high patch coverage while overall coverage ramps up.

### Changed

- `mcp_analysis_broken_links` adds an optional `base_url` input for STDIO/CLI usage.
- Broken-link scanner now enforces the `allowed_hosts` allowlist and blocks redirects to non-allowlisted hosts.
- CI no longer runs Drupal 11 on PHP 8.3 (Composer now requires PHP 8.4+ for current Drupal 11 releases).

## [1.0.0-alpha11] - 2026-01-03

### Added

- Additional unit coverage for Tool API access gating, cron/cache/image styles, and moderation services.

### Changed

- Refactored multiple services to use dependency injection (improves testability and reduces static `\Drupal::*` usage).
- Entity creation in write services now uses storage `->create()` instead of static entity `::create()` helpers.

### Fixed

- Cron job discovery now uses `ModuleHandlerInterface::invokeAllWith()` (prevents calling a non-existent `getImplementations()` method).
- `mcp_tools_recipes` now registers `logger.channel.mcp_tools_recipes` so the service container compiles cleanly in kernel tests.

## [1.0.0-alpha10] - 2026-01-03

### Added

- Tool metadata lint test to prevent read/write operation regressions.
- Kernel coverage for config-only mode gating by write kind.

### Fixed

- `mcp_upload_file` now correctly declares a write operation (requires write scope).
- Status page now shows config-only mode status.

## [1.0.0-alpha9] - 2026-01-03

### Added

- Config-only mode (restrict write tools to configuration changes) with configurable allowed write kinds.

### Fixed

- Corrected multiple Tool API operation declarations so write tools are not incorrectly exposed as read operations.

### Security

- Enforced correct write-scope gating for tools that mutate configuration or operational state (e.g., block placement, pathauto alias generation, Search API indexing).

## [1.0.0-alpha8] - 2026-01-03

### Added

- Unit coverage for schema conversion, error formatting, config management previews/exports, and remote controller failure paths.
- Additional unit coverage for batch/migration helpers and watchdog message formatting.

### Changed

- Code coverage job now runs unit + kernel + functional suites and excludes contrib-dependent submodules (unless their dependencies are installed).
- Release workflow now runs submodule unit/kernel/functional tests (not just base module tests).

### Security

- Base64 uploads are capped and block dangerous executable extensions by default.
- Serialized watchdog/metatag parsing now enforces size limits to prevent memory exhaustion.

## [1.0.0-alpha7] - 2026-01-03

### Added

- End-to-end MCP transport checks (STDIO + HTTP) wired into CI and release workflows.

### Fixed

- `drush mcp-tools:serve` no longer writes human output to STDOUT (prevents corrupting the STDIO JSON-RPC stream).
- `mcp_tools_remote` HTTP transport now uses a persistent session store (prevents 404 "session not found" after `initialize`).
- Drush command registration moved to per-submodule `drush.services.yml` files (avoids runtime dependency on Drush and fixes command discovery).
- Tool execution output handling now tolerates incomplete Tool API output contexts (prevents MCP tool calls failing with "provided context ... is not valid").

## [1.0.0-alpha6] - 2026-01-03

### Added

- Unit coverage for `TemplateService` and `WebhookNotifier` (signature + redaction + SSRF blocking).

### Fixed

- Functional UI tests now grant `access administration pages` and assert anonymous access denial robustly across login/403 configurations.
- CI now installs Drupal dev dependencies with `--with-all-dependencies` to avoid Drupal 11 Composer lock conflicts (e.g. `sebastian/diff` vs PHPUnit).

## [1.0.0-alpha5] - 2026-01-03

### Added

- `mcp_tools_mcp_server` optional bridge submodule (depends on `drupal/mcp_server`) with a Drush sync command to generate MCP Server tool configs for MCP Tools.

## [1.0.0-alpha4] - 2026-01-03

### Added

- `mcp_tools_stdio` submodule to run an MCP server over STDIO via Drush (`drush mcp-tools:serve`).
- `mcp_tools_remote` submodule to expose an HTTP MCP endpoint at `/_mcp_tools` using API key authentication.
- MCP server bridge classes for exposing Tool API tools via the official `mcp/sdk`.
- Unit test to ensure every tool category has a corresponding permission, plus unit coverage for remote API key management.

### Fixed

- Added missing `mcp_tools use {category}` permissions so non-uid1 roles can be granted access to all tool categories.

## [1.0.0-alpha3] - 2026-01-03

### Added

- Kernel smoke coverage to instantiate all core tools (144) and ensure `access()` never throws.

### Changed

- CI tool registration check now enforces a minimum of 144 MCP Tools tools (core-only install).

### Fixed

- `SystemStatusService` no longer references non-existent `SystemManager::REQUIREMENT_INFO` (Drupal 10/11).

## [1.0.0-alpha2] - 2026-01-03

### Added

- Tool API plugin implementations for all MCP Tools (205 tools) using PHP attributes (`#[Tool(...)]`) and `Plugin/tool/Tool` discovery.
- `Drupal\\mcp_tools\\Tool\\McpToolsToolBase` wrapper to adapt legacy MCP Tools responses into Tool API `ExecutableResult` objects and enforce category permissions + MCP scopes.
- Access configuration hardening: `access.allowed_scopes` plus trust toggles for reading scopes from headers, query params, and environment variables.
- Webhook host allowlist via `webhooks.allowed_hosts`.
- Read-operation rate limiting helpers and expanded kernel coverage.
- Kernel coverage for Tool API discovery/registration.

### Changed

- Minimum requirements: Drupal `^10.3 || ^11`, PHP `>=8.3`.
- MCP Server is optional (only required when exposing tools over MCP).

### Fixed

- Drupal 11 / Symfony 7 test compatibility and Tool API listing compatibility.

### Security

- Scope override values are intersected with `access.allowed_scopes` to prevent accidental privilege escalation via scope injection.
- Configuration analysis and audit logging redact sensitive values by default.

## [1.0.0-alpha1] - 2025-01-02

### Added

#### Core Module (mcp_tools) - 23 read-only tools
- **Site Health:** GetSiteStatus, GetSystemStatus, CheckSecurityUpdates, CheckCronStatus, AnalyzeWatchdog, GetQueueStatus, GetFileSystemStatus
- **Content:** ListContentTypes, GetRecentContent, SearchContent, GetVocabularies, GetTerms, GetFiles, FindOrphanedFiles
- **Configuration:** GetConfigStatus, GetConfig, ListConfig
- **Users:** GetRoles, GetUsers, GetPermissions
- **Structure:** GetMenus, GetMenuTree

#### Core Services
- **AccessManager** - Three-layer access control (module-based, global read-only mode, connection scopes)
- **RateLimiter** - Per-client, per-operation-type rate limiting with configurable limits
- **AuditLogger** - Operation logging with sensitive data redaction
- **WebhookNotifier** - HMAC-signed webhook notifications for external systems

#### Admin UI
- Settings form at `/admin/config/services/mcp-tools`
- Status page at `/admin/config/services/mcp-tools/status`
- Configurable access control, rate limiting, and webhook settings

#### Write/Analysis Submodules - 182 tools across 29 submodules

| Submodule | Tools | Description |
|-----------|-------|-------------|
| **mcp_tools_content** | 4 | Content CRUD (create, update, delete, publish) |
| **mcp_tools_structure** | 12 | Content types, fields, taxonomy, roles, permissions |
| **mcp_tools_users** | 5 | User management (create, update, block, roles) |
| **mcp_tools_menus** | 5 | Menu management (menus and links) |
| **mcp_tools_views** | 6 | Views creation and management |
| **mcp_tools_blocks** | 5 | Block placement and configuration |
| **mcp_tools_media** | 6 | Media types, uploads, entities |
| **mcp_tools_webform** | 7 | Webform creation and submissions |
| **mcp_tools_theme** | 8 | Theme settings and management |
| **mcp_tools_layout_builder** | 9 | Layout Builder sections and blocks |
| **mcp_tools_recipes** | 6 | Drupal Recipes (10.3+) |
| **mcp_tools_config** | 5 | Configuration export and tracking |
| **mcp_tools_paragraphs** | 6 | Paragraphs type and field management |
| **mcp_tools_moderation** | 6 | Content Moderation workflows and states |
| **mcp_tools_scheduler** | 5 | Scheduled publish/unpublish (contrib) |
| **mcp_tools_metatag** | 5 | SEO meta tags management (contrib) |
| **mcp_tools_image_styles** | 7 | Image styles and effects |
| **mcp_tools_cache** | 6 | Cache management and invalidation |
| **mcp_tools_cron** | 5 | Cron execution and queue processing |
| **mcp_tools_ultimate_cron** | 6 | Ultimate Cron job management (contrib) |
| **mcp_tools_pathauto** | 6 | URL alias patterns (contrib) |
| **mcp_tools_redirect** | 7 | URL redirects (contrib) |
| **mcp_tools_sitemap** | 7 | XML sitemap management (contrib) |
| **mcp_tools_search_api** | 8 | Search API index management (contrib) |
| **mcp_tools_entity_clone** | 4 | Entity cloning (contrib) |
| **mcp_tools_analysis** | 8 | Site analysis (SEO, a11y, security, performance) |
| **mcp_tools_batch** | 6 | Bulk operations (create, update, delete, publish) |
| **mcp_tools_templates** | 5 | Site templates (blog, portfolio, business, docs) |
| **mcp_tools_migration** | 7 | Content import/export (CSV, JSON) |

### Security

- **Three-layer access control** - Modules, global toggle, connection scopes
- **Rate limiting** - Configurable per-minute/hour limits by operation type (now includes admin operations)
- **Audit logging** - All operations logged with user info
- **SSRF protection** - Webhook URLs validated against private IPs and cloud metadata services
- **Role escalation protection** - Pattern-based blocking of admin/super roles
- **Import field protection** - Protected fields (uid, nid, moderation_state, etc.) cannot be set via import
- **Menu URI validation** - Strict scheme whitelist prevents javascript:/data: XSS attacks
- **Secure session identification** - Rate limiter uses system-level identifiers resistant to spoofing
- **Sensitive data redaction** - Passwords and secrets never logged or sent
- **Protected entities** - uid 1, administrator role, system menus, core views
- **Dangerous permissions blocked** - Cannot grant admin permissions via MCP
- **Webhook signatures** - HMAC-SHA256 signed webhook payloads

### Testing

- Unit tests for AccessManager, RateLimiter, AuditLogger
- Kernel tests for access control and rate limiting integration
- Security-focused tests for bypass prevention

---

## Tool Count Summary

| Category | Tools |
|----------|-------|
| Base module (read-only) | 22 |
| mcp_tools_content | 4 |
| mcp_tools_structure | 12 |
| mcp_tools_users | 5 |
| mcp_tools_menus | 5 |
| mcp_tools_views | 6 |
| mcp_tools_blocks | 5 |
| mcp_tools_media | 6 |
| mcp_tools_webform | 7 |
| mcp_tools_theme | 8 |
| mcp_tools_layout_builder | 9 |
| mcp_tools_recipes | 6 |
| mcp_tools_config | 5 |
| mcp_tools_paragraphs | 6 |
| mcp_tools_moderation | 6 |
| mcp_tools_scheduler | 5 |
| mcp_tools_metatag | 5 |
| mcp_tools_image_styles | 7 |
| mcp_tools_cache | 6 |
| mcp_tools_cron | 5 |
| mcp_tools_ultimate_cron | 6 |
| mcp_tools_pathauto | 6 |
| mcp_tools_redirect | 7 |
| mcp_tools_sitemap | 7 |
| mcp_tools_search_api | 8 |
| mcp_tools_entity_clone | 4 |
| mcp_tools_analysis | 8 |
| mcp_tools_batch | 6 |
| mcp_tools_templates | 5 |
| mcp_tools_migration | 7 |
| **Total** | **205** |
