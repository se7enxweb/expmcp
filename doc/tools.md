# Tool reference

expmcp 4.0.0 has **54 native tools**: 39 read tools (two of them, `exp_render` and
`exp_dataset_export`, with side effects and off by default) and 15 write tools that exist only
when the write gate is open (see [security.md](security.md#the-write-gate)). Where the extension expservices
is active and `[Services] Enabled=true`, it adds **one generated tool per remote
service** (`exp_svc_<domain>_<method>`; 838 read and 305 write services on a full
Exponential 6 installation), see [Generated service tools](#generated-service-tools)
and [services.md](services.md). Which of them a server registers is chosen by a
**tool profile** ([profiles.md](profiles.md)); the default profile `core` registers
28 tools (22 read, 6 write): the tools of 0.2.0 and tier 1.

Every native tool is declared once, in `classes/expmcptooltable.php` (`expMcpToolTable`): its
class, description, input schema, annotations, whether it writes, and which optional part of the
installation it needs. The server registers from that table, and `ext:expmcp:tools`,
`ext:expmcp:call` and the admin module list from it.

This page describes each native tool: what it answers, its input schema, what it
returns and how it reports errors.

The schemas below are the ones the server sends in its `tools/list` answer.
You can print them yourself at any time:

```bash
php bin/php/console ext:expmcp:tools -s <siteaccess> --json              # every tool, write tools marked
php bin/php/console ext:expmcp:tools -s <siteaccess> --name=exp_fetch     # one tool, full description
php bin/php/console ext:expmcp:tools -s <siteaccess> --name=exp_fetch --schema   # with its JSON schema
php bin/php/console ext:expmcp:tools -s <siteaccess> --profiles           # the profiles and their tool counts
php bin/php/console ext:expmcp:tools -s <siteaccess> --profile=all --active   # what a profile registers, and why
```

**Old names.** Up to 0.2.0 the tools were called `ez_*` (`ez_system_info`,
`ez_ini_resolve`, ...). Since 0.3.2 `expmcp.ini [Compatibility] LegacyToolNames`
is `disabled` by default and only the `exp_*` names exist. Set it to `enabled`
while clients still call the old names: each of the 18 tools of 0.2.0 is then
registered under its old name as well, described as deprecated; a call through
an old name gives the same result and a second text item naming the new tool.
Tools added later (such as `exp_trash_write`) never had an old name. See
[upgrading.md](upgrading.md).

## Conventions shared by all tools

**Result envelope.** Every tool answers with one MCP `text` content item whose
text is a JSON object, encoded compactly (no indentation, slashes and Unicode
not escaped). Clients that show raw results display that JSON;
`ext:expmcp:call` and the admin console decode it for you.

```json
{
    "jsonrpc": "2.0",
    "id": 3,
    "result": {
        "content": [ { "type": "text", "text": "{\"error\":\"No content class with identifier 'no_such_class'.\",\"hint\":\"Use exp_class_list to see what exists.\"}" } ],
        "isError": true
    }
}
```

**Errors.** An ordinary failure (unknown class, missing argument, refused
permission) is answered as JSON with a top-level `error` key, usually with a
`hint` or a list of valid values (`available`, `available_blocks`,
`available_settings`, ...), so the agent can read the message and correct its
call. Since 0.3.2 such an answer is sent with **`isError: true`**
(`expMcpPresenter::isErrorResult()`). The rule, and the whole rule: an answer
is an error when its top-level `error` is a non-empty string, unless it also
says `"performed": true` (the work was done; the error reports a part of it)
or carries `job_id` (a content job record keeps the error it failed with).
`found` plays no part. An `error` nested deeper (one failed row in a list) is
data.

**A tool that throws** (an exception from the kernel, or the SDK's own argument
casting) is answered the same way: `isError: true` and the JSON
`{"error": "<message>"}`, the shape of an ordinary refusal, so a client reads
every failure alike. The message is redacted (secrets always; e-mail and IP
addresses while `[Privacy] RedactPersonalData` is on). A call of a tool that is
not registered is not a tool answer at all but a JSON-RPC error `-32602`
(`Tool not found: "<name>".`).

**Parts of the installation a tool needs.** Some actions work only where the
kernel has the matching class: `exp_db_schema` `diff` and `exp_system_check`
`schema` need `expSchemaConsistencyReport`, `exp_system_check` `files` needs
`expFileConsistencyReport`. Where it is missing, the action answers with an
`error` that names it; the other actions of the tool still work.

**Confirmations are not errors.** A write tool that wants a confirmation
before it acts (`confirm: true`, `confirm_nodes`, `confirm_objects`,
`confirm_users`) answers with `"performed": false`,
`"confirmation_required": true` and a `message` that names the argument to
repeat the call with -- no `error` key, so `isError` is `false`. Until 0.3.1
such an answer carried the request under `error`. `ext:expmcp:call` prints `FAIL` for an error
answer. A schema violation (a missing required argument, a wrong type, a value
outside an `enum` or outside `minimum`/`maximum`) is refused by the SDK before
the tool runs, as a JSON-RPC error `-32602` (invalid params) naming the property;
the tool is never called. The server logs it as a warning.

**Limits.** Every `limit` argument carries `minimum: 1`, `maximum: [ToolSettings]
MaxLimit` (default 200) and `default: [ToolSettings] DefaultLimit` (default 25) in
its schema; every `offset` carries `minimum: 0`. A `limit` above the maximum is
**rejected** (it used to be clamped silently). When a tool applies a different
limit than the one asked for (in-process bridge calls, which skip the schema
check), the answer carries `applied_limit` and `requested_limit`. List-style
tools report `total` separately from what they returned, plus `truncated` or
`has_more`. A few tools have a default or ceiling of their own
(see the sections of `exp_solr_query`, `exp_audit`, `exp_log_tail` and
`exp_content_job`).

**Answer size.** No answer is longer than `[ToolSettings] ResponseMaxBytes`
(default 100000 bytes; 0 switches the net off). A larger answer keeps as many
rows of its biggest list as fit and says so under `response_truncated`
(`reason`, `max_bytes`, `list`, `returned`, `of`, `hint`). When that list is
the page of a list-style answer (next to `returned`, `has_more` or `total`),
the answer's own `returned` is set to the rows actually sent and `has_more`
to `true`; when the answer names its `offset`, `response_truncated` adds
`next_offset` and the hint says to continue with it, so a client that pages
by these fields loses no rows. An answer without a list is replaced by
`response_truncated` and `partial` (the start of the JSON as a string). The tools' own limits (`MaxLimit`, `SolrMaxResponseBytes`,
`RenderMaxBytes`, value lengths) normally keep answers far below it.

**Annotations.** Every tool carries the MCP annotations `title`,
`readOnlyHint`, `destructiveHint`, `idempotentHint` and `openWorldHint`, taken
from `expMcpToolTable`. Read-only tools: `readOnlyHint: true`,
`destructiveHint: false`, `idempotentHint: true`. `exp_render` is the exception
among them: it writes compiled templates and runs template code with side
effects, so it is not marked read-only (but not destructive either). Write
tools never claim `readOnlyHint`; their `destructiveHint` and `idempotentHint`
are listed in the [write tools](#write-tools) table. `openWorldHint` is `false`
for every tool: they act on this installation only. The titles are in the
overview tables below.

**Optional parts.** A tool that needs a part the installation lacks is not
registered at all; `exp_system_info` lists it under `tools.not_registered` with
the reason (`needs the extension expservices, which this installation does not
have`), and `ext:expmcp:call` says the same. That applies to `exp_access_check`
(kernel class `expContentAccessReport`), `exp_audit` (`expAudit`),
`exp_content_job` and `exp_content_job_write` (`expContentJob`), and
`exp_service` and `exp_service_write` (the extension expservices). A part that
ships in an extension (expservices, eztags, ezfind) counts only while that
extension is active for the siteaccess, not merely because its classes are in
the autoload map.

**Personal data.** While `[Privacy] RedactPersonalData` is on (the default),
tools mask personal data in what they return: e-mail addresses become
`[redacted email]`, IP addresses `[redacted ip]`, other personal values
`[redacted]`. Each tool section says what that tool masks. Secrets
(passwords, tokens, keys) are masked always, whatever the setting
([security.md](security.md)).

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
arguments. Their schema is sent as `{"type":"object","properties":{},"additionalProperties":false}`;
call them with `{}`.

## Read-only tools

| Tool | Title | Answers |
|---|---|---|
| [`exp_system_info`](#exp_system_info) | System information | Siteaccesses, active extensions, database, versions, write state |
| [`exp_ini_resolve`](#exp_ini_resolve) | Resolve INI settings | The merged value of an INI setting and the file each value came from |
| [`exp_template_resolve`](#exp_template_resolve) | Resolve a template | Which `.tpl` renders, which paths were tried, which override wins |
| [`exp_class_list`](#exp_class_list) | List content classes | Which content classes exist |
| [`exp_class_describe`](#exp_class_describe) | Describe a content class | The attribute layout of one class |
| [`exp_content_query`](#exp_content_query) | Query content | Which nodes exist below a node |
| [`exp_content_get`](#exp_content_get) | Get a content object | The full data map of one object |
| [`exp_fetch`](#exp_fetch) | Template fetch functions | What template fetch functions exist and what they return |
| [`exp_solr_query`](#exp_solr_query) | Query the Solr index | What is in the Solr index |
| [`exp_log_tail`](#exp_log_tail) | Tail a log file | What the system logged, under `var/log` or the siteaccess log directory |
| [`exp_role_describe`](#exp_role_describe) | Describe roles and policies | Roles, policies and the effective access of an account |
| [`exp_trash`](#exp_trash) | List the trash | What is in the trash (restoring and purging is [`exp_trash_write`](#exp_trash_write)) |
| [`exp_user_get`](#exp_user_get) | Get a user account | One account: email, enabled state, groups, roles, hash type (never the hash) |
| [`exp_content_versions`](#exp_content_versions) | Content versions and drafts | The versions of an object, one version's values, drafts and pending versions |
| [`exp_content_relations`](#exp_content_relations) | Content relations | Where an object lives in the tree, what it relates to, what relates to it |
| [`exp_url`](#exp_url) | URL aliases and links | Where a path leads, the aliases of a node, wildcards, external links |
| [`exp_content_meta`](#exp_content_meta) | Sections, states, languages and tags | Sections, object states, languages, tags, and where one object stands |
| [`exp_siteaccess`](#exp_siteaccess) | Siteaccesses | The siteaccesses, the settings of one, which one an address reaches |
| [`exp_access_check`](#exp_access_check) | Check content access | Whether a user may read/edit/remove ... content, and which limitation refuses it (needs `expContentAccessReport`) |
| [`exp_module`](#exp_module) | Modules and views | The modules, their views and the policy functions a role grants |
| [`exp_extension`](#exp_extension) | Extensions | The active extensions in load order, and what one of them ships |
| [`exp_cache_info`](#exp_cache_info) | Cache information | The caches, their size on disk, OPcache and APCu state |
| [`exp_search`](#exp_search) | Search content | The site search, as [Services] ServiceUserLogin sees it |
| [`exp_workflow`](#exp_workflow) | Workflows and processes | Workflows, triggers, processes, pending actions, collaboration, the publishing queue |
| [`exp_cronjob`](#exp_cronjob) | Cronjob parts | Cronjob parts and their scripts, the last runs, stale content jobs |
| [`exp_catalog`](#exp_catalog) | Datatypes, operators and functions | Datatypes, template operators and functions, workflow event types, image aliases, policy limitations |
| [`exp_template_inspect`](#exp_template_inspect) | Inspect templates and overrides | Template overrides, a syntax check of a template, the templates of a design |
| [`exp_render`](#exp_render) | Render a node or template | A node or template rendered (off by default: `[Tools] Disabled[]`) |
| [`exp_db_schema`](#exp_db_schema) | Database schema | Tables, one table as DDL text, the difference to the shipped schema |
| [`exp_system_check`](#exp_system_check) | System checks | Setup tests, file consistency, schema, translations, PHP |
| [`exp_audit`](#exp_audit) | Audit trail | The audit trail: recent events, one event, counts, chain state (personal data redacted; needs `expAudit`) |
| [`exp_media`](#exp_media) | Images and binary files | Image aliases and files of an object, missing binaries |
| [`exp_commerce`](#exp_commerce) | Shop orders and products | Orders, products, currencies, VAT (customer data redacted) |
| [`exp_info_collection`](#exp_info_collection) | Information collections | Information collections: objects, counts, field identifiers (values hidden) |
| [`exp_service`](#exp_service) | Remote services (read) | The expservices domains, their services, and calls of read services (needs expservices) |
| [`exp_inventory`](#exp_inventory) | Sessions, baskets and other inventories | Packages, RSS exports and imports, notification handlers, session counts |
| [`exp_content_job`](#exp_content_job) | Content jobs | Content jobs: list and status (needs `expContentJob`; cancelling is [`exp_content_job_write`](#exp_content_job_write)) |
| [`exp_dataset_export`](#exp_dataset_export) | Export an anonymized dataset | Builds an anonymized dataset package from a rule file (off by default: `[Tools] Disabled[]`, `[Dataset] AllowExport`; writes a package file, never CMS data) |
| [`exp_dataset_inspect`](#exp_dataset_inspect) | Inspect a dataset package | Lists packages, verifies one, re-runs the leak scan, checks this installation as import target |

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
| `legacy_tool_names` | bool | Whether the old `ez_*` names are registered too (`expmcp.ini [Compatibility] LegacyToolNames`, default off) |
| `tools` | object | What this server registered: `profile`, `source` (`ini` or `option`), `profiles` (names), `enabled` and `disabled` (`[Tools] Enabled[]` / `Disabled[]`), `registered` (count), `native`, `legacy_aliases`, `generated_read`, `generated_write`, `services_error` (why no service tools were generated, or null), and `not_registered`: tool name => reason (`not in profile core`, `[Tools] Disabled[]=exp_render`, `write gate closed: ...`, `needs ..., which this installation does not have`) |
| `features` | object | Which optional parts are installed, each a bool: `expservices`, `content_jobs`, `audit`, `eztags`, `access_report` (`expContentAccessReport`), `file_consistency_report` (`expFileConsistencyReport`), `schema_consistency_report` (`expSchemaConsistencyReport`), `solr` (ezfind active), `shop` (`eZOrder`). A part that ships in an extension counts only while the extension is active |
| `redact_personal_data` | bool | `expmcp.ini [Privacy] RedactPersonalData` as it applies to this server |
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
| `template` | string | yes | Template path, e.g. `node/view/full.tpl`. One leading slash optional. Must end in `.tpl` and must not contain `..`, a backslash or a NUL byte; absolute file system paths (`//…`, `~`, a drive letter) and URL schemes are refused with an `error` |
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

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode only an object (or node) the current user may read; anything else is answered like a miss. The whole value of a user account attribute (`ezuser`) is `[redacted]` while `[Privacy] RedactPersonalData` is on.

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

Personal data: the password hash in a user account attribute (`ezuser`, text
form `login|email|hash|hash_type|enabled`) is always masked. While
`[Privacy] RedactPersonalData` is on, the login becomes `[redacted]` and the
e-mail `[redacted email]` as well, and the value of an e-mail attribute
(`ezemail`) is `[redacted email]`, on the servers too, not only in bridge
mode. `exp_content_versions` `get` returns attribute values the same way.

Errors: no identifier given; nothing found.

### exp_fetch

Introspects and runs template fetch functions (`fetch( module, function, hash(...) )`).

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `module` | string | no | e.g. `content`, `user`. Omit to list the modules that define fetches |
| `function` | string | no | Fetch name, e.g. `node`, `list`. Omit to list the module's fetches |
| `execute` | boolean | no | Run the fetch instead of describing it |
| `parameters` | object | no | Parameters for execution, keyed by name. Needed only for the parameters the fetch declares as required |
| `limit` | integer | no | Maximum result rows |

Output:

- no `module`: `modules`, `hint`.
- `module`: `module`, `functions` (each `name`, `operation_types`, `parameters` names).
- `module` + `function`: `module`, `function`, `operation_types`, `call_method`, `parameters` (full definitions).
- with `execute: true`: `module`, `function`, `result`. An array result is
  `type: "array"`, `total`, `returned`, `truncated`, `items`; anything else
  is `type` and `value`. Nodes and objects are summarised to their ids,
  name and class; other objects to their class and attribute names.

**Only fetches whose `operation_types` are all `read` are executed.** The
declaration may be an array (`array( 'read' )`) or a plain string (`'read'`,
as `ezfind` writes it); both count. A fetch with no declared operation types
counts as not read-only (for example `section/list`). **Raw fetches are
refused whatever they declare:** `ezfind/rawSolrRequest` and any fetch whose
name starts with `raw` hand a caller-chosen request to a backend and would
bypass the restrictions of `exp_solr_query`; the error says so and points at
that tool. **The fetches of the search modules are refused as well** (`ezfind`,
`ezfindrag`, `ezfindpdfdeepsearch`, `ezfindai`, `cjw_search`): they take free query, filter and
parameter arguments that reach Solr unchecked, so a filter could join another core or match the
documents of user accounts, which `exp_solr_query` refuses and `exp_search` filters out. Use
`exp_search` (the site search, with its filters) or `exp_solr_query` (the index, with its
restrictions); describing these fetches still works. Missing required parameters (`Missing required parameters:
...`) and exceptions from the fetch come back as `error` alongside the
description. `parameters` is needed only where the fetch has required
parameters; a fetch whose parameters are all optional (such as `content/node`)
runs with `parameters` left out.

Fetch definitions are looked up in `kernel/<module>/function_definition.php`
and in `extension/<ext>/modules/<module>/function_definition.php` of every
active extension.

### exp_solr_query

A read-only query against the Solr core that ezfind uses for this siteaccess.
For a search as the site runs it, use `exp_search`; this tool is for checking
what is actually indexed (for example whether a document produced `pdf_page`
child documents).

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `q` | string | yes | Solr query, e.g. `*:*`, `content_type_s:pdf_page`, `meta_class_identifier_ms:file AND Bruch` |
| `fq` | string[] | no | Filter queries; also the place for local params such as `{!knn ...}` |
| `fl` | string[] | no | Fields to return. Default: a narrow list (below); `["*"]` for every stored field; globs like `attr_*` work |
| `sort` | string | no | e.g. `meta_modified_dt desc` |
| `limit` | integer | no | Rows. Default **10** (not `DefaultLimit`), at most `MaxLimit` |
| `offset` | integer | no | Rows to skip |

**Query syntax.** `q` goes to the `/select` handler, which parses it with
edismax (`field:value`, AND/OR, phrases, ranges). Local params `{!...}`,
including KNN, belong in `fq`; in `q` they are read as text and find nothing.
A vector search therefore looks like `q="*:*"`,
`fq=["{!knn f=chunk_vector_4096_dv topK=3}[0.1, ...]"]`, with a vector of the
full dimension of the field. Vector fields are not stored in the Solr 10
setup; to check one, combine a `{!knn}` filter with another `fq=id:(...)`.

**Default fields.** Without `fl`: `id`, `content_type_s`, `meta_id_si`,
`meta_main_node_id_si`, `meta_node_id_si`, `meta_name_t`,
`meta_class_identifier_ms`, `meta_language_code_ms`, `meta_main_url_alias_ms`,
`meta_page_i_i`, `meta_chunk_i_i`: the identity of a document, what it is and
where it lives. They exist on parent documents and on `pdf_page` and
`ezcontentobject_chunk` children; a field a document lacks is simply not in its
row. A field list is always sent: without one this core's request handler
returns documents with no fields, which reads as "found but empty".

**Refused requests.** Of the pseudo fields only `score` and `[explain]` are
allowed in `fl`; every entry that is not a field name or glob (transformers
such as `[child]` or `[subquery]`, local params, functions, `$` references and
`alias:field` renames, which could move any field under a `meta_*` name) is
refused
(`Refused fl entries: ...` with a `hint`). Every way into another core or
collection in `q`, `fq` or `sort` is refused as well -- `fromIndex=`,
`shards=`, `collection=`, `zkHost=`, `solrUrl=`, `method=crossCollection` and
the `xcjf` parser (`Refused: the query reaches into another
core (...)`): the tool reads the core of this siteaccess only. Local params are
allowed in exactly one form, a KNN filter in `fq` written as
`{!knn f=<field> topK=<n>}[<numbers>]` (compared with the raw text); every other
`{!...}`, `_query_` or `_val_` in `q`, `fq` or `sort` -- escaped or not -- is
refused (`Refused local params: fq[0]`). The tool does not try to tell a
harmless parser from one that reads other documents or cores; each attempt to
do so with patterns was outflanked by another spelling Solr still reads.

Output: `server_uri` (`solr.ini [SolrBase] SearchServerURI`), `query` (the
parameters sent; `q` and each `fq` cut at 300 characters, since a KNN filter
carries the whole vector), `num_found`, `returned`, `offset`, `has_more`,
`docs`. Values are cut to size:

- a string at 1000 characters;
- a multi-valued field at 50 values and 4000 characters in all, with a last
  entry `... [N more values]`;
- a vector field (name ending in `_dv` or containing `vector`, or a list of
  more than 32 floats) is replaced by `<vector, N dimensions>`.

The documents of one answer are kept whole while their JSON stays within
`[ToolSettings] SolrMaxResponseBytes` (default 60000, the query echo counted
too; `0` switches this cap off, the `ResponseMaxBytes` net then still applies); the rest of the page is left out, and the answer then has
`truncated: true`, `omitted` (documents left out) and a `hint` to narrow `fl`,
lower `limit` or page on with `offset`.

Personal data, while `[Privacy] RedactPersonalData` is on (the default):

- documents of user classes (classes with an `ezuser` attribute) are left out
  of the query by an extra `fq` `-meta_class_identifier_ms:(...)`, visible in
  `query`;
- the answer carries no relevance: `score` and `[explain]` are refused in `fl`,
  `sort` takes only stored fields (`meta_modified_dt desc, meta_id_si asc`),
  and without `sort` the order is the index order (`_docid_ asc`). Relevance
  comes from term statistics over the whole index, user documents included;
- no functions in `q`, `fq` or `sort` (`Refused while personal data is
  redacted: ...`). KNN keeps working: its `topK` nearest are chosen among the
  documents that are not of a user class (the exclusion becomes the filter's
  `preFilter`; a plain exclusion would remove user documents from a top-K
  taken over the whole index, so `topK=500` would give 499 hits and
  `num_found` would count the user documents near a vector), and its hits
  come back in index order, without score.

Then e-mail addresses in every string become `[redacted email]`, and a
document that still slips through as one of a user account (with an
`attr_user_account_*` field) keeps only its `meta_*` / `main_node_meta_*`
fields and `id`, `content_type_s`, `timestamp`, `_version_`, `score`; every
other non-empty value is `[redacted]`. To recognise such a document the tool
always fetches `meta_class_identifier_ms`, also when `fl` leaves it out (it
then appears in the `fl` of `query` and is dropped from the documents).

Errors: ezfind not active for the siteaccess (`eZSolrBase` is unavailable);
Solr unreachable or not answering with JSON (`error`, `server_uri`, `http_status`,
`hint`, `query`; no `http_status` means no HTTP answer, `404` or `405` that the
**core does not exist**, `401`/`403` that the credentials were refused); a query Solr
rejects (`Solr rejected the query: <Solr's message>`, e.g. a sort on an
unknown field, with `server_uri` and `query`); the refusals above.

### exp_log_tail

The end of a log file of the installation or of the started siteaccess.

Two directories can be read:

- `var/log` of the installation (`expmcp.log`, cron output, `error.log` of
  a siteaccess without a VarDir of its own);
- the `log` directory of the siteaccess's own VarDir (`[FileSettings]
  VarDir`, for example `var/shop/log`), where the kernel writes the
  `error.log` and `debug.log` of that siteaccess. This is the one the server
  was started for; the log directories of the other siteaccesses are not
  looked at. A VarDir that is absolute or climbs out with `..` is not used.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `file` | string | no | A plain name relative to `var/log`, e.g. `error.log`, or a subdirectory by its relative path, e.g. `solr/solr.log`. A name that starts with the siteaccess log directory is read from there: `var/shop/log/error.log`. Omit to list files |
| `lines` | integer | no | Trailing lines. Default 50 (also for 0 or a negative number), at most 1000 (a larger number is cut to 1000) |
| `contains` | string | no | Only lines containing this text (case-insensitive) |

Output:

- no `file`: `siteaccess`, `log_dir` (`var/log`), `files` (each `name`,
  `size`, `modified`, newest first; the files directly in the directory,
  subdirectories are not listed but can be read by their relative path) and,
  when the siteaccess has a log directory, `siteaccess_log_dir`,
  `siteaccess_files` and a `hint` on how to name a file there.
- with `file`: `file` (the path below the installation root), `log_dir` (the
  directory that was read), `scope` (`installation` or `siteaccess`),
  `siteaccess`, `size`, `modified`, `filter`, `returned`, `lines` (each cut at
  1000 characters).

The path is resolved and must still lie inside the chosen directory, so a
name like `../../settings/override/site.ini.append.php` is refused with
`'...' is not a readable file inside var/log or <siteaccess log dir>
(siteaccess <name>).` and the list of available files.

Redaction: secrets in the lines (Authorization headers, Bearer tokens,
`password=` / `api_key=` / `token=` values, credentials in URLs, private keys
over several lines) are replaced by `[redacted]` always; while
`[Privacy] RedactPersonalData` is on, e-mail addresses become
`[redacted email]` and IPv4/IPv6 addresses `[redacted ip]`. Both happen before
the `contains` filter, so the filter matches the redacted text and cannot be
used to probe for an address or a secret.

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

Lists the trash. Read-only; restoring and purging is
[`exp_trash_write`](#exp_trash_write), which exists only on a server with write
access. (Up to 0.3.1 one tool did both, and its write actions refused
themselves on a read-only server.)

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | `list` | no | Always `list` (the default) |
| `limit` | integer | no | Maximum rows |
| `offset` | integer | no | Rows to skip |

Output: `total`, `returned`, `offset`, `has_more`, `items` (each
`object_id`, `name`, `class_identifier`, `original_parent_node_id`).

Any other `action` is answered with an error naming `exp_trash_write`.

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
`roles` (each `id`, `name`). **The password hash is never returned.** The
e-mail address is `[redacted email]` while `[Privacy] RedactPersonalData` is on, and
so are the login and the `name` (the person's full name), both `[redacted]`, **unless the account was looked up by exactly that
login** (byte for byte): the caller knows it already. Looked up by `user_id`, or by a
login that matched only case-insensitively, the login stays masked, so an id cannot be
used to read out logins.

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
  Values are masked as in `exp_content_get`: never a password hash, and while
  `[Privacy] RedactPersonalData` is on no account login or e-mail and no
  `ezemail` value (in bridge mode the whole account value is `[redacted]`).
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
  (`group/state` identifiers), `initial_language`, `languages` (every
  language the object exists in, whatever the siteaccess's `SiteLanguageList`),
  `always_available`, `main_node_id`, `current_version`, `published`,
  `modified`.
- `tags`: with an object, `attributes` (identifier of each eztags attribute
  => its tags: `id`, `keyword`, `parent_id`, `main_tag_id`, `remote_id`);
  without, a page of tags below `parent_tag_id` (synonyms left out).

`tags` needs the eztags extension, active for the siteaccess; without it the action answers with an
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
  `view_caching` (`site.ini [ContentSettings] ViewCaching`).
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

`function` is an `enum` in the schema; any other value is refused before the
tool runs. Where the kernel has no `expContentAccessReport`, the tool is not
registered (`exp_system_info` names it under `tools.not_registered`). In bridge mode a node or
object the current user may not read is answered exactly like a missing one
(`Node N does not exist.`), so the check cannot be used to probe what exists.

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
  `access` for ActiveAccessExtensions of this siteaccess —, `version`, and
  `metadata` when the extension does not describe itself fully: `no metadata`
  (no `extension.xml` or `ezinfo.php` that yields anything) or
  `incomplete extension.xml` (no `<metadata><software>`)).
- `info`: `name`, `path`, `active`, `position`, `metadata` (from
  `extension.xml` or `ezinfo.php`), `metadata_status` (`ok`, `no metadata`
  or `incomplete extension.xml`), `load_order` (`before`, `after`),
  `settings` (INI files and siteaccess directories), `modules`, `designs`,
  `autoload_classes` (classes in the extension autoload array).

The kernel reads `extension.xml` without checking that `<metadata>` and
`<software>` exist and warns on every call when they do not; the tool
catches those warnings for the call and reports the status instead of
filling the error log.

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

**Bridge-safe** ([bridge.md](bridge.md)): in bridge mode runs as the current user instead of `[Services] ServiceUserLogin` (`as_user` is `(current user)`), every hit is checked once more against his read access (`withheld` counts what that check removed on this page), and a `subtree` node he may not read counts as unknown.

Full-text search through `eZSearch::search()`, the same call as the
content/search view, with the configured engine (eZ Find/Solr or the built-in
one). It is **not** the ezfind/search page: that page's vector re-ranking is
not applied, so the order can differ from the site's search page. Use
`exp_content_query` for a structured listing without full text (by parent,
class, attribute filter) and `exp_solr_query` for raw index diagnostics.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `text` | string | yes | The search text (see below: plain words are normalised and capped at 10) |
| `subtree` | int[] | no | Only below these node ids |
| `class_identifier` | string[] | no | Only these classes |
| `section_id` | int | no | Only this section |
| `sort` | string | no | `relevance` (default), `published`, `modified`, `name` — where the engine supports it |
| `collapse` | bool | no | Fold child documents (PDF pages, text chunks) into their object. Default `true`; Solr only |
| `language` | string | no | Solr only. A locale such as `ger-DE`, or `all`: lifts eZ Find's main-language filter for this call (see below) |
| `limit`, `offset` | int | no | Paging |

**Text.** Without operators the text is normalised the way the site search
does it: lowercased, everything but letters, digits and blanks replaced by a
blank, duplicate words removed. A trailing `?` is therefore **not** a
wildcard any more (it used to turn `Bruch?` into a wildcard query that found
nothing). When the normalised text still has more than **10 words**, it is
shortened: letters-only words of up to three characters go first, then the
shortest words, and the remaining ten keep their order. The reason is Solr's
`maxClauseCount` (1024): with Solr every word is searched in every query
field, and a text of 14 to 19 words was refused. The answer then carries
`searched_text` (what was actually searched, whenever it differs from `text`)
and, when words were dropped, `shortened` (how many words there were, how many
remain, and which were dropped). A text that is empty after normalisation
is answered with an error.

**Operators keep the text as given.** If the text contains `"a phrase"` in
quotes, fuzzy `word~`, wildcard `wor*` or `wo?d`, `AND`/`OR`/`NOT` in capitals
or a word with a leading `+` or `-`, it is passed on unchanged — no
normalisation and no word cap — so a long text with operators can still hit
the clause limit (the error hint says so). There is no switch for the query
parser: eZ Find's `DefaultSearchHandler` (`ezfind.ini [SearchHandler]`,
`ezpublish` by default) handles every text.

**Language.** With Solr, eZ Find's own language filter applies
(`ezfind.ini [LanguageSearch]`, `site.ini [RegionalSettings]`): by default a
siteaccess finds the content of its main language. Every Solr answer names the
filter in `language_filter` (`languages`: a list of locales or `all`, and
`source`: which setting produced it). `language` replaces that filter for the
one call: a locale (`ger-DE`) searches only that language, `all` searches
every language. The setting is changed in memory for the call and put back
afterwards; nothing is written. An unknown locale is answered with an error,
and so is `language` with an engine other than eZ Find.

**Collapse.** Child documents (`pdf_page`, `ezcontentobject_chunk`) are
separate Solr documents of the same object; without folding, an article with
six matching chunks is six hits. With `collapse` (the default) the tool sets
ezfind's `ezfindcollapse` filter, as ezfind/search does behind
`[SearchFilters] CollapseChildDocs`, so every object appears once and `total`
counts objects. With `collapse: false` each matching page or chunk is a hit of
its own; the text of the pages and chunks is searched in both modes. Where
the engine is not eZ Find or the filter is not registered, nothing is folded;
`collapsed` in the answer says what applied.

**Elevation is off.** The tool switches query elevation (`elevate.xml`) off:
a diagnosis asks what matches, not what was pinned, and a stale entry for a
document that is no longer in the core made Solr answer every matching query
with a server error.

Output: `engine` (class name), `text`, `as_user`, `sort`, `collapsed`,
`language_filter` (Solr), `searched_text` and `shortened` (when they apply),
and a page (`total`, `offset`, `limit`, `returned`, `has_more`, `items`).
Each item: `node_id`, `object_id`, `name`, `class_identifier`, `url` (URL
alias), `language`, `modified` (ISO 8601), and with eZ Find `score_percent`
and `snippet` (the engine's highlight as plain text, at most 200 characters;
e-mail addresses masked while `[Privacy] RedactPersonalData` is on; `null`
when the engine has none). A hit that was found through a child document also
has `page` (the PDF page number) or `chunk` (the index of the text chunk,
counted from 0), and its snippet is the text of that page or chunk. Further:
`stop_words` when the engine reports some, `withheld` in bridge mode, and a
`hint` when there are no hits (try `word~` or `wor*`, leave out the filters,
check the index with `exp_solr_query`; with a language filter the hint names
it and suggests `language: "all"`). `total` is the engine's count; hits
withheld in bridge mode are not subtracted from it, because a hit withheld on
one page says nothing about the others.

Errors: an empty text; an unknown `subtree` node id (`Unknown subtree node
id(s): ...`), an unknown class identifier, an unknown `section_id`, an invalid
or unknown `language`, each with a `hint`; a failed search (`The search
failed: <the engine's message>`, with `engine`, `text`, `language_filter` and
a `hint`). The message is **Solr's own** (for example the `maxClauseCount`
limit or a syntax error); only an answer that is missing altogether is reported
as a server that does not run, and only then does the hint point at the
server. Try the query with `exp_solr_query` for the raw reply.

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

`diff` needs the kernel class `expSchemaConsistencyReport` (an Exponential 6 kernel); where it is
missing the action answers with an `error` saying that the schema comparison is not available on this
installation, and `tables` and `table` still work. Connection settings are never part of an answer.
Errors: an engine without a schema handler, an unknown table.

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

`files` needs the kernel class `expFileConsistencyReport` and `schema` the class
`expSchemaConsistencyReport`; on a kernel without them the action answers with an `error` that names
the missing part, and the other actions are unaffected.

### exp_audit

The audit trail (`expAudit`), where the kernel has one; without it the tool
is not registered.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | string | no | `recent` (default), `event`, `count`, `chain_status` |
| `id` | string | no | `event`: the event id (a ULID) |
| `channel` | string (enum) | no | `content`, `access`, `system`, `commerce`, `read` |
| `name` | string | no | Taxonomy name or pattern, e.g. `content.node.*` |
| `user_id` | integer | no | Only events of this user |
| `object` | string | no | Only events about `type:id`, e.g. `node:2` |
| `severity` | string (enum) | no | `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency` |
| `result`, `from`, `to`, `q` | string | no | Further filters, as in the audit console |
| `limit`, `offset` | integer | no | Paging, at most 100 per page (`maximum: 100` in the schema; a bridge call asking for more gets 100 and `applied_limit`/`requested_limit`) |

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
  `total_ex_vat`, `total_inc_vat`, `account_identifier`, `email` (`"[redacted email]"`) and
  `account_name` (`"[redacted]"`), and `redacted`.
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

The read side of the expservices bridge ([services.md](services.md)). Not registered without the
extension expservices (active for the siteaccess); with it but without `[Services] Enabled=true` it is
registered and answers why it serves nothing.

| Argument | Type | Meaning |
|---|---|---|
| `action` | string | `domains` (default), `describe`, `call` |
| `domain` | string | describe/call: the domain without the `exp` prefix, e.g. `node` |
| `method` | string | describe: one service; call: the service |
| `args` | object or array | call: the arguments by name (`{"node_id": 2}`) or in declared order |
| `limit`, `offset` | int | describe: paging |

`call` answers the service envelope `{ok, data, meta}` or `{ok: false, error: {code, message}}`; it runs as
`[Services] ServiceUserLogin` and refuses write services (they are `exp_service_write`).

A native ezjscore server function (`<class>::<function>` on `[Services] AllowedNativeFunctions[]`) may
write and reads the request itself, so it is treated like a write: it runs only behind the write gate
(never in bridge mode), **as the write account** (`[Security] WriteUserLogin`, refused when that account
is missing or disabled), and leaves an `AUDIT service.native` line. On a read-only server the call is
refused with the reasons the gate is closed.

### exp_dataset_export

Exports an anonymized dataset of this installation as a package (ZIP) below the var directory. The
whole feature, the rule file and the package format are described in [dataset.md](dataset.md).
**Off by default**: the shipped `[Tools] Disabled[]` lists it; it also needs `[Dataset]
AllowExport=true` and the policy `mcp/dataset_export` of the account the call runs as (the write
account when the write gate is open, otherwise `[Services] ServiceUserLogin`, else the anonymous
user). Not available through the in-process bridge. It reads the source only and writes the run
directory and the package; it is annotated without `readOnlyHint`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `rules` | string | for a new run | A rule file listed in `[Dataset] RuleFiles[]` (the configured entry or its file name). No other file can be named |
| `dry_run` | boolean | no | Default `true`: select and count only, write no package |
| `run_id` | string | no | 16 hex digits: continue this run; the other arguments are then taken from the run |

The export works in slices of `[Dataset] ToolSliceSeconds` (default 25). Output: `run_id`, `phase`
(`resolve`, `select`, `meta`, `objects`, `tables`, `scan`, `zip`), `progress`, `done`, `performed`,
`result` (`ok`, `dry-run`, `aborted`, `failed` once done), `dry_run`, `rule_file`, `counts`
(selected per kind), `bytes_estimate`, `package` (`file`, `path` relative to the installation root,
`bytes`, `sha256`, `available`), `summary` (sizes of the report lists: warnings, clear text
attributes, cut relations, rejected values, leak findings), `hint`; `aborted` or `error` when the run
stopped. Until `done` is true, call again with only `run_id`. A refused call (export off, policy
missing, rule file not listed or invalid, with `errors` per line) is an `error` answer. Every run
leaves an `AUDIT dataset.export` line.

A package with leak findings is never built through this tool: there is no `allow_findings`
argument. The rule file dismisses single false positives (`[Anonymize] LeakAllow[]`,
`LeakAllowLocation[]`, `LeakAllowEmailDomain[]`); the global override is
`bin/php/dataset_export.php --allow-findings` on the shell. A failed run answers the exception
class and a fixed text; the detail is in the run's `error.log`.

### exp_dataset_inspect

Inspects a dataset package without importing it. Read-only. In the profiles `system` and `all`.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `file` | string | no | A package file name inside `[Dataset] PackageDir` (default `<VarDir>/expmcp/dataset/packages`). `..` and paths outside it are refused. Omit to list the packages |
| `preflight` | boolean | no | Default `true`: also check this installation as import target |
| `mode` | `preserve` \| `remap` | no | The import mode the preflight checks for. Default `preserve` |

Without `file`: `package_dir`, `total` and `packages` (`file`, `bytes`, `modified`). With `file`: the package is
verified (manifest, sha256 and size of every entry, path and size caps) and the answer carries the
manifest, counts per kind (objects, nodes, classes, sections, languages, states, roles), the
datatypes it needs, the summary of its export report and a fresh leak scan (masked findings only; the deny list of the rule file the package was made with is applied when that file is listed in `[Dataset] RuleFiles[]`, found by its checksum, and the answer's `leak_scan.deny_list` says whether it was; otherwise the re-scan runs without one).
With the preflight: errors and warnings for id and remote id collisions, language id/locale
mismatches, missing datatypes, content beyond the kernel defaults, active workflow triggers and free
disk space, denied datatypes and objects, serialized class fields, file names and types, and roles
(full-access policies, assignments outside the package), each naming the ids concerned. A package
file of the wrong shape answers `valid: false` with the reason. The extracted copy is removed
afterwards. The table of checks is in [dataset.md](dataset.md#inspecting-a-package).

## Write tools

Registered only when all three gate conditions hold (`[Security] AllowWrite=true`,
`--allow-write`, stdio); on a read-only server `exp_system_info` lists each of
them under `tools.not_registered` with `write gate closed: <reasons>`. They act
as the account in `[Security] WriteUserLogin`, checked with that account's own
roles and policies the way the matching kernel view checks them; a disabled
write account is refused like a missing one. Every completed write is logged
as an `AUDIT` line, and the in-process object and view caches of the touched
objects are dropped afterwards so the next read is not stale.

Policy checks that depend on a language are made for that language, as the
kernel's views do: `exp_content_write` `create` checks `content/create` for
the language the object is created in (`language`, default the installation's
default language), `update` checks `content/edit` for the object's initial
language (the translation it changes). A role limited by Language therefore
refuses here as it does in the administration interface.

The write account cannot change its own standing through these tools: it
never changes its own groups (`exp_user_write` `assign_group` /
`remove_group`), never moves, swaps or adds or removes locations of itself or
of a group above it (`exp_location_write`), and never assigns roles to or
from itself or its groups (`exp_role_write`).

| Tool | Title | Destructive | Idempotent | Does |
|---|---|---|---|---|
| [`exp_content_write`](#exp_content_write) | Create, update or delete content | yes | no | `create` / `update` / `delete` content |
| [`exp_class_write`](#exp_class_write) | Change content classes | yes | no | `set_field` / `add_attribute` / `remove_attribute` / `set_attribute_field` on a class; `create` a class from a definition, `export` one |
| [`exp_user_write`](#exp_user_write) | Create or change user accounts | yes | no | `create` / `set_password` / `assign_group` / `remove_group` / `set_enabled` / `kill_sessions` / `unlock` on accounts |
| [`exp_cache_clear`](#exp_cache_clear) | Clear caches | no | yes | Lists caches and tags, or clears some or all |
| [`exp_autoload_regen`](#exp_autoload_regen) | Regenerate autoloads | no | yes | Runs `bin/php/ezpgenerateautoloads.php -e` |
| [`exp_trash_write`](#exp_trash_write) | Restore or purge trashed content | yes | no | `restore` / `purge` / `purge_all` |
| [`exp_content_job_write`](#exp_content_job_write) | Cancel a content job | yes | yes | `cancel` a background content job |
| [`exp_location_write`](#exp_location_write) | Move, copy, hide or reorder content | yes | no | `move` / `copy` / `add_location` / `remove_location` / `set_main` / `hide` / `unhide` / `swap` / `set_priority` / `set_sort` |
| [`exp_content_meta_write`](#exp_content_meta_write) | Change sections, states, translations and relations | yes | no | Sections, states, translations, always-available, initial language, relations, drafts, restoring a version, reindexing |
| [`exp_url_write`](#exp_url_write) | Change URL aliases and wildcards | yes | no | URL aliases and wildcards: add and remove |
| [`exp_role_write`](#exp_role_write) | Change roles and policies | yes | no | Role assignments and policies; off unless `[Security] AllowRoleWrite=true` |
| [`exp_section_write`](#exp_section_write) | Create, change or delete sections | yes | no | `create` / `update` / `delete` sections |
| [`exp_state_write`](#exp_state_write) | Create, change or delete object states | yes | no | `create_group` / `create_state` / `update` / `delete` object state groups and states |
| [`exp_dataset_import`](#exp_dataset_import) | Import a dataset package | yes | yes | Imports a dataset package in eight steps; off unless `[Dataset] AllowImport=true` |
| [`exp_service_write`](#exp_service_write) | Remote services (write) | yes | no | One allowlisted write service of expservices (not registered without expservices) |

"Destructive" and "Idempotent" are the MCP annotations `destructiveHint` and
`idempotentHint`; none of the write tools has `readOnlyHint`.

### exp_content_write

| Argument | Type | Used by | Meaning |
|---|---|---|---|
| `action` | `create` \| `update` \| `delete` | all, required | Operation |
| `parent_node_id` | integer | create | Node to create below |
| `class_identifier` | string | create | Class of the new object |
| `node_id` | integer | update, delete, create | update/delete: target node. create: the id of the new main node, only if free |
| `object_id` | integer | update, create | update: target object. create: the id of the new object, only if free |
| `remote_id` | string | update, create | update: target by remote id; create: remote id to assign |
| `attributes` | object | create, update | Values keyed by attribute identifier |
| `language` | string | create | e.g. `ger-DE`. Default: the siteaccess language |
| `move_to_trash` | boolean | delete | Default `true` |
| `confirm_nodes` | integer | delete | The node count a previous unconfirmed call reported |
| `format` | `string` \| `serialized` | create | How `attributes` values are read. `string` (default): the `fromString()` text of the datatype. `serialized`: the `<ezobject:attribute>` XML element of a package export (`serializeContentObjectAttribute()`), as a string |

Results:

- `create`: `action`, `performed`, `object_id`, `node_id`, `name`, `remote_id`, `format`.
  With `object_id` and/or `node_id` the object and its main node get exactly those ids (each only
  when free; a taken id is refused, never overwritten) and the object is published the way a
  dataset import publishes: **without workflow triggers and notifications**, queued for the search
  index (the answer says so in `note`). Without them it goes through the kernel's
  `content/publish` operation as before. On the fixed-id path the next free id is the higher of
  `MAX(id)+1` and the table's own counter (AUTO_INCREMENT, sequence), an object of a class with a
  denied datatype (`ezuser`, `ezinisetting`, `ezpackage`, `ezsubtreesubscription`) cannot be
  created, and database errors are exceptions that roll the create back.
  **A value the datatype rejects** is reported in `errors` (`[{attribute, reason}]`, with
  `performed: false` and an `error` naming the attributes) and **nothing is created**: values are
  checked before anything is written, and a value the datatype drops while storing rolls the create
  back. Up to 3.0.0 such a create answered with a generic failure.
  Permission is checked as `content/create` of that class under the parent,
  for the language of the new object (`language`, default the installation's
  default language).
- `update`: `action`, `object_id`, `name`, `version_before`,
  `version_after`, `updated_attributes`. Permission: `content/edit` for the
  object's initial language, which is the translation the update changes.
- `delete`: `action`, `node_id`, `object_id`, `name`, `affected_nodes`,
  `move_to_trash`, `performed`. Permission: `content/remove` on the object,
  then the kernel's own removal check (below).

Safety rules:

- **Deletion counts first.** The node count includes the whole subtree.
  When it is more than 1 and `confirm_nodes` does not equal it, nothing is
  deleted: the result has `performed: false`, `affected_nodes`,
  `confirmation_required: true` and a `message` asking to repeat the call
  with `"confirm_nodes": <count>`. A wrong
  number is refused the same way. A single node with no children is deleted
  on the first call.
- **The kernel's removal check applies.** Before removing, the tool asks
  `eZContentObjectTreeNode::subtreeRemovalInformation()`, as content/removeobject
  does before it offers the button. It refuses (with `performed: false`) when
  an object in the subtree is pending (being published), when the write
  account may not remove a node or every node below it, or when a node has
  more descendants than `content.ini [RemoveSettings] MaxNodesRemoveSubtree`
  (default 100); then remove smaller parts first.
- **Never the write account.** `delete` refuses the write account's object
  and every group or ancestor it takes its roles from (as `exp_location_write`
  does). `update` of the account's own object is allowed.
- **Unknown attribute identifiers are an error**, with the list of valid
  ones in `available`. The kernel would otherwise ignore them silently and
  report success.
- `create` and `update` need at least one entry in `attributes`.
- A failed update points at `var/log/error.log` (a required attribute is
  missing or a datatype rejected a value).

### exp_class_write

| Argument | Type | Used by | Meaning |
|---|---|---|---|
| `action` | `set_field` \| `add_attribute` \| `remove_attribute` \| `set_attribute_field` \| `create` \| `export` | all, required | Operation |
| `class_identifier` | string | all, required | Class to change; `create`: the identifier of the new class, equal to the definition's |
| `field` | enum | set_field | One of `contentobject_name`, `url_alias_name`, `is_container`, `always_available`, `sort_field`, `sort_order` |
| `value` | string | set_field, set_attribute_field | New value; for `is_searchable` one of `1`/`0`/`true`/`false`/`yes`/`no` |
| `attribute_identifier` | string | add/remove_attribute, set_attribute_field | Attribute identifier |
| `attribute_field` | enum | set_attribute_field | Attribute field to set; currently only `is_searchable` |
| `datatype` | string | add_attribute | Datatype string, e.g. `ezstring` |
| `name` | string | add_attribute | Display name. Default: the identifier |
| `is_required` | boolean | add_attribute | Default `false` |
| `confirm_objects` | integer | remove_attribute | The object count a previous unconfirmed call reported |
| `fields` | object | add_attribute | Raw attribute fields: `data_int1`-`4`, `data_float1`-`4`, `data_text1`-`5`, `data_text_i18n` (text, or locale => text), `serialized_data_text`, `category`, `is_searchable`, `is_information_collector`, `can_translate`, `placement` |
| `serialized` | string | add_attribute | The `<attribute>` element of the class package format; its datatype parameters are applied by the datatype (`unserializeContentClassAttribute()`). Explicit `fields` win |
| `definition` | object | create | The class definition as `export` returns it (the `classes/<id>.json` format of a dataset package): class fields, names, groups, attributes with their raw fields and/or `serialized` |
| `class_id` | integer | create | The id of the new class, only if free. Default: a new id |

Permission: the write account needs `class/update`; otherwise the error
suggests `exp_role_describe` with that login.

Results:

- `set_field`: `action`, `class`, `field`, `before`, `after`, `performed`.
- `add_attribute`: `action`, `class`, `attribute_identifier`,
  `attribute_id`, `datatype`, `objects_initialised` (the attribute is added
  to every existing object), `performed`. Unknown datatypes are refused with
  the registered ones in `available`; an existing identifier is refused. The
  denied datatypes `ezuser`, `ezinisetting`, `ezpackage` and
  `ezsubtreesubscription` are refused here and in `create` (use the class
  editor); `serialized_data_text` and the `serialized_*` fields of a
  definition must be serialized arrays of texts (objects are refused) and are
  serialized again before they are stored.
- `remove_attribute`: first call returns `performed: false`,
  `affected_objects`, `datatype`, `confirmation_required: true` and a
  `message` asking for
  `"confirm_objects": <count>`. **The count is required even when it is 0**:
  a missing `confirm_objects` never counts as confirming zero objects. With
  the matching count the attribute and its stored value in every object of
  the class are deleted, irreversibly and without going to the trash.
- `set_attribute_field`: `action`, `class`, `attribute_identifier`,
  `field`, `before`, `after`, `performed`. Changes class definition
  metadata only (`is_searchable` decides whether ezfind indexes the
  attribute); no stored object value is read or written. An unknown
  attribute is refused with `available`.
- `add_attribute` with `fields` / `serialized`: the same answer; a
  `serialized` element of another datatype, or one exported from an
  installation that could not serialize the datatype, is refused (give
  `fields` then).
- `create`: `action`, `performed`, `class`, `class_id`, `attribute_ids`,
  `warnings` (for example an attribute id that was taken and replaced by a
  new one) and, after a fixed-id insert, `sequences` (the database sequences
  moved past the new ids). A taken `class_id`, identifier or remote id is
  refused, never overwritten; leave out `remote_id` in the definition to get
  a new one. An unusable definition is refused with `problems`.
- `export`: `action`, `performed: false`, `read_only: true`, `class`,
  `class_id`, `definition`, `note`. The definition carries every attribute twice:
  the raw row (exact within one kernel) and `serialized` (portable: it names
  related classes by identifier). It leaves out the site URL and the
  creator's and modifier's login. For reading a class, `exp_class_describe` is
  the read tool; `export` exists so that `create` can be fed elsewhere.

### exp_user_write

Creates accounts and changes them. `exp_content_write` cannot do this: the
`ezuser` datatype takes `login|email|hash|hash_type` and no plain password.

| Argument | Type | Used by | Meaning |
|---|---|---|---|
| `action` | `create` \| `set_password` \| `assign_group` \| `remove_group` \| `set_enabled` \| `kill_sessions` \| `unlock` | all, required | Operation |
| `login` | string | all | create: the new login; otherwise the account to act on |
| `user_id` | integer | all but create | The account to act on, instead of `login` |
| `password` | string | create, set_password | Plain password, hashed with `[UserSettings] HashType` |
| `email` | string | create | Email address |
| `parent_node_id` | integer | create | User group node to create the account under |
| `group_node_id` | integer | assign_group, remove_group | User group node |
| `enabled` | boolean | set_enabled | `false` disables the account and drops its sessions |
| `attributes` | object | create | Other attributes of the user class, e.g. `first_name` |
| `confirm` | boolean | kill_sessions, unlock | Must be `true` |

Results carry `action`, `user_id`, `login` and `performed`, plus: `create`
`email`, `name`, `node_id`, `enabled`, `hash_type`, `groups`;
`set_password` `hash_type`; `assign_group` `group_node_id`, `node_id`,
`groups`; `remove_group` `group_node_id`, `removed_node_id`, `groups`;
`set_enabled` `enabled`, `enabled_before`; `unlock`
`failed_login_attempts_before`, `failed_login_attempts`, `locked`. Without
`confirm: true`, `kill_sessions` and `unlock` change nothing and answer with
`performed: false`, `confirmation_required: true` and a `message` asking for
it (`unlock` also reports
`failed_login_attempts`).

`kill_sessions` ends every session of the account (as the session view
setup/session). `unlock`
resets the failed-login counter that locks an account (the Reset button of
the user/setting view).

Permissions, as the kernel views check them:

| Action | Needs |
|---|---|
| `create` | `content/create` of the user class on the group node |
| `set_password`, `set_enabled` | `content/edit` on the user object |
| `assign_group` | `content/edit` on the account or the `content/manage_locations` policy (as content/action AddAssignment), and `content/create` of the account's class below the group |
| `remove_group` | `content/edit` on the account or `content/manage_locations` (as RemoveAssignment), then `canRemove` or `canRemoveLocation` on that location |
| `kill_sessions` | the `setup/administrate` policy |
| `unlock` | the `user/preferences` policy ("setting" is a view, not a policy function) |

Safety rules:

- **The user class comes from `[UserSettings] UserClassID`** and the hash
  type from `eZUser::hashType()`; nothing is hardcoded. The account
  attribute itself is refused in `attributes`, and unknown identifiers are
  an error with the valid list.
- **Passwords never leave the call**: not in the result, the log, the audit
  line or any error message.
- **Removing the last group is refused**, because an account with no
  location cannot be reached from the administration interface.
- **Disabling the write account itself is refused**, and so is changing its
  groups (`assign_group`, `remove_group`): the groups decide its roles.
  `kill_sessions` on the write account itself is refused as well.
- The per-user policy cache and the in-process account handle are purged
  after every write.

### exp_cache_clear

| Argument | Type | Meaning |
|---|---|---|
| `cache_id` | string[] | Cache ids to clear, e.g. `["content","template"]` |
| `all` | boolean | Clear every cache (like `ezcache.php --clear-all`) |
| `tag` | string[] | Clear every cache with these tags, e.g. `["template"]` (like `ezcache.php --clear-tag`) |
| `node_id` | integer | Clear the view cache of this node's object and of the nodes that depend on it, as a publish clears it |
| `image_aliases_for_object` | integer | Object id: remove the generated image aliases of its image attributes; the originals stay, and the aliases are made again when next shown |

- **No arguments lists the caches and clears nothing**: `cleared: false`,
  `available_caches` (each `id`, `name`, `enabled`), `available_tags`,
  `hint`. That is how the ids and tags are discovered; listing needs no
  policy.
- Every clearing call needs the **`setup/managecache`** policy of the write
  account (the policy of the cache view). One kind of clearing per call, in
  this order of precedence: `node_id`, `image_aliases_for_object`, `tag`,
  `all`, `cache_id`.
- `node_id`: `cleared: true`, `scope: "node"`, `node_id`, `object_id`.
- `image_aliases_for_object`: `cleared: true`, `scope: "image_aliases"`,
  `object_id`, `attributes`; an object without an image attribute is an error.
- `tag`: `cleared: true`, `tags`. Unknown tags are refused with
  `available_tags`, and nothing is cleared.
- `all: true`: `cleared: true`, `scope: "all"`.
- `cache_id`: `cleared: true`, `scope` (the ids). Unknown ids are refused
  with `available_caches`, and nothing is cleared.

Clearing the content cache on a busy site causes a rebuild load spike.

### exp_autoload_regen

No arguments. Needs the **`setup/setup`** policy of the write account, as the
extensions view of the administration interface ("Regenerate autoload
arrays"); without it the answer is `success: false` and an `error`. Runs
`bin/php/ezpgenerateautoloads.php -e` in a separate process (with the PHP
binary the server runs on) and returns `exit_code`, `success`, `output`
(colour codes removed, cut at 4000 characters) and a `note`: classes added by
the run are not visible to the running server until it is restarted.

### exp_trash_write

Restores or purges trashed content. `exp_trash` lists what is there.

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | `restore` \| `purge` \| `purge_all` | yes | Operation |
| `object_id` | integer | restore, purge | The trashed object |
| `parent_node_id` | integer | no | restore: where to restore. Default: the original parent |
| `confirm` | boolean | purge | Must be `true`; purging is irreversible |
| `confirm_objects` | integer | purge_all | The number of objects in the trash, as a call without it reports |

Results:

- `restore`: `action`, `object_id`, `node_id`, `parent_node_id`, `name`,
  `performed: true`. Needs `content/restore` on the object **and
  `content/create` of its class below the target node**, as
  kernel/content/restore.php checks it; `content/restore` alone is not
  enough. Follows the kernel's own restore sequence (reassign, back to draft,
  restore attributes, republish, drop the trash entry). If a workflow halts
  the publish, the object stays in the trash and the result says so.
- `purge` without `confirm: true`: `performed: false`,
  `confirmation_required: true` and a `message` that repeats the object name
  and asks for `"confirm": true`. With it:
  `performed: true`. Needs `content/remove` on the object; when only the trash
  row is left and the object cannot be loaded, it needs `content/cleantrash`
  instead. The permission is checked first, the confirmation preview included
  (before, a trash row without its object was purged with no check at all).
- `purge_all`: empties the whole trash in batches of 50, each a transaction
  (the kernel's trash service, as `bin/php/trashpurge.php`). Needs the
  `content/cleantrash` policy and `confirm_objects` equal to the current
  number of trashed objects; a call without it reports the number and
  changes nothing.

Every completed action writes an AUDIT line.

## Tier 3 write tools in detail

All of them are registered only behind the write gate (`[Security] AllowWrite=true`, `--allow-write`,
stdio), run as `[Security] WriteUserLogin`, check that account's rights the way the matching kernel view
does, write an `AUDIT <area>.<action>` line to the server log and the audit event
`system.mcp.<area>.<action>` where the kernel has an audit trail, and drop the in-process caches of the
objects they touched.

Operations on a subtree touch every node below the one named. Above one node they need `confirm_nodes`
equal to that number (a call without it answers with `affected_nodes`, `confirmation_required: true` and
changes nothing; the same holds for `confirm: true` of `remove_translation`, `remove_drafts` and
`restore_version`). From
`content.ini [ContentJobSettings] SynchronousLimit` nodes on they run as a background content job: the
answer then is `{mode: "job", job_id, state, nodes}` and `exp_content_job` follows it. `mode` chooses:
`auto` (default), `now` (refused above `NowLimit` nodes) or `job`.

### exp_content_job

Background content jobs of the kernel (`expContentJob`). Read-only. Not registered where the kernel
has no content jobs.

| Action | Arguments | Answer |
|---|---|---|
| `list` (default) | `state` (`queued`, `running`, `done`, `failed`, `cancelled`), `mine` (the write account's own; needs write access), `limit`, `offset` | `{synchronous_limit, total, offset, limit, returned, has_more, items: [{job_id, type, state, description, user_id, progress, created, finished, error, can_cancel}]}` |
| `status` | `job_id`, `log_lines` (default 20, 0 to 200) | the job with progress, result, `worker_alive` and the last log lines |

A job record carries an `error` field of its own (why a failed job failed); that is data, not a failed
call (`job_id` marks the answer as a record, see [Errors](#conventions-shared-by-all-tools)). Asked for
`cancel`, the tool answers that cancelling is `exp_content_job_write`.

### exp_content_job_write

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `action` | `cancel` | yes | Always `cancel` |
| `job_id` | string | yes | The job to cancel |

Stops a queued, running or failed job; a running job stops after the worker's current batch. Allowed
for the write account's own jobs, or with the `content/jobs` policy. Not registered where the kernel
has no content jobs.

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
| `set_priority` | `node_id`, `priority` | operation `content/updatepriority` | edit on the **parent** node (priorities belong to the parent's list of children, as content/action UpdatePriorityButton) |
| `set_sort` | `node_id`, `sort_field`, `sort_order` | operation `content/sort` | edit on the node. `sort_field`: `path`, `published`, `modified`, `section`, `depth`, `class_identifier`, `class_name`, `priority`, `name`, `modified_subnode`, `node_id`, `contentobject_id`; `sort_order`: `asc` (default) or `desc` |

Every answer carries `action`, `mode` and the changed node(s) as
`{node_id, parent_node_id, object_id, name, is_main, hidden, invisible, priority, sort_field, sort_order, path_string, url_alias}`.

`move`, `add_location`, `remove_location` and `swap` refuse the write account's own object and every
user group above it (`Object N is the write account '...' or a group above it; expmcp never moves it
...`): its locations decide its groups and with them its roles. Do that in the administration
interface.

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
| `alias_remove` | `path` | for every target the path holds: edit on the node it leads to, or `content/urltranslator` for an alias to a module URL or to a node that is gone |
| `wildcard_add` | `source` (with `*`), `destination` (`{1}`, `{2}` ... for the stars), `type` forward or direct, `force` | `content/urltranslator` |
| `wildcard_remove` | `source` | `content/urltranslator` |

A path or source that is taken is refused unless `force: true`, and even then only a custom alias or
wildcard is replaced. Replacing removes the old alias, so `force` needs the right `alias_remove` would
need on **every** target the path held, checked before anything changes; the view cache of each
replaced target is expired as well. A node's generated URL (and its history) is never replaced or removed; it follows the
node's name. Calls `eZURLAliasML::storePath()` / `removeSingleEntry()` and `eZURLWildcard`, then expires the
node's view cache or the wildcard cache.

### exp_role_write

Off unless `[Security] AllowRoleWrite=true` (default false); every action answers that it is off.

| Action | Arguments | Kernel | Policy |
|---|---|---|---|
| `assign` / `unassign` | `role` or `role_id`; `target_object_id` (user or user group) or `login`; `limit_identifier` Subtree or Section with `limit_value` (node id or section id; assign only); `confirm: true`; `confirm_users` for a group | `eZRole::assignToUser()` / `removeUserAssignment()` | role/assign |
| `add_policy` | `role` or `role_id`, `module`, `function`, `limitations` (identifier => values), optional `policy_id` (only when free) | `eZRole::appendPolicy()` | role/update |
| `remove_policy` | `role` or `role_id`, `policy_id` | `eZPolicy::removeThis()` | role/update |
| `create_role` | `role` (the name), optional `role_id` (only when free) | `eZRole::create()->store()` | role/create |

**Fixed ids.** `create_role` with `role_id` and `add_policy` with `policy_id` use that id only when it
is free; a taken id is refused with what holds it, never overwritten. After such an insert the
database sequence is moved past the new id and the answer carries `sequences`.

**Limitations are validated** against the function's own definition (the `FunctionList` of the
module's `module.php`, as role/edit offers them): the identifier must be one the function knows
(`Class`, `ParentClass`, `Section`, `Subtree`, `Node`, `StateGroup_<identifier>`, `Owner`, `Group`,
`Language`, `SiteAccess`, `ParentOwner`, `ParentGroup`, `ParentDepth`, `NewSection`, `NewState`,
`UserSection`, ...), and each value one the kernel would list for it; otherwise the error names what
is allowed. `module` or `function` `*` takes no limitations. Values are given as node ids for both
`Subtree` and `Node`: **`Subtree` values are stored as the node's path string** (`/1/2/60/`), as
role/policyedit does after browsing, **`Node` values stay node ids**, as the kernel stores them; a
node that does not exist is refused. Values that cannot be listed are accepted with a `warnings`
entry.

Never assigns to or from the write account or a group it belongs to, and never changes a policy of a role it
holds. The kernel's `PreventPrivilegeEscalation` (`expRoleGrantCheck`) applies as in role/assign and
role/edit. After a change the role caches are expired, the affected accounts' policy caches purged and the
content view cache cleared, as the role views do. Writes run with database errors as exceptions and
roll back; a database error never stops the process (the same holds for `exp_section_write` and
`exp_state_write`).

### exp_service_write

Not registered without the extension expservices. Calls one write service of expservices as the write account, only when `[Services] AllowedWriteServices[]`
lists it (`<domain>::<method>`, patterns allowed; empty refuses all). `domain` and `method` are required,
`args` are the URL arguments by name or in order, `post` the POST fields. The answer is the service
envelope. Audited as `service.call`, and by expservices as `service.<domain>.<method>`. See
[services.md](services.md#security-model).

## Dataset and structure write tools

Added in 4.0.0, for rebuilding an installation with fixed ids ([dataset.md](dataset.md)). Like the
other write tools they are registered only behind the write gate, run as `[Security]
WriteUserLogin`, write an `AUDIT` line and are in the profiles `system` and `all`.

### exp_section_write

| Action | Arguments | Policy |
|---|---|---|
| `create` | `name`, `identifier` (a letter, then letters, digits or `_`; unique), optional `navigation_part_identifier` (default `ezcontentnavigationpart`), optional `section_id` (only when free) | section/edit |
| `update` | `section_id` plus any of `name`, `identifier`, `navigation_part_identifier` | section/edit |
| `delete` | `section_id`, `confirm: true` | section/edit |

`delete` is refused while anything uses the section (objects, Section policy limitations,
Section-limited role assignments, as `eZSection::canBeRemoved()` decides); the answer counts each. A
taken `section_id` is refused, never overwritten; after a fixed-id insert the sequence is corrected.

### exp_state_write

| Action | Arguments | Policy |
|---|---|---|
| `create_group` | `identifier`, `translations`, optional `group_id` (only when free) | state/administrate |
| `create_state` | `group_id`, `identifier`, `translations`, optional `state_id` (only when free), optional `priority` | state/administrate |
| `update` | `group_id` or `state_id`, plus any of `identifier`, `translations`, `priority` (a state's position in its group) | state/administrate |
| `delete` | `group_id` or `state_id`; `confirm_objects` equal to the number of linked objects | state/administrate |

`identifier`: `a`-`z`, `0`-`9` and `_`, at most 45 characters, unique (a state within its group).
`translations` maps a locale to `{"name", "description"}`, e.g. `{"eng-GB": {"name": "Draft"}}`; on
create the first locale is the default language, on update an empty name and description remove
that translation. Internal groups (identifier `ez...`, such as `ez_lock`) are refused.

**The first state of a group** gets priority 0, is the group's default state, and every object that
has no state of the group yet is linked to it (the answer says how many). The tool does that itself
because the kernel skips it for a state stored with a preset id. A later state is appended unless
`priority` names a free position; `update` with `priority` moves a state and renumbers the group.
`delete` is refused while a policy limitation names the state or group, and while objects are linked
unless `confirm_objects` equals their number.

### exp_dataset_import

Imports a dataset package into this installation: languages, sections, states, classes, content,
roles, policies, test users and extra tables, in eight steps ([dataset.md](dataset.md#import)).
Annotated destructive and idempotent (a repeated import updates instead of duplicating).

Gates: the write gate; `[Dataset] AllowImport=true`; the write account holds the policy `*/*` (the
import creates roles and policies, so a limited account could widen its own rights); for step 5
(roles and policies) also `[Security] AllowRoleWrite=true`; and the preflight must pass. The package
is treated as untrusted input; what the import refuses is listed in
[dataset.md](dataset.md#what-an-import-refuses).

| Argument | Type | Required | Meaning |
|---|---|---|---|
| `file` | string | for a new run | A package file name inside `[Dataset] PackageDir` |
| `mode` | `preserve` \| `remap` | no | `preserve`: keep the package's ids; the target must be an otherwise empty installation. `remap`: the target allocates ids. Default: the mode the package recommends (the rule file's `[Dataset] Mode`, recorded in the manifest), `preserve` if it records none. The answer carries `mode` and `mode_source` (`request`, `manifest` or `default`) |
| `dry_run` | boolean | no | Default `true`: preflight and planned counts per step; nothing is written |
| `steps` | array of integers 1-8 | no | Run only these steps. Default: all |
| `skip_existing` | boolean | no | Leave records that exist already alone instead of updating them. Default: `true` in remap mode, `false` in preserve mode (existing records are updated; the dry run lists them under `existing`) |
| `confirm_objects` | integer | real run | The object count the dry run reported; a real run is refused without it or with another number |
| `confirm_package` | string (64 hex digits) | real run | The `package_sha256` the dry run reported; a real run is refused without it or when the package differs |
| `run_id` | string | no | Continue this run; the other arguments are then taken from the run (a differing one is refused with `mismatch`) |
| `rules` | string | no | A rule file of `[Dataset] RuleFiles[]` for the `[Import]` options. Default: the rule file the package was made with, when a file with its checksum is listed |

Steps: 1 meta (languages, sections, states), 2 classes, 3 tree (objects and nodes), 4 relations,
5 roles and policies, 6 test users, 7 extra tables, 8 finish (aliases, search index queue,
sequences, caches).

Dry run answer: `objects`, `package_sha256`, `planned` (counts per step), `preflight` (`ok`, errors,
warnings), `existing` (records the run would update or leave alone: count, action, per kind the
count and the first 50 ids, a message), `skip_existing`, `rules`, `warnings`, `ready`, `next` (the
exact call to make) and, above `[Dataset]
ToolMaxObjects`, a `recommendation` to use `bin/php/dataset_import.php`. A real run works in slices
of `[Dataset] ToolSliceSeconds`: until `done` is true the answer carries `run_id`, `next_step`,
`steps_completed` and the counts so far; call again with only `run_id`. The final answer: `steps`
(counts per step), `counts`, `warnings`, `rejected` (values a datatype did not take), `preflight`,
`rules`, `result_file`; in remap mode `mapping`, `unmapped`, `ini_override_proposal` (INI text,
**never written**) and `ini_override_note`; after step 8 `index_hints` (what to run to index the
imported objects). A refused import (`refused` by the preflight) writes nothing. A failing step is
rolled back and answered with `failed_step` and `error`; the next call with the `run_id` tries it
again, and after three failures of one step the run ends with `done: true` and `error`.

## Generated service tools

With expservices active and `[Services] Enabled=true`, every declared service becomes a tool of its own:
`exp_svc_<domain>_<method>` (`exp_svc_node_children`, `exp_svc_urlalias_for_node`, ...). Its description
is the service's summary with the service name, its access rule and what it returns; its input schema
comes from the declared typed arguments, with `required` taken from the service code. Read services run
as `[Services] ServiceUserLogin`; write services exist only behind the write gate and on the allowlist.
How names, schemas and permissions are derived: [services.md](services.md).

Their annotations: `title` `<domain> service: <domain>_<method>`, `readOnlyHint` and `idempotentHint`
true for read services, `destructiveHint` as the service declares it for write services, `openWorldHint`
false. Their answers pass through the same presenter as the native tools: compact JSON, the
`ResponseMaxBytes` net and `isError: true` for an error answer.

List them:

```bash
php bin/php/console ext:expmcp:tools -s <siteaccess> --generated
php bin/php/console ext:expmcp:tools -s <siteaccess> --generated --profile=content --active
php bin/php/console ext:expmcp:call  -s <siteaccess> --tool=exp_service --args='{"action":"describe","domain":"node"}'
```

The profile decides which of them a client sees ([profiles.md](profiles.md)).

