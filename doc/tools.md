# Tool reference

expmcp registers **13 read-only tools** on every server and **5 write tools**
only when the write gate is open (see [security.md](security.md#the-write-gate)).
This page describes each one: what it answers, its input schema, what it
returns and how it reports errors.

The schemas below are the ones the server sends in its `tools/list` answer.
You can print them yourself at any time:

```bash
./console ext:expmcp:tools -s <siteaccess> --json              # every tool, write tools marked
./console ext:expmcp:tools -s <siteaccess> --name=exp_fetch     # one tool, full description
```

**Old names.** Up to 0.2.0 the tools were called `ez_*` (`ez_system_info`,
`ez_ini_resolve`, ...). While `expmcp.ini [Compatibility] LegacyToolNames` is
enabled (the default), every tool is registered under its old name as well,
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

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `filter` | string | no | Case-insensitive substring of identifier or name |
| `limit` | integer | no | Maximum classes |

Output: `total`, `returned`, `truncated`, `classes` (each `id`,
`identifier`, `name`, `is_container`).

### exp_class_describe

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

### exp_content_get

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
