# Tool reference

expmcp 0.3.1 has **47 native tools**: 37 read-only (one of them, `exp_content_job`,
hybrid like `exp_trash`) and 10 write tools that exist only when the write gate is
open (see [security.md](security.md#the-write-gate)). Where the extension expservices
is active and `[Services] Enabled=true`, it adds **one generated tool per remote
service** (`exp_svc_<domain>_<method>`; 838 read and 305 write services on a full
Exponential 6 installation), see [Generated service tools](#generated-service-tools)
and [services.md](services.md). Which of them a server registers is chosen by a
**tool profile** ([profiles.md](profiles.md)); the default profile `core` registers
the 28 tools of 0.2.0 and tier 1.

This page describes each native tool: what it answers, its input schema, what it
returns and how it reports errors.

The schemas below are the ones the server sends in its `tools/list` answer.
You can print them yourself at any time:

```bash
./console ext:expmcp:tools -s <siteaccess> --json              # every tool, write tools marked
./console ext:expmcp:tools -s <siteaccess> --name=exp_fetch     # one tool, full description
./console ext:expmcp:tools -s <siteaccess> --profiles           # the profiles and their tool counts
./console ext:expmcp:tools -s <siteaccess> --profile=all --active   # what a profile registers, and why
```

**Old names.** Up to 0.2.0 the tools were called `ez_*` (`ez_system_info`,
`ez_ini_resolve`, ...). While `expmcp.ini [Compatibility] LegacyToolNames` is
enabled (the default), each of the 18 tools of 0.2.0 is registered under its old name as well,
described as deprecated; a call through an old name gives the same result and
a second text item naming the new tool. See [upgrading.md](upgrading.md).

## Conventions shared by all tools

**Result envelope.** Every tool answers with one MCP `text` content item whose
text is a JSON object (pretty printed). Clients that show raw results display
that JSON; `ext:expmcp:call` and the admin console decode it for you.

```json
{
    "jsonrpc": "2.0",
    "id": 3,
    "result": {
        "content": [ { "type": "text", "text": "{\n    \"error\": \"No content class with identifier 'no_such_class'.\", ... }" } ],
        "isError": false
    }
}
```

**Errors are data.** An ordinary failure (unknown class, missing argument,
refused permission, a confirmation that is still required) is returned as a
normal result with an `error` key, usually with a `hint` or a list of valid
values (`available`, `available_blocks`, `available_settings`, ...). `isError`
stays `false`, so the agent can read the message and correct its call. Only a
schema violation or an exception the tool does not handle comes back as an
MCP error.

**Limits.** List-style tools clamp `limit` to `[ToolSettings] DefaultLimit`
(default 25, used when `limit` is missing or `<= 0`) and `MaxLimit` (default
200). They report `total` separately from what they returned, plus
`truncated` or `has_more`.

**Paths** in results are relative to the installation root.

**Siteaccess.** Every tool runs on the siteaccess the server was started
with (`--siteaccess`), and every call re-checks that it is on
`[Security] AllowedSiteAccesses`. The one exception is `exp_ini_resolve`,
whose optional `siteaccess` argument resolves for another siteaccess; the
allowlist is then checked against that one.

**Contract.** Which tools exist, whether each is read-only or write, and
their required arguments are fixed in `tests/acceptance-cases.json`. The
self-test (`tests/probe_stdio.php`, `ext:expmcp:selftest`, Setup > MCP >
Self-test) fails when the server registers a tool the contract does not
name, or misses one it does.

**Output discipline.** Each call runs with stdout captured; anything the
kernel prints is written to the log as `Stray output during tool call`
instead of corrupting the stdio stream.

**In-process bridge.** Ten read tools are declared bridge-safe
(`bridgeSafe()` of their class): `exp_access_check`, `exp_class_describe`,
`exp_class_list`, `exp_content_get`, `exp_content_meta`, `exp_content_query`,
`exp_content_relations`, `exp_content_versions`, `exp_search` and `exp_url`.
Another extension can call them in its own process through `expMcpBridge`, as
the current user and limited to what he may read; each of their sections
below says what bridge mode changes. Every other tool is refused there. The
servers are not affected. See [bridge.md](bridge.md).

**Empty schemas.** `exp_system_info` and `exp_autoload_regen` take no
arguments. Their schema is sent as `{"type":"object","properties":[],"additionalProperties":false}`;
call them with `{}`.

## Read-only tools

| Tool | Answers |
|---|---|
| [`exp_system_info`](#exp_system_info) | Siteaccesses, active extensions, database, versions, write state |
| [`exp_ini_resolve`](#exp_ini_resolve) | The merged value of an INI setting and the file each value came from |
| [`exp_template_resolve`](#exp_template_resolve) | Which `.tpl` renders, which paths were tried, which override wins |
| [`exp_class_list`](#exp_class_list) | Which content classes exist |
| [`exp_class_describe`](#exp_class_describe) | The attribute layout of one class |
| [`exp_content_query`](#exp_content_query) | Which nodes exist below a node |
| [`exp_content_get`](#exp_content_get) | The full data map of one object |
| [`exp_fetch`](#exp_fetch) | What template fetch functions exist and what they return |
| [`exp_solr_query`](#exp_solr_query) | What is in the Solr index |
| [`exp_log_tail`](#exp_log_tail) | What the system logged under `var/log` |
| [`exp_role_describe`](#exp_role_describe) | Roles, policies and the effective access of an account |
| [`exp_trash`](#exp_trash) | What is in the trash (restore and purge need write access) |
| [`exp_user_get`](#exp_user_get) | One account: email, enabled state, groups, roles, hash type (never the hash) |
| [`exp_content_versions`](#exp_content_versions) | The versions of an object, one version's values, drafts and pending versions |
| [`exp_content_relations`](#exp_content_relations) | Where an object lives in the tree, what it relates to, what relates to it |
| [`exp_url`](#exp_url) | Where a path leads, the aliases of a node, wildcards, external links |
| [`exp_content_meta`](#exp_content_meta) | Sections, object states, languages, tags, and where one object stands |
| [`exp_siteaccess`](#exp_siteaccess) | The siteaccesses, the settings of one, which one an address reaches |
| [`exp_access_check`](#exp_access_check) | Whether a user may read/edit/remove ... content, and which limitation refuses it |
| [`exp_module`](#exp_module) | The modules, their views and the policy functions a role grants |
| [`exp_extension`](#exp_extension) | The active extensions in load order, and what one of them ships |
| [`exp_cache_info`](#exp_cache_info) | The caches, their size on disk, OPcache and APCu state |
| [`exp_search`](#exp_search) | The site search, as [Services] ServiceUserLogin sees it |
| [`exp_workflow`](#exp_workflow) | Workflows, triggers, processes, pending actions, collaboration, the publishing queue |
| [`exp_cronjob`](#exp_cronjob) | Cronjob parts and their scripts, the last runs, stale content jobs |
| [`exp_catalog`](#exp_catalog) | Datatypes, template operators and functions, workflow event types, image aliases, policy limitations |
| [`exp_template_inspect`](#exp_template_inspect) | Template overrides, a syntax check of a template, the templates of a design |
| [`exp_render`](#exp_render) | A node or template rendered (off by default: `[Tools] Disabled[]`) |
| [`exp_db_schema`](#exp_db_schema) | Tables, one table as DDL text, the difference to the shipped schema |
| [`exp_system_check`](#exp_system_check) | Setup tests, file consistency, schema, translations, PHP |
| [`exp_audit`](#exp_audit) | The audit trail: recent events, one event, counts, chain state (personal data redacted) |
| [`exp_media`](#exp_media) | Image aliases and files of an object, missing binaries |
| [`exp_commerce`](#exp_commerce) | Orders, products, currencies, VAT (customer data redacted) |
| [`exp_info_collection`](#exp_info_collection) | Information collections: objects, counts, field identifiers (values hidden) |
| [`exp_service`](#exp_service) | The expservices domains, their services, and calls of read services |
| [`exp_inventory`](#exp_inventory) | Packages, RSS exports and imports, notification handlers, session counts |
| [`exp_content_job`](#exp_content_job) | Content jobs: list and status; cancel with write access |

### exp_system_info

Live runtime state of the installation, to ground assumptions before doing
anything else.

Input: none.

Output:

| Field | Type | Meaning |
|---|---|---|
| `active_siteaccess` | string | The siteaccess this server runs on |
| `available_siteaccesses` | string[] | `site.ini [SiteAccessSettings] AvailableSiteAccessList` |
| `allowed_siteaccesses` | string[] | `expmcp.ini [Security] AllowedSiteAccesses` |
| `write_enabled` | bool | Whether the write gate is open in this process |
| `legacy_tool_names` | bool | Whether the old `ez_*` names are registered too (`expmcp.ini [Compatibility] LegacyToolNames`) |
| `active_extensions` | string[] | `site.ini [ExtensionSettings] ActiveExtensions` |
| `database` | object | `implementation`, `database` (name), `connected` (bool), `error` if the connection failed |
| `versions` | object | `php`, `exponential` |
| `root_dir` | string | Absolute installation root |

### exp_ini_resolve

Resolves an INI setting the way the running siteaccess sees it (kernel
defaults, extensions, siteaccess and override directories merged) and says
which file every value came from.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `file` | string | yes | INI file name, e.g. `site.ini`, `override.ini`, `ezfind.ini`. Files an extension brings resolve as well |
| `block` | string | no | Section name. Omit to list the blocks of the file |
| `setting` | string | no | Setting name. Omit to get the whole block |
| `siteaccess` | string | no | Siteaccess to resolve for. Default: the one the server runs on. Must be on the allowlist and in `[SiteAccessSettings] AvailableSiteAccessList` |

Output, depending on what was given:

- only `file`: `file`, `siteaccess`, `blocks` (names).
- `file` + `block`: `file`, `siteaccess`, `block`, `settings` (name => description as below).
- `file` + `block` + `setting`: `file`, `siteaccess`, `block`, `setting` plus the description.

A setting is described as:

- scalar: `value`, `is_array: false`, `defined_in` (the file the winning value is in).
- array: `value`, `is_array: true`, `defined_in_files` (every file that
  contributed, in load order), `origins` (per placement record: `element`,
  `file`, and `value` when that index exists in the merged array; clamped to
  `DefaultLimit`, with `origins_truncated` when cut), and a `note` when the
  merged array and the placement records do not line up.

That `note` is deliberate. Placement records count every append in every
file, including the empty `Setting[]` line that resets an array, while the
merged value is the result after resets and overrides, so the two do not
correspond index by index. Use `defined_in_files` to see the contributing
layers. Example (an allowlist reset in a settings extension):

```json
"AllowedSiteAccesses": {
    "value": [ "admin", "editor" ],
    "is_array": true,
    "defined_in_files": [
        "extension/expmcp/settings/expmcp.ini.append.php",
        "extension/<settings extension>/settings/expmcp.ini.append.php"
    ],
    "origins": [ ... ],
    "note": "The merged value has 2 entries but 7 placement records exist; element indices do not correspond one to one. Use defined_in_files for the contributing layers."
}
```

Errors: a file that resolves to nothing (`error`, a `hint` that the
providing extension may not be active, and `searched`, the directories
looked in), unknown block (`available_blocks`), unknown setting
(`available_settings`), a siteaccess that is not in
`AvailableSiteAccessList` (`available_siteaccesses`).

Existence is decided by what the merge produced, not by `eZINI::exists()`,
so an INI that exists only as `*.ini.append.php` in an extension or
override directory (such as `expmcp.ini` itself) is found.

With `siteaccess`, the file is resolved through `eZSiteAccess::getIni()` on
instances of its own, so a call for one siteaccess cannot change what the
next call for another one sees; the self-test checks that by alternating
between two allowed siteaccesses.

### exp_template_resolve

Which template file actually renders a template path on this siteaccess,
which design bases were searched, and which `override.ini` entry wins for a
concrete case.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `template` | string | yes | Template path, e.g. `node/view/full.tpl`. Leading slash optional |
| `conditions` | object of strings | no | Override conditions, e.g. `{"class_identifier":"folder"}`. Omit to list the overrides |
| `limit` | integer | no | Maximum overrides and tried paths to list |

Output: `template`, `siteaccess`, `resolved` (file path or null),
`design_base`, `found` (bool), `design_bases` (search order), then

- when found: `tried_before_match` and `tried_before_match_total` (the
  places an override could have been put), `override_count`, and either
  - with `conditions`: `conditions`, `matching_override` (`override_name`,
    `conditions`, `match_file`, or null) and `effective_template`;
  - without: `overrides` (list of `override_name`, `conditions`,
    `match_file`), with `overrides_truncated` and a `hint` when cut;
- when not found: `tried`, `tried_total` and a `hint`.

Overrides are evaluated in declaration order and the first one whose
conditions are all satisfied wins. A condition you did not pass cannot
match.

### exp_class_list

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode class definitions are the same for every user and hold no content.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `filter` | string | no | Case-insensitive substring of identifier or name |
| `limit` | integer | no | Maximum classes |

Output: `total`, `returned`, `truncated`, `classes` (each `id`,
`identifier`, `name`, `is_container`).

### exp_class_describe

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode class definitions are the same for every user and hold no content.

The authoritative attribute layout of one class.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `identifier` | string | one of the two | Class identifier, e.g. `folder` |
| `id` | integer | one of the two | Numeric class id (wins when both are given) |

Output: `id`, `identifier`, `name`, `is_container`, `contentobject_name`
(naming pattern), `url_alias_name`, `always_available`, `attribute_count`,
`attributes` (each `id`, `identifier`, `name`, `datatype`, `is_required`,
`is_searchable`, `is_information_collector`, `can_translate`, `placement`).

Errors: neither argument given; unknown class (with a `hint` to use
`exp_class_list`).

### exp_content_query

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode the current user's content/read limitation applies to the rows and the total; hidden nodes count only where the siteaccess shows them (`site.ini [SiteAccessSettings] ShowHiddenNodes`).

Nodes below a node, filtered by class and depth. Hidden and invisible nodes
are included.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `parent_node_id` | integer | no | Root of the subtree. Default `2` (the content top level) |
| `class_identifier` | string[] | no | Only these classes |
| `depth` | integer | no | Maximum depth below the parent; `0` or omitted means unlimited |
| `limit` | integer | no | Maximum nodes |
| `offset` | integer | no | Rows to skip |

Output: `parent_node_id`, `total`, `returned`, `offset`, `limit`,
`has_more`, `nodes` (each `node_id`, `object_id`, `name`,
`class_identifier`, `path_string`, `depth`).

Error: the subtree could not be read (with a `hint` to check the node id).

#### Additions in 0.3.0

Five optional arguments; calls without them answer exactly as before.

| Argument | Type | Meaning |
|---|---|---|
| `sort_by` | string | A field and optional direction: `published desc`, `name`, `priority asc`, `modified desc`, `path`, `depth`, `section`, `class_identifier`, `class_name`, `node_id`, `contentobject_id`, or `attribute:<class>/<identifier> desc` |
| `attribute_filter` | array | Kernel attribute filter: `[attribute, operator, value]` triples, combined with AND, e.g. `[["folder/name", "like", "*news*"], ["published", ">", 1700000000]]` |
| `name_contains` | string | Only nodes whose name contains the text |
| `main_node_only` | bool | Only the main location of each object |
| `with_child_count` | bool | Adds `child_count` to each node |

An unknown sort field or a malformed filter entry is refused as data with
the valid choices.

### exp_content_get

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode only an object (or node) the current user may read; anything else is answered like a miss. The value of a user account attribute (`ezuser`: login, email, password hash) is `[redacted]` while `[Privacy] RedactPersonalData` is on.

One object with its whole data map.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `node_id` | integer | one of the three | Tree node id |
| `object_id` | integer | one of the three | Content object id |
| `remote_id` | string | one of the three | Content object remote id |
| `max_value_length` | integer | no | Truncate each value to this many characters. Default 2000 |

Precedence when several are given: `node_id`, then `object_id`, then
`remote_id`.

Output: `object_id`, `name`, `class_identifier`, `remote_id`,
`current_version`, `attributes` (each `identifier`, `datatype`, `value` as
the attribute's `toString()`), and either `node_id`, `path_string`, `depth`
(when looked up by node) or `main_node_id`. A truncated value ends in
`... [truncated, N chars total]`.

Errors: no identifier given; nothing found.

### exp_fetch

Introspects and runs template fetch functions (`fetch( module, function, hash(...) )`).

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `module` | string | no | e.g. `content`, `user`. Omit to list the modules that define fetches |
| `function` | string | no | Fetch name, e.g. `node`, `list`. Omit to list the module's fetches |
| `execute` | boolean | no | Run the fetch instead of describing it |
| `parameters` | object | no | Parameters for execution, keyed by name |
| `limit` | integer | no | Maximum result rows |

Output:

- no `module`: `modules`, `hint`.
- `module`: `module`, `functions` (each `name`, `operation_types`, `parameters` names).
- `module` + `function`: `module`, `function`, `operation_types`, `call_method`, `parameters` (full definitions).
- with `execute: true`: `module`, `function`, `result`. An array result is
  `type: "array"`, `total`, `returned`, `truncated`, `items`; anything else
  is `type` and `value`. Nodes and objects are summarised to their ids,
  name and class; other objects to their class and attribute names.

**Only fetches whose `operation_types` are all `read` are executed.** A
fetch with no declared operation types counts as not read-only. Missing
required parameters and exceptions from the fetch come back as `error`
alongside the description.

Fetch definitions are looked up in `kernel/<module>/function_definition.php`
and in `extension/<ext>/modules/<module>/function_definition.php` of every
active extension.

### exp_solr_query

A read-only query against the Solr core that ezfind uses.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `q` | string | yes | Solr query, e.g. `*:*` |
| `fq` | string[] | no | Filter queries |
| `fl` | string[] | no | Fields to return. Default `*` (all stored fields) |
| `sort` | string | no | e.g. `id asc` |
| `limit` | integer | no | Rows |
| `offset` | integer | no | Rows to skip |

Output: `server_uri` (`solr.ini [SolrBase] SearchServerURI`), `query` (the
parameters sent), `num_found`, `returned`, `offset`, `has_more`, `docs`.
String fields are cut at 1000 characters; numeric arrays longer than 32
entries (dense vectors) are replaced by `<vector, N dimensions>`.

`fl` defaults to `*` on purpose: without an explicit field list some
request handlers return documents with no fields, which reads as "found but
empty".

Errors (as data): ezfind not active for the siteaccess (`eZSolrBase` is
unavailable); Solr unreachable (`error`, `server_uri`, `hint`, `query`).

### exp_log_tail

The end of a log file under `var/log`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `file` | string | no | File name relative to `var/log`, e.g. `error.log`. Omit to list files |
| `lines` | integer | no | Trailing lines. Default 50, at most 1000 |
| `contains` | string | no | Only lines containing this text (case-insensitive) |

Output:

- no `file`: `log_dir`, `files` (each `name`, `size`, `modified`), newest first.
- with `file`: `file`, `size`, `modified`, `filter`, `returned`, `lines`
  (each cut at 1000 characters).

The path is resolved and must still lie inside `var/log`, so a name like
`../../settings/override/site.ini.append.php` is refused with
`'...' is not a readable file inside var/log.` and the list of available
files.

### exp_role_describe

Reads the permission system.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `role` | string | no | Role name. Omit to list all roles |
| `login` | string | no | Account to report effective access for |
| `module` | string | no | With `login`: module to check, e.g. `content` |
| `function` | string | no | With `login` and `module`: function, e.g. `create` |
| `limit` | integer | no | Maximum rows |

`login` takes precedence over `role`.

Output:

- nothing given: `total`, `returned`, `roles` (each `id`, `name`, `policy_count`), `hint`.
- `role`: `id`, `name`, `policy_count`, `policies` (each `module`,
  `function`, `grants` for wildcard policies such as
  `"everything in every module"`, `limitations` as `identifier` + `values`),
  `policies_truncated` when cut.
- `login`: `login`, `user_id`, `roles` (names), and with `module`:
  `checked` (`module`, `function`), `access` (`yes`, `no` or `limited`), and
  for `limited` the `limitations` and a `note`.

Errors: unknown role (with `available`), unknown login.

### exp_trash

Lists the trash, and restores or purges trashed objects. It is always
registered, so a client looking for deleted content finds it; `restore` and
`purge` refuse on a read-only server and say which gate is closed.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | `list` \| `restore` \| `purge` | no | Default `list` |
| `object_id` | integer | restore, purge | The trashed object |
| `parent_node_id` | integer | no | restore: where to restore. Default: the original parent |
| `confirm` | boolean | purge | Must be `true` |
| `limit` | integer | no | list: maximum rows |
| `offset` | integer | no | list: rows to skip |

Output:

- `list`: `total`, `returned`, `offset`, `has_more`, `items` (each
  `object_id`, `name`, `class_identifier`, `original_parent_node_id`).
- `restore`: `action`, `object_id`, `node_id`, `parent_node_id`, `name`,
  `performed: true`. Follows the kernel's own restore sequence (reassign,
  back to draft, restore attributes, republish, drop the trash entry). If a
  workflow halts the publish, the object stays in the trash and the result
  says so.
- `purge` without `confirm: true`: `performed: false` and an `error` that
  repeats the object name and asks for `"confirm": true`. With it:
  `performed: true`. Purging is irreversible.

On a read-only server: `{"error": "'purge' needs write access, which is off: the --allow-write command line flag was not given."}`
(the reasons list whichever gates are closed).

Restore checks the `restore` policy, purge the `remove` policy, of the write
account. Both write an AUDIT line.

### exp_user_get

One account, read back as the system sees it. Use it to check what
`exp_user_write` did; `exp_role_describe` gives the policies behind the roles.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `login` | string | one of the two | Login name |
| `user_id` | integer | one of the two | Content object id of the account |

Output: `user_id`, `login`, `email`, `enabled`, `hash_type` (the name of
the password hash type), `name`, `class_identifier`, `groups` (each
`node_id` and `object_id` of the group, `name`, `user_node_id`, `is_main`),
`roles` (each `id`, `name`). **The password hash is never returned.**

Group membership is read from the tree, not from the user policy cache,
which can lag a write in the long-lived server process.

Errors: neither argument given; unknown login or id (the error names it).

### exp_content_versions

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode the object must be readable; only versions the current user may read are listed or returned (the published one with content/read, every other with content/versionread). `drafts` and `pending` check the newest 2000 versions and page what is left (`scan_capped` says when the cap was reached).

The versions of one object, and the drafts and pending versions of the
installation. The first place to look when published content differs from
what an editor expects: a draft never published, a version stuck in
pending, an archived version that was meant to be current.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `list` (default), `get`, `drafts`, `pending` |
| `node_id` / `object_id` / `remote_id` | int / int / string | for list and get | The object; the first one given counts |
| `version` | int | no | get: the version number, default the current one |
| `language` | string | no | get: the language of the values, default the version's initial language |
| `limit`, `offset` | int | no | Paging |

Output:

- `list`: `object_id`, `name`, `current_version`, `total`, `returned`,
  `offset`, `has_more`, `versions` — each `version`, `status`,
  `status_name` (draft, published, pending, archived, rejected,
  internal_draft, repeat, queued), `initial_language`, `language_codes`,
  `creator_id`, `created`, `modified` (ISO 8601).
- `get`: the same version fields plus `language` and `attributes`
  (identifier => `datatype`, `value`; values truncated to 2000 characters).
- `drafts` / `pending`: `status` and a page (`total`, `offset`, `limit`,
  `returned`, `has_more`, `items`) of versions with `object_id`,
  `object_name` and `class_identifier`; with an object named, only its own.

Errors as data: a missing object, a version the object does not have, a
language the version has no translation in (`available` lists them).
Creators are reported by id only.

### exp_content_relations

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode the object must be readable; locations and related objects the current user may not read are left out and the totals count what is left (at most 2000 related objects are checked, `scan_capped`).

Where an object lives, and its relations in both directions. `reverse` is
the question to ask before deleting or moving: which objects embed, link or
relate to this one.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `locations` (default), `relations`, `reverse` |
| `node_id` / `object_id` / `remote_id` | int / int / string | yes (one) | The object |
| `relation_type` | string | no | relations/reverse: `all` (default), `common`, `embed`, `link`, `attribute` |
| `limit`, `offset` | int | no | Paging of relations |

Output:

- `locations`: `object_id`, `name`, `main_node_id`, `total`, `locations` —
  each `node_id`, `parent_node_id`, `is_main`, `hidden`, `invisible`,
  `depth`, `path_string`, `url`.
- `relations` / `reverse`: `object_id`, `direction`, `relation_type` and a
  page of `items` — each `object_id`, `name`, `class_identifier`,
  `main_node_id`, `relation_types` (the kinds this object stands in) and
  `attribute_identifiers` (for attribute relations).

Limits: the relation kinds are worked out with one query per kind; above
1000 related objects `relation_types` is `null` rather than costing a
large query. Relations of the current version; reverse relations count
from the current version of the other objects.

### exp_url

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode `resolve` and `node` answer only for nodes the current user may read (anything else reads like an unknown path); `wildcards` needs content/urltranslator and `links` the url module.

URL aliases, wildcards and the external link list.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `resolve` (default), `node`, `wildcards`, `links` |
| `path` | string | resolve | The path; `/` is the index page (`site.ini [SiteSettings] IndexPage`) |
| `node_id` | int | node | The node |
| `include_history` | bool | no | node: also old aliases that redirect now |
| `invalid_only` | bool | no | links: only links the link checker marked invalid |
| `limit`, `offset` | int | no | Paging of wildcards and links |

Output:

- `resolve`: `path`, `index_page`, `found`, `matched_by` (`system_url`,
  `url_alias`, `wildcard`, `module` or null), `system_url` (e.g.
  `content/view/full/2`), `node_id`, `is_redirect`, `redirect_to`,
  `wildcard_match`.
- `node`: `node_id`, `url_alias`, `aliases` (each `id`, `path`, `text`,
  `languages`, `is_original`, `is_alias`, `redirects`), `custom_aliases`.
- `wildcards`: a page of `id`, `source_url`, `destination_url`, `type`
  (`forward` or `direct`).
- `links`: `invalid_only` and a page of `id`, `url`, `is_valid`,
  `last_checked`.

`resolve` runs the kernel's own translation (URL alias, then wildcards) on a
fresh URI object each time, so it never changes the request's own URI; it
answers what a request to that path would get, not whether the user may
read the node (use `exp_access_check` for that).

### exp_content_meta

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode sections, states and languages are vocabulary and answer as on the servers; `object` and an object's `tags` need a readable object; the tag tree needs tags/read.

The metadata vocabulary of the installation, and where one object stands
in it.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `sections` (default), `states`, `languages`, `object`, `tags` |
| `node_id` / `object_id` / `remote_id` | int / int / string | object; tags of an object | The object |
| `parent_tag_id` | int | no | tags without an object: list below this tag (default 0, the top level) |
| `limit`, `offset` | int | no | Paging |

Output:

- `sections`: a page of `id`, `name`, `identifier`, `navigation_part_identifier`.
- `states`: a page of state groups — `id`, `identifier`, `name`,
  `is_internal`, `states` (each `id`, `identifier`, `name`, `priority`).
- `languages`: `languages` (each `id`, `locale`, `name`), `prioritized`,
  `site_language_list`, `show_untranslated`.
- `object`: `object_id`, `name`, `class_identifier`, `remote_id`,
  `owner_id`, `section` (`id`, `identifier`, `name`), `states`
  (`group/state` identifiers), `initial_language`, `languages`,
  `always_available`, `main_node_id`, `current_version`, `published`,
  `modified`.
- `tags`: with an object, `attributes` (identifier of each eztags attribute
  => its tags: `id`, `keyword`, `parent_id`, `main_tag_id`, `remote_id`);
  without, a page of tags below `parent_tag_id` (synonyms left out).

`tags` needs the eztags extension; without it the action answers with an
error naming the missing extension and the other actions are unaffected.

### exp_siteaccess

The siteaccesses of the installation.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `list` (default), `describe`, `match` |
| `siteaccess` | string | no | describe: the siteaccess, default the one the server runs on |
| `url` | string | match | A full URL (`https://example.org/ger/news`) or a path (`/ger/news`, then the host of this siteaccess) |

Output:

- `list`: `current`, `default_access`, `match_order`, `total`,
  `siteaccesses` (each `name`, `allowed` — on the expmcp allowlist —,
  `current`).
- `describe`: `siteaccess`, `site_name`, `site_url`, `index_page`,
  `design` (`site_design`, `additional_designs`), `languages` (`locale`,
  `content_language`, `site_language_list`, `show_untranslated`),
  `access_extensions`, `database` (`implementation`, `database` — name
  only, never credentials), `root_node`, `requires_login`, `related`,
  `view_caching`.
- `match`: `url`, `host`, `port`, `path`, `siteaccess`, `type` (uri, host,
  host_uri, port, ...; `default` when nothing matched), `matched_by`,
  `uri_part`, `unmatched`, `allowed`.

`describe` reads another siteaccess's settings and therefore obeys
`[Security] AllowedSiteAccesses` like `exp_ini_resolve`'s `siteaccess`
argument: outside the allowlist it is refused. `match` runs the kernel's
matcher in the mode the kernel itself uses for "where would this address
lead", which never redirects; it changes no global state.

### exp_access_check

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode checks the current user unless another user is named; naming another user needs the role module. Personal data in the answer is redacted as configured.

Whether a user may do something with one object or node, and if not,
which policy and limitation refuses it — without signing anybody in. The
same engine as `exp:access:check` (`expContentAccessReport`), which
decides exactly as the views do.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `login` / `user_id` | string / int | no | The user; default the anonymous user |
| `node_id` / `object_id` | int | yes (one) | The content; a node makes node limitations (Subtree, Node) apply |
| `function` | string | no | `read` (default), `edit`, `remove`, `pdf`, `diff`, `view_embed`, `translate`, `manage_locations`, `hide` |
| `language` | string | no | A language code, for edit and translate |

Output: `login`, `user_id`, `node_id`, `object_id`, `function`,
`language`, `allowed`, `refused_by` (each `policy`, `limitation`,
`required`, `handler`; a policy with no limitation is one the user does not
have at all), `error` (null, or the kernel's reason it could not check).

Where the kernel has no `expContentAccessReport`, the tool says so.

### exp_module

The modules, their views and their policy functions.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `list` (default), `describe` |
| `module` | string | describe | The module; with list, a filter on the name |
| `limit`, `offset` | int | no | Paging of the list |

Output:

- `list`: `search_path` and a page of `module`, `extension` (null for the
  kernel), `path`, `views` (count), `policy_functions` (count).
- `describe`: `module`, `name`, `extension`, `path`, `views` (each `view`,
  `uri`, `script`, `functions` — the policy functions the view needs —,
  `params`, `unordered_params`, `navigation_part`, `post_actions`),
  `policy_functions` (each `function` and its `limitations`), and a `note`
  when the module declares none.

Reads each module's `module.php` through `eZModule`, as a request would;
nothing is run.

### exp_extension

The active extensions in load order, and one extension's contents.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `list` (default), `info` |
| `name` | string | info | The extension directory name |

Output:

- `list`: `siteaccess`, `total`, `global`, `access` and `extensions`
  (each `position`, `name`, `source` — `global` for ActiveExtensions,
  `access` for ActiveAccessExtensions of this siteaccess —, `version`).
- `info`: `name`, `path`, `active`, `position`, `metadata` (from
  `extension.xml` or `ezinfo.php`), `load_order` (`before`, `after`),
  `settings` (INI files and siteaccess directories), `modules`, `designs`,
  `autoload_classes` (classes in the extension autoload array).

The load order is the kernel's own, dependencies applied; it is also the
order in which the extensions' settings override each other.

### exp_cache_info

The caches, read-only. Before 0.3.0 the cache list was visible only to a
write server (as the vocabulary of `exp_cache_clear`).

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `list` (default), `describe` |
| `cache_id` | string | describe (or tag) | One cache, e.g. `content`, `template`, `ini` |
| `tag` | string | describe (or cache_id) | Every cache with this tag |

Output:

- `list`: `total`, `caches` (each `id`, `name`, `tags`, `enabled`,
  `clustered`, `path`, `exists`) and `runtime` (`sapi`, `opcache` —
  `enabled`, `cached_scripts`, `hit_rate`, `used_memory`, `free_memory` —
  and `apcu`).
- `describe`: `scan_max_files` and the matching caches with `files`,
  `bytes`, `truncated` (and a `note` for caches without a directory).

Limits: files are counted up to `[ToolSettings] ScanMaxFiles` (default
20000) per call, over all caches of the call; `truncated` says the limit
was hit. Counts are of the local file system; a clustered cache may live in
the cluster store instead. The runtime figures are those of the PHP that
runs the MCP server (the command line), not the web server's.

### exp_search

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode runs as the current user instead of `[Services] ServiceUserLogin` (`as_user` is `(current user)`), and every hit is checked once more against his read access (`withheld` counts what that check removed).

The site search through the configured engine (the built-in one, Solr
through eZ Find, ...).

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `text` | string | yes | The search text |
| `subtree` | int[] | no | Only below these node ids |
| `class_identifier` | string[] | no | Only these classes |
| `section_id` | int | no | Only this section |
| `sort` | string | no | `relevance` (default), `published`, `modified`, `name` — where the engine supports it |
| `limit`, `offset` | int | no | Paging |

Output: `engine` (class name), `text`, `as_user`, `sort` and a page of
`items` (each `node_id`, `object_id`, `name`, `class_identifier`, `url`),
plus `stop_words` when the engine reports some.

Runs as `expmcp.ini [Services] ServiceUserLogin` (the anonymous user when
empty) and puts the previous user back afterwards: the hits are what that
account may read in the site search, never more. It does not write the
search phrase statistics (that is done by the search view, not the engine).

### exp_workflow

Workflows and what waits on them: the answer to "why is this publish stuck".

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `workflows` (default), `workflow`, `triggers`, `processes`, `pending_actions`, `collaboration`, `publishing_queue` |
| `workflow_id` | integer | no | `workflow`: the workflow; `processes`: only its processes |
| `status` | integer | no | `processes`: workflow status (1 busy, 2 done, 3 failed, 4 deferred to cron, 5 cancelled, 9 waiting for parent); `collaboration`: item status; `publishing_queue`: 1 working, 2 finished, 3 pending, 4 deferred |
| `pending` | string | no | `pending_actions`: the action name, default `index_object` |
| `limit`, `offset` | integer | no | Paging |

Output:

- `workflows`: page of `id`, `name`, `enabled`, `type`, `events` (count), `modified`.
- `workflow`: `id`, `name`, `enabled`, `events` (each `id`, `placement`, `type`, `description`), `triggers`.
- `triggers`: `total`, `triggers` (each `module`, `function`, `connect_type` before/after, `workflow_id`, `name`).
- `processes`: `by_status` (counts per status name) and a page of processes with `workflow_id`, `user_id`,
  `content_id`, `content_version`, `node_id`, `event_position`, `status`, `status_name`, dates. Process
  parameters and mementos (stored request state) are never returned.
- `pending_actions`: page of `id`, `action`, `created`, `param` (cut at 200 characters) — the delayed
  indexing queue with `index_object`.
- `collaboration`: page of collaboration items (`type`, `creator_id`, `status`, `data_int1..3`; for
  approvals `data_int1` is the object id and `data_int2` the version).
- `publishing_queue`: `asynchronous_publishing` (whether content.ini switches it on) and a page of queue
  rows (`version_id`, `status_name`, `pid`, `created`, `started`, `finished`).

Errors: `workflow` without `workflow_id`, an unknown workflow, an unknown action (with `available`).

### exp_cronjob

Cronjob parts as `cronjob.ini` defines them. Runs nothing.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `parts` (default), `part`, `status` |
| `part` | string | no | `part`: the part name, e.g. `frequent`; the global scripts are part `global` |

Output:

- `parts`: `total`, `parts` (each `name`, `group`, `scripts` count, `missing` scripts, `forbidden_in_console`).
- `part`: `name`, `group`, `forbidden`, `missing`, `scripts` (each `name`, `file` relative to the root or
  `null` when no script directory has it, `extension` when an extension provides it).
- `status`: `launched` (the part launched from Setup > Cronjobs: `running`, `part`, `siteaccess`,
  `started`, `elapsed`), `logs` (output and error log of the console with size and modification time),
  `content_jobs` (queued or running jobs, how many are stale, the first 25), `max_script_execution_time`.

The launch history of the cronjobs console is not read: reading it rewrites it. The crontab is not read
either (that needs `exec`). Listing content jobs lets the kernel expire jobs that never started, as every
listing of them does.

### exp_catalog

The vocabulary of the installation, for class, template and role work.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `datatypes` (default), `template_operators`, `template_functions`, `workflow_event_types`, `image_aliases`, `policy_limitations` |
| `module` | string | no | `policy_limitations`: the module, e.g. `content` |
| `filter` | string | no | Only names containing this text |

Output: `action`, `total`, `items`:

- `datatypes`: `name` (data type string), `label`, `class`, `allowed` (in `[DataTypeSettings]`),
  `translatable`, `information_collector`, `indexable`.
- `template_operators`, `template_functions`: `name`, `class`, `file` (the `eztemplateautoload.php` that
  declares it). There is no registry to ask; the tool reads the same autoload files the template engine
  reads, which only declare arrays.
- `workflow_event_types`: `name` (type string), `label`, `group`, `class`, `allowed`, `triggers`.
- `image_aliases`: `name`, `defined`, `reference`, `filters`, `mime_type`.
- `policy_limitations`: one row per policy function of the module with its `limitations` (`name`, the
  class or function that lists the values, the first 50 fixed `values`).

Errors: `policy_limitations` without `module`, an unknown module.

### exp_template_inspect

Override rules and template syntax. `exp_template_resolve` answers which file renders a template; this
tool answers which rules exist and whether a file parses.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `overrides` (default), `check`, `list` |
| `template` | string | no | `overrides`: only rules for this source template; `list`: only paths containing this |
| `file` | string | no | `check`: the `.tpl` file relative to the root |
| `design` | string | no | `list`: only this design |
| `limit`, `offset` | integer | no | Paging |

Output:

- `overrides`: `design_bases` and a page of rules (`name`, `source`, `match_file`, `subdir`, `priority`,
  `conditions`) from the siteaccess's `override.ini`.
- `check`: `file`, `valid`, `errors`, `warnings` (each `name`, `text`, `placement`). The template is
  parsed with caching and compiling switched off (`eZTemplate::validateTemplateFile()`); no compiled
  template is written.
- `list`: page of `template`, `design`, `file`, `shadowed` (a design base earlier in the list has the
  same template, so this one is not used).

Errors: `check` without `file`, a path with `..` or without `.tpl`, a missing file.

### exp_render

Renders a node or a template and returns the HTML. **Off by default** (`[Tools] Disabled[]=exp_render`);
see "Side effects" before enabling it.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `node` (default) or `template` |
| `node_id` | integer | no | `node`: the node; `template`: passed to the template as `$node` |
| `view_mode` | string | no | `node`: view mode, default `full` |
| `language` | string | no | `node`: language code, default the siteaccess language |
| `template` | string | no | `template`: a design template, e.g. `node/view/line.tpl` |

Output: what was rendered (`node_id`, `view_mode` or `template`), `rendered_as` (the account),
`bytes`, `truncated`, `ms`, `html` (cut at `[ToolSettings] RenderMaxBytes`, default 20000, with a
visible marker).

It runs as `[Services] ServiceUserLogin` (anonymous when empty) and refuses a node that account cannot
read. Side effects: template code runs with everything a template may do (fetches, view counters,
cache blocks that are written, operators of extensions), and compiled templates are written to the
compile cache. The content view cache is neither read nor written: the node is rendered with
`eZNodeviewfunctions::generateNodeViewData()`, the part of the view below the cache.

### exp_db_schema

The database schema. Never executes SQL.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `tables` (default), `table`, `diff` |
| `table` | string | no | `table`: the table |
| `filter` | string | no | `tables`: only names containing this text |
| `limit`, `offset` | integer | no | `tables`: paging |

Output:

- `tables`: `engine` and a page of `name`, `fields`, `indexes` (counts).
- `table`: `name`, `engine`, `fields`, `indexes` (as the schema handler describes them), `ddl` (the
  CREATE statement as text) and a `note` that it is never run.
- `diff`: the upgrade check's comparison with the shipped schemas (`share/db_schema.dba` of the
  installation and of each active extension): `status`, `counts`, `tables` (first 100, each `kind`
  missing/extra/changed, `source`, `destructive`, first 20 `items`), `schema_files`, `sql` (the upgrade
  SQL as text, cut), `seconds`.

Connection settings are never part of an answer. Errors: an engine without a schema handler, an
unknown table.

### exp_system_check

Health checks as data.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `php` (default), `setup_tests`, `files`, `schema`, `translations` |
| `limit` | integer | no | `files`: problem paths to list |

Output:

- `php`: `version`, `sapi`, `extensions`, `settings` (memory and time limits, upload sizes, time zone,
  whether `open_basedir` is set), `opcache`. This is the command line PHP the server runs on.
- `setup_tests`: `passed`, `failed`, `tests` (each `test`, `passed` and the details the test reports),
  `skipped`. Only tests that read run; the tests that write test files (directory and settings
  permissions), fetch a URL or run a program are skipped and listed.
- `files`: compares the files with `share/filelist.md5` of the installation and of every active
  extension that ships one. At most `[ToolSettings] ScanMaxFiles` files are hashed and the check stops
  after 20 seconds; a cut run answers `truncated: true` with no verdict. A complete run gives `status`,
  `checked`, `problems`, `counts` and the first `problem_paths`.
- `schema`: the summary of the schema comparison (`exp_db_schema` `diff` has the tables and SQL).
- `translations`: the `translation.ts` files of the site locales in `share/translations` and the
  translation extensions, with `contexts`, `messages`, `unfinished` and `valid` (whether the XML parses).

### exp_audit

The audit trail (`expAudit`), where the kernel has one.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `recent` (default), `event`, `count`, `chain_status` |
| `id` | string | no | `event`: the event id (a ULID) |
| `channel` | string | no | `content`, `access`, `system`, `commerce`, `read` |
| `name` | string | no | Taxonomy name or pattern, e.g. `content.node.*` |
| `user_id` | integer | no | Only events of this user |
| `object` | string | no | Only events about `type:id`, e.g. `node:2` |
| `result`, `severity`, `from`, `to`, `q` | string | no | Further filters, as in the audit console |
| `limit`, `offset` | integer | no | Paging, at most 100 per page |

Output: `recent` a page of events (`name`, `label`, `channel`, `time_utc`, `severity`, `user_id`,
`object`, `target`, `result`, `reason`, `request`, `siteaccess`, `module_view`, ...) and `redacted`;
`event` one event; `count` a number; `chain_status` the stored state of each channel's hash chain (the
files are not walked).

It runs as `[Services] ServiceUserLogin`: the audit trail answers by that account's `audit/read` policy
and its `Channel` limitation; without one the tool says so. While `[Privacy] RedactPersonalData` is on,
`login`, `actor`, `ip` and user agents become `"[redacted]"`, and the object and target of an event keep
their name only for things that are not people (nodes, classes, roles, settings, ...); for an account or
an order only type and id remain. Where reads are audited, the read is recorded as the audit console
records it.

### exp_media

Images and files of content, and stored files that are gone. Creates no image alias.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `image` (default), `file`, `missing` |
| `node_id`, `object_id` | integer | no | `image`/`file`: the object |
| `kind` | string | no | `missing`: `binary` (default), `media` or `image` |
| `limit` | integer | no | `missing`: missing files to list |
| `offset` | integer | no | `missing`: stored rows to skip before scanning |

Output:

- `image`: `object_id`, `name`, `image_attributes` (each `attribute`, `has_content`, `alternative_text`,
  `aliases` already generated: `alias`, `path`, `width`, `height`, `mime_type`, `filesize`, `is_valid`,
  `exists`, `bytes`).
- `file`: `file_attributes` (binary file and media attributes: `original_filename`, `mime_type`, `path`,
  `exists`, `bytes`).
- `missing`: `stored`, `scanned`, `missing` (each `contentobject_attribute_id`, `version`, `path`),
  `next_offset`, `truncated`. The scan stops at `limit` missing files, `[ToolSettings] ScanMaxFiles`
  rows or 20 seconds; continue with `offset` = `next_offset`. Existence is asked of the cluster file
  handler, so it is correct on a cluster too.

### exp_commerce

The shop. Customer data is redacted while `[Privacy] RedactPersonalData` is on.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `orders` (default), `order`, `status_history`, `products`, `currencies`, `vat` |
| `order_id` | integer | no | `order`, `status_history`: the order |
| `status_id` | integer | no | `orders`: only this status |
| `archived` | boolean | no | `orders`: archived instead of active orders |
| `limit`, `offset` | integer | no | Paging |

Output:

- `orders`: page of `id`, `order_nr`, `created`, `status_id`, `status_name`, `is_archived`, `user_id`,
  `total_ex_vat`, `total_inc_vat`, `account_identifier`, `email` and `account_name` (both
  `"[redacted]"`), and `redacted`.
- `order`: the same with `items` (`node_id`, `object_name`, `item_count`, prices, VAT, discount) and
  `account_information`, whose every value is `"[redacted]"` (it holds the customer's address under keys
  that differ per account handler).
- `status_history`: the status changes (`status_id`, `status_name`, `modified`, `modifier_id`).
- `products`: the classes with a price attribute (`ezprice`, `ezmultiprice`) and their published object
  counts. `currencies`, `vat`: the currencies and VAT types.

### exp_info_collection

Information collections (form submissions). Values are hidden.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `objects` (default), `counts`, `collection` |
| `object_id` | integer | no | `counts`; `collection` without `collection_id`: list the object's submissions |
| `collection_id` | integer | no | `collection`: one submission |
| `include_values` | boolean | no | `collection`: the values; honoured only when `[Privacy] RedactPersonalData=false` |
| `limit`, `offset` | integer | no | Paging |

Output:

- `objects`: page of collecting objects with `name`, `class_identifier`, `collections` (count).
- `counts`: `collections` and the collecting `fields` (`identifier`, `datatype`, `required`).
- `collection` (list): page of `collection_id`, `created`, `modified`, `creator_id`.
- `collection` (one): `fields` with `identifier`, `datatype` and `filled`; `values_shown`; the values
  (`data_text`, `data_int`, `data_float`) only with `include_values=true` and redaction off. The user
  identifier (derived from the visitor's session or address) is never returned.

### exp_inventory

Packages, RSS feeds, notifications and sessions.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `packages` (default), `package`, `rss_exports`, `rss_imports`, `notifications`, `sessions` |
| `name` | string | no | `package`: the package |
| `limit`, `offset` | integer | no | Paging |

Output:

- `packages`: page of `name`, `summary`, `version`, `type`, `install_type`, `installed`.
- `package`: the same with `description`, `licence`, `state`, `dependencies`, `files` (count).
- `rss_exports`, `rss_imports`: page of the feeds (title or name, URL, siteaccess, version, active, ...).
- `notifications`: the notification `handlers`, `events` waiting and handled, `collections`.
- `sessions`: `active` (a count; `null` when the session handler cannot count from the command line),
  `handler`. Who is signed in is not reported.

### exp_service

The read side of the expservices bridge ([services.md](services.md)). Off until `[Services] Enabled=true`;
without expservices it answers why.

| Argument | Type | Meaning |
|---|---|---|
| `action` | string | `domains` (default), `describe`, `call` |
| `domain` | string | describe/call: the domain without the `exp` prefix, e.g. `node` |
| `method` | string | describe: one service; call: the service |
| `args` | object or array | call: the arguments by name (`{"node_id": 2}`) or in declared order |
| `limit`, `offset` | int | describe: paging |

`call` answers the service envelope `{ok, data, meta}` or `{ok: false, error: {code, message}}`; it runs as
`[Services] ServiceUserLogin`, refuses write services, and calls a native ezjscore function only when
`[Services] AllowedNativeFunctions[]` names it.

## Write tools

Registered only when all three gate conditions hold. They act as the
account in `[Security] WriteUserLogin`, checked with that account's own
roles and policies. Every completed write is logged as an `AUDIT` line, and
the in-process object and view caches of the touched objects are dropped
afterwards so the next read is not stale.

| Tool | Does |
|---|---|
| [`exp_content_write`](#exp_content_write) | `create` / `update` / `delete` content |
| [`exp_class_write`](#exp_class_write) | `set_field` / `add_attribute` / `remove_attribute` / `set_attribute_field` on a class |
| [`exp_user_write`](#exp_user_write) | `create` / `set_password` / `assign_group` / `remove_group` / `set_enabled` on accounts |
| [`exp_cache_clear`](#exp_cache_clear) | Lists caches, or clears some or all |
| [`exp_autoload_regen`](#exp_autoload_regen) | Runs `bin/php/ezpgenerateautoloads.php -e` |
| [`exp_location_write`](#exp_location_write) | `move` / `copy` / `add_location` / `remove_location` / `set_main` / `hide` / `unhide` / `swap` / `set_priority` / `set_sort` |
| [`exp_content_meta_write`](#exp_content_meta_write) | Sections, states, translations, always-available, initial language, relations, drafts, restoring a version, reindexing |
| [`exp_url_write`](#exp_url_write) | URL aliases and wildcards: add and remove |
| [`exp_role_write`](#exp_role_write) | Role assignments and policies; off unless `[Security] AllowRoleWrite=true` |
| [`exp_service_write`](#exp_service_write) | One allowlisted write service of expservices |

### exp_content_write

| Argument | Type | Used by | Meaning |
|---|---|---|---|
| `action` | `create` \| `update` \| `delete` | all, required | Operation |
| `parent_node_id` | integer | create | Node to create below |
| `class_identifier` | string | create | Class of the new object |
| `node_id` | integer | update, delete | Target node |
| `object_id` | integer | update | Target object |
| `remote_id` | string | update, create | update: target by remote id; create: remote id to assign |
| `attributes` | object | create, update | Values keyed by attribute identifier |
| `language` | string | create | e.g. `ger-DE`. Default: the siteaccess language |
| `move_to_trash` | boolean | delete | Default `true` |
| `confirm_nodes` | integer | delete | The node count a previous unconfirmed call reported |

Results:

- `create`: `action`, `object_id`, `node_id`, `name`, `remote_id`.
  Permission is checked as `content/create` of that class under the parent.
- `update`: `action`, `object_id`, `name`, `version_before`,
  `version_after`, `updated_attributes`. Permission: `content/edit`.
- `delete`: `action`, `node_id`, `object_id`, `name`, `affected_nodes`,
  `move_to_trash`, `performed`. Permission: `content/remove`.

Safety rules:

- **Deletion counts first.** The node count includes the whole subtree.
  When it is more than 1 and `confirm_nodes` does not equal it, nothing is
  deleted: the result has `performed: false`, `affected_nodes` and an
  `error` asking to repeat the call with `"confirm_nodes": <count>`. A wrong
  number is refused the same way. A single node with no children is deleted
  on the first call.
- **Unknown attribute identifiers are an error**, with the list of valid
  ones in `available`. The kernel would otherwise ignore them silently and
  report success.
- `create` and `update` need at least one entry in `attributes`.
- A failed publish points at `var/log/error.log` (a required attribute is
  missing or a datatype rejected a value).

### exp_class_write

| Argument | Type | Used by | Meaning |
|---|---|---|---|
| `action` | `set_field` \| `add_attribute` \| `remove_attribute` \| `set_attribute_field` | all, required | Operation |
| `class_identifier` | string | all, required | Class to change |
| `field` | enum | set_field | One of `contentobject_name`, `url_alias_name`, `is_container`, `always_available`, `sort_field`, `sort_order` |
| `value` | string | set_field, set_attribute_field | New value; for `is_searchable` one of `1`/`0`/`true`/`false`/`yes`/`no` |
| `attribute_identifier` | string | add/remove_attribute, set_attribute_field | Attribute identifier |
| `attribute_field` | enum | set_attribute_field | Attribute field to set; currently only `is_searchable` |
| `datatype` | string | add_attribute | Datatype string, e.g. `ezstring` |
| `name` | string | add_attribute | Display name. Default: the identifier |
| `is_required` | boolean | add_attribute | Default `false` |
| `confirm_objects` | integer | remove_attribute | The object count a previous unconfirmed call reported |

Permission: the write account needs `class/update`; otherwise the error
suggests `exp_role_describe` with that login.

Results:

- `set_field`: `action`, `class`, `field`, `before`, `after`, `performed`.
- `add_attribute`: `action`, `class`, `attribute_identifier`,
  `attribute_id`, `datatype`, `objects_initialised` (the attribute is added
  to every existing object), `performed`. Unknown datatypes are refused with
  the registered ones in `available`; an existing identifier is refused.
- `remove_attribute`: first call returns `performed: false`,
  `affected_objects`, `datatype` and an `error` asking for
  `"confirm_objects": <count>`. **The count is required even when it is 0**:
  a missing `confirm_objects` never counts as confirming zero objects. With
  the matching count the attribute and its stored value in every object of
  the class are deleted, irreversibly and without going to the trash.
- `set_attribute_field`: `action`, `class`, `attribute_identifier`,
  `field`, `before`, `after`, `performed`. Changes class definition
  metadata only (`is_searchable` decides whether ezfind indexes the
  attribute); no stored object value is read or written. An unknown
  attribute is refused with `available`.

### exp_user_write

Creates accounts and changes them. `exp_content_write` cannot do this: the
`ezuser` datatype takes `login|email|hash|hash_type` and no plain password.

| Argument | Type | Used by | Meaning |
|---|---|---|---|
| `action` | `create` \| `set_password` \| `assign_group` \| `remove_group` \| `set_enabled` | all, required | Operation |
| `login` | string | all | create: the new login; otherwise the account to act on |
| `user_id` | integer | all but create | The account to act on, instead of `login` |
| `password` | string | create, set_password | Plain password, hashed with `[UserSettings] HashType` |
| `email` | string | create | Email address |
| `parent_node_id` | integer | create | User group node to create the account under |
| `group_node_id` | integer | assign_group, remove_group | User group node |
| `enabled` | boolean | set_enabled | `false` disables the account and drops its sessions |
| `attributes` | object | create | Other attributes of the user class, e.g. `first_name` |

Results carry `action`, `user_id`, `login` and `performed`, plus: `create`
`email`, `name`, `node_id`, `enabled`, `hash_type`, `groups`;
`set_password` `hash_type`; `assign_group` `group_node_id`, `node_id`,
`groups`; `remove_group` `group_node_id`, `removed_node_id`, `groups`;
`set_enabled` `enabled`, `enabled_before`.

Permissions, as the kernel locates them: `create` and `assign_group` need
`content/create` on the group node, `set_password` and `set_enabled`
`content/edit` on the user object, `remove_group` `content/remove` on it.

Safety rules:

- **The user class comes from `[UserSettings] UserClassID`** and the hash
  type from `eZUser::hashType()`; nothing is hardcoded. The account
  attribute itself is refused in `attributes`, and unknown identifiers are
  an error with the valid list.
- **Passwords never leave the call**: not in the result, the log, the audit
  line or any error message.
- **Removing the last group is refused**, because an account with no
  location cannot be reached from the administration interface.
- **Disabling the write account itself is refused.**
- The per-user policy cache and the in-process account handle are purged
  after every write.

### exp_cache_clear

| Argument | Type | Meaning |
|---|---|---|
| `cache_id` | string[] | Cache ids to clear, e.g. `["content","template"]` |
| `all` | boolean | Clear every cache (like `ezcache.php --clear-all`) |

- **No arguments lists the caches and clears nothing**: `cleared: false`,
  `available_caches` (each `id`, `name`, `enabled`), `hint`. That is how the
  ids are discovered.
- `cache_id`: `cleared: true`, `scope` (the ids). Unknown ids are refused
  with `available_caches`, and nothing is cleared.
- `all: true`: `cleared: true`, `scope: "all"`.

Clearing the content cache on a busy site causes a rebuild load spike.

### exp_autoload_regen

No arguments. Runs `bin/php/ezpgenerateautoloads.php -e` in a separate
process (with the PHP binary the server runs on) and returns `exit_code`,
`success`, `output` (colour codes removed, cut at 4000 characters) and a
`note`: classes added by the run are not visible to the running server
until it is restarted.

## Tier 3 write tools in detail

All of them except the read half of `exp_content_job` are registered only behind the write gate
(`[Security] AllowWrite=true`, `--allow-write`, stdio), run as `[Security] WriteUserLogin`, check that
account's rights the way the matching kernel view does, write an `AUDIT <area>.<action>` line to the server
log and the audit event `system.mcp.<area>.<action>` where the kernel has an audit trail, and drop the
in-process caches of the objects they touched.

Operations on a subtree touch every node below the one named. Above one node they need `confirm_nodes`
equal to that number (a call without it answers with `affected_nodes` and changes nothing). From
`content.ini [ContentJobSettings] SynchronousLimit` nodes on they run as a background content job: the
answer then is `{mode: "job", job_id, state, nodes}` and `exp_content_job` follows it. `mode` chooses:
`auto` (default), `now` (refused above `NowLimit` nodes) or `job`.

### exp_content_job (hybrid)

Background content jobs of the kernel (`expContentJob`).

| Action | Arguments | Answer |
|---|---|---|
| `list` (default) | `state`, `mine` (the write account's own; needs write access), `limit`, `offset` | `{synchronous_limit, total, offset, limit, returned, has_more, items: [{job_id, type, state, description, user_id, progress, created, finished, error, can_cancel}]}` |
| `status` | `job_id`, `log_lines` (default 20, at most 200) | the job with progress, result, `worker_alive` and the last log lines |
| `cancel` | `job_id` | needs write access; the write account's own jobs, or any with `content/jobs`; a running job stops after its current batch |

Where the kernel has no content jobs, every action answers that it is not available.

### exp_location_write

| Action | Arguments | Kernel | Rights checked |
|---|---|---|---|
| `move` | `node_id`, `target_node_id`, `confirm_nodes`, `mode` | operation `content/move` (`eZContentOperationCollection::moveNode`); job type `move` | `canMoveFrom` on the node, create of its class below the target |
| `copy` | `node_id`, `target_node_id`, `subtree`, `confirm_nodes`, `mode` | one object: `eZContentOperationCollection::copyNode` (kernel/content/copy.php); subtree: `eZContentObjectTreeNodeOperations::copySubtree`, job type `copy` | read on the node, create of its class below the target |
| `add_location` | `node_id`, `target_node_id` | operation `content/addlocation` | edit on the object or `content/manage_locations`; create below the target |
| `remove_location` | `node_id` | operation `content/removelocation` | edit or `manage_locations`; `canRemove` or `canRemoveLocation`. Refused for the object's last location and for a location with children |
| `set_main` | `node_id` | operation `content/updatemainassignment` | edit on the object |
| `hide` / `unhide` | `node_id`, `confirm_nodes`, `mode` | operation `content/hide`; job types `hide` / `reveal` | `canHide` |
| `swap` | `node_id`, `other_node_id` | operation `content/swap` | `canSwap` on both; never with an ancestor or descendant |
| `set_priority` | `node_id`, `priority` | operation `content/updatepriority` | edit on the node |
| `set_sort` | `node_id`, `sort_field`, `sort_order` | operation `content/sort` | edit on the node |

Every answer carries `action`, `mode` and the changed node(s) as
`{node_id, parent_node_id, object_id, name, is_main, hidden, invisible, priority, sort_field, sort_order, path_string, url_alias}`.

### exp_content_meta_write

Name the object with `node_id`, `object_id` or `remote_id`.

| Action | Arguments | Kernel | Rights checked |
|---|---|---|---|
| `set_section` | `node_id`, `section_id`, `confirm_nodes`, `mode` | operation `content/updatesection` (always the node's subtree, as in the admin); job type `section` | `canAssignSection` and `canAssignSectionToObject` (section/assign) |
| `set_state` | `state_id`, `subtree` (+ `node_id`, `confirm_nodes`, `mode`) | operation `content/updateobjectstate`; job type `state` | the state must be in the object's `allowed_assign_state_id_list` (state/assign) |
| `remove_translation` | `language`, `confirm: true` | operation `content/removetranslation` | edit; never the last or the initial language |
| `set_always_available` | `value` | operation `content/updatealwaysavailable` | edit |
| `set_initial_language` | `language` | operation `content/updateinitiallanguage` | edit; the object must have that translation |
| `add_relation` / `remove_relation` | `to_object_id` | `addContentObjectRelation` / `removeContentObjectRelation` (common relations) | edit on the object, read on the related one |
| `remove_drafts` | `version` (optional), `confirm: true` | `eZContentObjectVersion::removeThis()` | `canVersionRemove` (content/versionremove) per draft |
| `restore_version` | `version`, `confirm: true` | `copyRevertTo()` (content/history) then the publish operation | edit, and edit of the version's language |
| `reindex` | | `eZSearch::addObject()` | edit |

### exp_url_write

| Action | Arguments | Rights checked |
|---|---|---|
| `alias_add` | `path`, `node_id` (alias of a node) or `destination` (a system URL, e.g. `content/search`), `language`, `redirect`, `force` | edit on the node's object (content/urlalias), or `content/urltranslator` for a system URL |
| `alias_remove` | `path` | as above, by what the alias leads to |
| `wildcard_add` | `source` (with `*`), `destination` (`{1}`, `{2}` ... for the stars), `type` forward or direct, `force` | `content/urltranslator` |
| `wildcard_remove` | `source` | `content/urltranslator` |

A path or source that is taken is refused unless `force: true`, and even then only a custom alias or
wildcard is replaced. A node's generated URL (and its history) is never replaced or removed; it follows the
node's name. Calls `eZURLAliasML::storePath()` / `removeSingleEntry()` and `eZURLWildcard`, then expires the
node's view cache or the wildcard cache.

### exp_role_write

Off unless `[Security] AllowRoleWrite=true` (default false); every action answers that it is off.

| Action | Arguments | Kernel | Policy |
|---|---|---|---|
| `assign` / `unassign` | `role` or `role_id`; `target_object_id` (user or user group) or `login`; `limit_identifier` Subtree or Section with `limit_value` (node id or section id; assign only); `confirm: true`; `confirm_users` for a group | `eZRole::assignToUser()` / `removeUserAssignment()` | role/assign |
| `add_policy` | `role` or `role_id`, `module`, `function`, `limitations` (identifier => values) | `eZRole::appendPolicy()` | role/update |
| `remove_policy` | `role` or `role_id`, `policy_id` | `eZPolicy::removeThis()` | role/update |
| `create_role` | `role` (the name) | `eZRole::create()->store()` | role/create |

Never assigns to or from the write account or a group it belongs to, and never changes a policy of a role it
holds. The kernel's `PreventPrivilegeEscalation` (`expRoleGrantCheck`) applies as in role/assign and
role/edit. After a change the role caches are expired, the affected accounts' policy caches purged and the
content view cache cleared, as the role views do.

### Changes to existing tools

- **exp_cache_clear**: new `tag` (cache tags, as `ezcache.php --clear-tag`), `node_id` (the view cache of one
  node's object and what depends on it, as a publish clears it) and `image_aliases_for_object` (removes the
  generated image aliases of an object's image attributes; the originals stay). Called without arguments it
  also lists the tags. Every clearing call now needs the `setup/managecache` policy of the write account.
- **exp_user_write**: new actions `kill_sessions` (ends every session of the account) and `unlock` (resets
  the failed-login counter, as the Reset button of user/setting), both with `user/setting` and
  `confirm: true`; the write account's own sessions are not ended.
- **exp_trash**: new action `purge_all`: empties the trash in batches of 50, each a transaction (the
  kernel's trash service, as `bin/php/trashpurge.php`); needs `content/cleantrash`, write access and
  `confirm_objects` equal to the current number of trashed objects.

### exp_service_write

Calls one write service of expservices as the write account, only when `[Services] AllowedWriteServices[]`
lists it (`<domain>::<method>`, patterns allowed; empty refuses all). `domain` and `method` are required,
`args` are the URL arguments by name or in order, `post` the POST fields. The answer is the service
envelope. Audited as `service.call`, and by expservices as `service.<domain>.<method>`. See
[services.md](services.md#security-model).

## Generated service tools

With expservices active and `[Services] Enabled=true`, every declared service becomes a tool of its own:
`exp_svc_<domain>_<method>` (`exp_svc_node_children`, `exp_svc_urlalias_for_node`, ...). Its description
is the service's summary with the service name, its access rule and what it returns; its input schema
comes from the declared typed arguments, with `required` taken from the service code. Read services run
as `[Services] ServiceUserLogin`; write services exist only behind the write gate and on the allowlist.
How names, schemas and permissions are derived: [services.md](services.md).

List them:

```bash
./console ext:expmcp:tools -s <siteaccess> --generated
./console ext:expmcp:tools -s <siteaccess> --generated --profile=content --active
./console ext:expmcp:call  -s <siteaccess> --tool=exp_service --args='{"action":"describe","domain":"node"}'
```

The profile decides which of them a client sees ([profiles.md](profiles.md)).

