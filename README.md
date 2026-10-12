# expmcp

An MCP server that exposes the running Exponential kernel as tools for an AI
agent. It reports **runtime state** — resolved configuration, actual content,
index contents — which is not derivable from reading the source tree.

Built on [`php-mcp/server`](https://github.com/php-mcp/server) (MIT). Both the
stdio and the streamable HTTP transport serve the same tool set.

## Status

Version 0.3.1. **47 native tools** (37 read-only, 10 write tools behind a
three-way gate) and, where the extension expservices is active, **one generated
tool per remote service** (`exp_svc_<domain>_<method>`, over a thousand on a full
Exponential 6 installation). Tool **profiles** choose what a server registers, so
a client with a tool cap sees a fitting selection: `core` (the default, 28
tools), `content`, `users`, `system`, `shop`, `services`, `all`. Both transports
verified end to end against a live kernel. Ten read tools are **bridge-safe**:
another extension can call them in process as the signed-in user, limited to
what that user may read ([doc/bridge.md](doc/bridge.md)).

Around the server: an administration module (Setup > MCP) with dashboard,
tool list, console, log viewer, resolved settings and self-test; command line
tools (`./console ext:expmcp:*`); and a cronjob part `mcp` for log rotation,
cleanup and a periodic self-test. See [Administration](#administration).

Up to 0.2.0 the extension was called **ezmcp**, its tools `ez_*` and its
settings file `ezmcp.ini`. Old tool names, `ezmcp.ini` files and the old
entry point keep working through `[Compatibility]` in `expmcp.ini`; see
[doc/upgrading.md](doc/upgrading.md).

No eep code is bundled. eep was read as a reference for kernel call sequences
and its bootstrap shape; everything here is written fresh, which keeps expmcp at
GPL-2.0 as declared in `extension.xml` rather than inheriting eep's GPL-3.

## Installation

Requires PHP 8.1+. All commands run from the **repository root**.

**1. Install the dependency.**

```bash
composer install
```

This pulls `php-mcp/server:^3.3` and ReactPHP. `expmcp` has no dependency on
other extensions — `exp_solr_query` needs `ezfind` to be active for the
siteaccess, but reports that as an error rather than failing to start, so load
order does not matter here.

Alternatively, install the dependency into the extension itself
(`cd extension/expmcp && composer install`), using its own `composer.json`.
The server loads `extension/expmcp/vendor/autoload.php` after the root
autoloader, so the root project needs no change.

**2. Activate the extension** in `settings/override/site.ini.append.php`:

```
[ExtensionSettings]
ActiveExtensions[]=expmcp
```

**3. Regenerate the extension autoloads.**

```bash
php bin/php/ezpgenerateautoloads.php -e
```

Not optional, and the step most likely to be missed: `var/autoload/ezp_extension.php`
is generated rather than committed, so on a fresh checkout no `expmcp*` class is
resolvable and the server aborts during bootstrap.

**4. Clear the caches.**

```bash
php bin/php/ezcache.php --clear-all
```

**5. Configure the siteaccess allowlist.** The shipped
`extension/expmcp/settings/expmcp.ini.append.php` is the extension default and
should not be edited. Create `settings/override/expmcp.ini.append.php` instead:

```php
<?php /* #?ini charset="utf-8"?

[Security]
AllowedSiteAccesses[]
AllowedSiteAccesses[]=exponential
AllowedSiteAccesses[]=exponential_admin

*/ ?>
```

The list is fail-closed — a siteaccess that is not on it is refused by every
tool, including the read-only ones. The shipped default is empty, so out of the
box expmcp answers nothing until this step is done: the names belong to the
installation, not to the extension. The leading `AllowedSiteAccesses[]` resets
whatever was inherited; without it your entries are appended to it.

List every siteaccess you want reachable, not just the one the server starts
under: `exp_ini_resolve` can be asked for any of them, and it is this list that
decides, not the `--siteaccess` the process booted with.

**6. Verify against the live kernel.**

```bash
php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential
```

The probe exits non-zero if any expectation failed. A green run means the
handshake works, the registered tools match `tests/acceptance-cases.json`
exactly, and every tool passed at least one real call.

### Enabling write access

Read-only needs nothing beyond the above. Writes require all three conditions
below; the startup log names whichever one is missing.

1. **Create or pick a user account** for the writes to run as. Its own
   `eZUser`/`eZRole` policies are the only permission model — expmcp adds none.
   Check what it may do first:

   ```bash
   php extension/expmcp/bin/php/server.php --siteaccess=exponential
   # then, from the client: exp_role_describe {"login": "<account>"}
   ```

2. **Name it** in `settings/override/expmcp.ini.append.php`:

   ```
   [Security]
   AllowWrite=true
   WriteUserLogin=<account>
   ```

3. **Start with `--allow-write` on the stdio transport:**

   ```bash
   php extension/expmcp/bin/php/server.php --siteaccess=exponential --allow-write
   ```

`--allow-write --transport=http` is refused outright, not downgraded — see
[Security](#security) for why.

## Running

```bash
# stdio — for a local agent that launches the server itself
php extension/expmcp/bin/php/server.php --siteaccess=exponential

# streamable HTTP — for a remote server
php extension/expmcp/bin/php/server.php --siteaccess=exponential --transport=http --port=8080
```

| Option | Meaning |
|---|---|
| `--siteaccess=<name>` | Siteaccess to run under (required) |
| `--transport=stdio\|http` | Default from `expmcp.ini` |
| `--host=<ip>` | HTTP only; loopback addresses only, see below |
| `--port=<n>` | HTTP only, default 8080 |
| `--path=<path>` | HTTP only, default `/mcp` |
| `--allow-write` | Arms write tools — also needs `[Security] AllowWrite=true` |

### Registering with an MCP client

Clients that launch stdio servers themselves usually read a JSON file naming
the command. The shape below is the common one; put it where your client
expects it (often `.mcp.json` in the project root):

```json
{
  "mcpServers": {
    "expmcp": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=exponential"]
    },
    "expmcp-admin": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=exponential_admin"]
    }
  }
}
```

One process serves one siteaccess for everything except `exp_ini_resolve`, so a
second entry is how the admin siteaccess becomes reachable for the other tools.
The two processes are independent: each boots its own kernel and holds its own
caches, and neither can see the other's state.

For a remote instance, point at the proxied HTTPS URL instead:

```json
{ "mcpServers": { "expmcp": { "url": "https://mcp.example.com/mcp" } } }
```

## Security

### ⚠️ The HTTP transport has no authentication and no Origin check

This is a property of `php-mcp/server` 3.3.0, not a configuration mistake:

- The transport hardcodes `Access-Control-Allow-Origin: *`
  (`StreamableHttpServerTransport.php:157`) and validates no `Origin` header.
- Its request handler is `private`, and the version installed here accepts no
  middleware, so expmcp cannot insert an auth check of its own.

**Consequence:** binding to loopback does *not* make the HTTP transport safe on
a workstation. Any web page open in a browser on that machine can POST to
`http://127.0.0.1:8080/mcp` and drive the server — the exact DNS-rebinding
scenario the MCP specification tells servers to defend against. Once Phase 2
lands write tools, that becomes write access to the CMS.

Therefore:

- **On a workstation, prefer the stdio transport.** It has no network surface.
- **On a server, terminate at a reverse proxy** that validates `Origin`,
  requires credentials, and does TLS. The entry point refuses to bind anything
  but a loopback address to keep the proxy in the path.

Sketch:

```nginx
location /mcp {
    if ($http_origin !~ "^https://(app\.example\.com)$") { return 403; }
    auth_request /mcp-auth;            # or a static bearer check
    proxy_pass http://127.0.0.1:8080/mcp;
    proxy_http_version 1.1;
    proxy_buffering off;               # required if EnableJsonResponse=false
}
```

### Write gate

Write-capable tools require **three independent conditions**. If any is unmet,
they are not registered at all — they do not exist to the client:

1. `[Security] AllowWrite=true` in `expmcp.ini`,
2. `--allow-write` on the command line, and
3. the **stdio** transport.

Condition 3 follows from the HTTP finding above: a transport that authenticates
nobody must not carry write access. Passing `--allow-write --transport=http`
does not silently downgrade to read-only — the server refuses to start and says
why, because an operator who believes they have write access and does not is
worse off than one who gets an error.

The startup log states which condition closed the gate:

```
INFO  Read-only: [Security] AllowWrite is not "true" in expmcp.ini
```

Write operations run as `[Security] WriteUserLogin` through the regular
`eZUser`/`eZRole` policy check — expmcp implements no permission model of its
own. With an unprivileged account the refusal is the account's, not expmcp's:

```
"error": "The write account 'anonymous' may not create 'folder' under node 2."
```

Every completed write is logged as an audit line:

```
WARNING  AUDIT content.delete {"node_id":455,"object_id":585,
                               "affected_nodes":2,"move_to_trash":true,"account":"admin"}
```

### Admin module

The console and the self-test of Setup > MCP start the server as a separate
process, without `--allow-write`, so the administration interface cannot run a
write tool; the console additionally refuses every tool that the factory
registers as a write tool or `tests/acceptance-cases.json` names as one.
Running anything needs the `mcp/console` policy and a valid form token.

### Siteaccess allowlist

`[Security] AllowedSiteAccesses[]` gates every tool, including read-only ones.
An empty list denies everything; the default is fail-closed.

The gate is applied to the siteaccess actually being read, not to the one the
process started with, so `exp_ini_resolve`'s `siteaccess` argument cannot reach
past the list. A name that is allowlisted but not in
`[SiteAccessSettings] AvailableSiteAccessList` is refused as well: it would
otherwise resolve against the bare `settings/` layer and look like a real
answer.

### Secrets are redacted in every answer (#756)

Whatever a tool returns ends up verbatim in the calling model's context, and
from there in session transcripts. Until #756 `ez_ini_resolve` handed out API
keys, `SearchServerUserPass`, `MargeriteSecret` and the database password in
clear, `ez_content_get` on a user object returned the password hash, and
`ez_log_tail` any line in which a header or `password=` had been logged.

Every tool answer and every error message now goes through `expMcpRedactor`,
called from `expMcpToolBase::guard()` — the one path all tools take:

- **By name.** A value whose key looks like a secret is replaced by
  `[redacted: set, n chars]` or `[redacted: empty]`. A name is compared in
  lower case with everything but letters and digits removed, and counts as
  secret when it ends in `key`, `secret`, `password`, `passwd`, `pwd`, `pass`,
  `token`, `credential(s)`, `authorization`, `passwordhash`, `salt`,
  `passphrase`, `cookie`, `sessid` or `dsn` (plural included) — so `ApiKey`, `APIKey`, `api_key`,
  `X-Api-Key` and `SearchServerUserPass` all match. The same applies to the
  `value` beside a `setting`/`element`/`identifier`/`name`/`field` that carries
  such a name, which is how `ez_ini_resolve` and `ez_content_get` report
  values. Arrays keep their keys and shape; only the leaves are masked.
- **In free text** (log lines, error messages, INI values, Solr fields):
  credentials in URLs (`https://user:pass@host` → `https://[redacted]@host`),
  `Authorization:`/`Cookie:` headers, `Bearer …`, JWTs, bcrypt/argon2 hashes,
  PEM private keys, and `name=value`, `name: value`, `"name": "value"`,
  `[name] => value` with a secret name.
  Since #818 also JSON-escaped (`password=\"…\"`, `https:\/\/user:pass@…`,
  JSON inside a JSON string, as `ezfindrag` logs its errors), values that are
  an array or object (`"ApiKeys":[…]`, print_r `Array ( … )`) up to the
  matching bracket, and URL credentials up to the *last* `@` (`user:pa/ss@`,
  `user:p@ss@`), PHP's own dump formats (`var_dump` as written by
  `eZDebug::dumpVariable()`, `var_export`), any depth of JSON escaping
  (`\"`, `\\\"`, …) and PGP keys (`PRIVATE KEY BLOCK`). Token counts are
  not secrets: `MaxTokens`/`PlanMaxTokens` and `prompt_tokens`/
  `completion_tokens`/`total_tokens` stay readable. Known gap: a purely numeric password that contains `/`
  (`user:12/34@db`) looks like a port and stays.
- **Nothing of the value survives** — no prefix, no suffix, no hash of it; the
  length is all that is reported. If a pattern fails (backtrack limit on a huge
  string), the whole text is replaced rather than passed through unchecked.

Tool-specific parts, because only the tool knows the structure:
`ez_ini_resolve` masks a secret setting itself so that `defined_in` and
`origins` stay readable — "which layer sets `MargeriteSecret`" is still
answered. `ez_content_get` drops the hash field from the `ezuser` datatype's
`login|email|hash|hash_type|enabled` string (an md5 hash of the old hash types
looks like any `remote_id`; no text pattern could find it). `ez_log_tail`
applies its `contains` filter to the redacted line, so the filter cannot be
used to guess a secret character by character, and it carries a PEM state
across lines (`expMcpRedactor::redactLines()`/`redactLine()`, #818): a private
key spans many lines and only the first has the `BEGIN`; a window that starts
inside a block treats everything before the `END` as key. That is deliberately
too much rather than too little: an `-----END … PRIVATE KEY-----` marker that
appears in prose (a log line quoting it) also blanks the window lines before it. Text is redacted before it is
truncated, so a cut cannot leave a fragment the patterns no longer recognise.

**There is no switch to turn this off** — no tool parameter, no INI setting.
`[RedactionSettings] AdditionalSecretNames[]` in `expmcp.ini` can only *extend*
the list; exemptions (`CharsPerToken`, `PublicKey`, …) live in
`expMcpRedactor::NON_SECRET_NAMES` / `NON_SECRET_SUFFIXES`, where a review sees
them. Whoever really needs a value reads the INI on disk.

The server log gets the same treatment: `expMcpLogger` redacts message and
context before writing `var/log/expmcp.log`, so the SDK's tool exceptions, the
kernel's captured stray output and bootstrap errors are covered whoever logs
them.

`tests/phpunit/unit/ExpMcpRedactionCoverageTest.php` fails when a registered
handler does anything other than return a tool's `run*` method, or when a
public tool method returns without `$this->guard()` — i.e. when a new tool
would output past the redaction.

## Tools

### Read-only — always available

| Tool | Answers |
|---|---|
| `exp_system_info` | Siteaccesses, active extensions, database handler and connection state, versions |
| `exp_ini_resolve` | What is setting X for siteaccess Y, **and which file it came from** — `siteaccess` may name any allowlisted one |
| `exp_template_resolve` | Which `.tpl` actually renders this, which candidates were tried, which override wins — for the started siteaccess only |
| `exp_class_list` | What content classes exist |
| `exp_class_describe` | The attribute layout of a class, with datatypes and flags |
| `exp_content_query` | What content exists below a node, filtered by class and depth |
| `exp_content_get` | The full data map of one object |
| `exp_fetch` | What fetch functions a module offers, their parameters, and their results |
| `exp_solr_query` | What is actually in the Solr index |
| `exp_log_tail` | What the running system logged |
| `exp_role_describe` | Roles, policies, and **why an account may or may not do something** |
| `exp_trash` | What is in the trash (`list`; `restore`/`purge` need write access) |
| `exp_user_get` | One account: email, enabled state, groups, roles, hash type — never the hash |
| `exp_content_versions` | The versions of an object, one version's values, drafts and pending versions |
| `exp_content_relations` | Locations of an object, what it relates to, what relates to it |
| `exp_url` | Where a path leads, the aliases of a node, wildcards, external links |
| `exp_content_meta` | Sections, object states, languages, tags, and where one object stands |
| `exp_siteaccess` | The siteaccesses, the settings of an allowed one, which one an address reaches |
| `exp_access_check` | Whether a user may read/edit/remove content, and which limitation refuses it |
| `exp_module` | Modules, their views and policy functions |
| `exp_extension` | Active extensions in load order, and what one ships |
| `exp_cache_info` | Caches with size on disk, OPcache and APCu state |
| `exp_search` | The site search, as the service account sees it |
| `exp_workflow` | Workflows, triggers, processes, pending actions, the publishing queue |
| `exp_cronjob` | Cronjob parts, last runs, stale content jobs |
| `exp_catalog` | Datatypes, template operators and functions, workflow event types, image aliases, limitations |
| `exp_template_inspect` | Overrides, a syntax check, the templates of a design |
| `exp_render` | A node or template rendered (off by default) |
| `exp_db_schema` | Tables, DDL as text, difference to the shipped schema |
| `exp_system_check` | Setup tests, file consistency, schema, translations, PHP |
| `exp_audit` | The audit trail, personal data redacted |
| `exp_media` | Image aliases and files of an object, missing binaries |
| `exp_commerce` | Orders, products, currencies, VAT, customer data redacted |
| `exp_info_collection` | Information collections, values hidden |
| `exp_inventory` | Packages, RSS, notification handlers, session counts |
| `exp_service` | The expservices domains and services; calls read services |
| `exp_content_job` | Content jobs: list, status; cancel needs write access |

Notes on behaviour that is easy to get wrong:

- **`exp_ini_resolve` takes an optional `siteaccess`,** so one process can
  compare `exponential` against `exponential_admin` without a second server. It resolves through
  `eZSiteAccess::getIni()`, which builds the foreign environment on eZINI
  instances that carry their own override directories, so a call for one
  siteaccess cannot change what the next call for another one sees — the probe
  asserts that by alternating between the two. Omitting the parameter keeps the
  started siteaccess, so existing calls behave exactly as before.
- **`exp_template_resolve` deliberately has no `siteaccess` parameter.** Design
  base discovery is not siteaccess-clean in the kernel: `allDesignBases()` takes
  a siteaccess, but the extension list it searches comes from
  `designExtensions()`, which reads `design.ini` for the *booted* siteaccess.
  Measured on an installation whose admin siteaccess brings its own design
  extension, `node/view/full.tpl` for that siteaccess resolves to
  `design/admin/…` from a frontend-booted process but to the extension's own
  design from an admin-booted one — a wrong answer that looks exactly like a
  right one. Worse, with `[DesignSettings] DesignLocationCache=enabled` that
  wrong list is written to the shared design-base cache and would then mislead
  the live site. Use a second server entry (see above) for another siteaccess's
  templates.
- **`exp_ini_resolve` reports provenance under `defined_in`** (scalars) and
  `defined_in_files` (arrays). For arrays it also returns per-element origins,
  but placement records and merged values do not correspond one to one —
  `ResetArrays[]` and overrides make the counts diverge, which the tool states
  explicitly rather than papering over.
- **`exp_solr_query` defaults `fl` to `*`.** Without an explicit field list this
  core's request handler returns documents with no fields, which reads as
  "found but empty". Dense vector fields are replaced by
  `<vector, N dimensions>` so a page of floats cannot swamp the response.
- **`exp_fetch` only executes fetches declared read-only** in their
  `function_definition.php`. Anything else is described but refused.
- **`exp_log_tail` is confined to `var/log`** by real-path containment, so a
  name like `../../settings/...` is rejected rather than served.
- All list-style tools clamp to `[ToolSettings]` limits (default 25, max 200)
  and report `total` separately from what they returned.

### Write — only when the gate is open

| Tool | Does |
|---|---|
| `exp_content_write` | `create` / `update` / `delete` content |
| `exp_class_write` | `set_field` / `add_attribute` / `remove_attribute` on a content class |
| `exp_user_write` | `create` / `set_password` / `assign_group` / `remove_group` / `set_enabled` on accounts |
| `exp_cache_clear` | Clears caches by id, or all |
| `exp_autoload_regen` | Runs `ezpgenerateautoloads.php -e` |
| `exp_location_write` | Move, copy, add/remove location, main location, hide/unhide, swap, priority, sorting |
| `exp_content_meta_write` | Section, state, translations, always-available, initial language, relations, drafts, restore a version, reindex |
| `exp_url_write` | URL aliases and wildcards |
| `exp_role_write` | Role assignments and policies, only with `[Security] AllowRoleWrite=true` |
| `exp_service_write` | One write service of expservices, only when `[Services] AllowedWriteServices[]` lists it |

Subtree changes from `content.ini [ContentJobSettings] SynchronousLimit` nodes on
run as content jobs; `exp_content_job` follows them.

### Generated — one tool per expservices service

With `[Services] Enabled=true`, every service of expservices is a tool of its
own, `exp_svc_<domain>_<method>`, with its description and a typed input schema
taken from the service declaration. Reads run as `[Services] ServiceUserLogin`
and pass the service's own access check; writes exist only behind the write gate
and when `[Services] AllowedWriteServices[]` lists them. On a full Exponential 6
installation that is 838 read and 305 write services in 68 domains. See
[doc/services.md](doc/services.md); list them with
`./console ext:expmcp:tools --generated`.

Safety behaviour that is deliberate, not incidental:

- **Deletion counts before it acts.** A node id gives no hint how much hangs
  below it, and removing a node removes its subtree. The first call reports the
  node count and refuses; the caller must repeat it with `confirm_nodes` set to
  exactly that number. A wrong number is refused too.
- **Unknown attribute identifiers are an error, not a no-op.** eZ silently
  ignores attributes it does not recognise, which turns a typo into a write
  that appears to succeed and changes nothing. The tool rejects them and lists
  the valid identifiers.
- **`exp_cache_clear` with no arguments lists caches and clears nothing.** That
  is how the ids are discovered; "no arguments" must never mean "everything".
- **`exp_autoload_regen` runs out of process** and says so — classes it adds are
  not visible to the running server until it restarts.
- **In-process caches are dropped after each write** (`eZContentObject::clearCache`,
  `eZContentCacheManager::clearObjectViewCacheArray`), because the server is
  long-lived and would otherwise serve the pre-write object to the next read.

`exp_class_write` is the most dangerous tool here and is gated hardest:

- **`remove_attribute` deletes that attribute's stored value from every object
  of the class**, irreversibly, without going to trash. It reports the object
  count and requires `confirm_objects` to match — *including when the count is
  zero*. A missing `confirm_objects` is not a confirmation of nothing.
- Settable class fields are an allowlist enforced in the JSON Schema, so an
  unsupported field is rejected before it reaches the kernel.
- Class changes are checked against the `class/update` policy, not an object
  policy, since that is where eZ locates them.

`exp_trash` is the recovery path for `exp_content_write`'s delete. `purge` is
irreversible and requires `confirm: true`.

### Accounts

`exp_content_write` cannot create a user. The `ezuser` datatype's `fromString`
takes `login|email|hash|hash_type` and refuses a plain password, so a caller
going through content would have to hash by hand — and would have to guess the
hash type, since picking the wrong one produces an account that exists and
never authenticates. `exp_user_write` owns that sequence instead:

- **The user class is read from `[UserSettings] UserClassID`,** not hardcoded.
  An installation may hold several classes that carry accounts; that setting
  names the one new accounts are made from. Values for its other attributes
  (`first_name`, `last_name`, …) go in `attributes`, exactly as in
  `exp_content_write`, and an unknown identifier is an error with the valid list
  attached. The account attribute itself is refused there — it takes a raw
  hash, and `login`/`password`/`email` are the supported way in.
- **The password is hashed with `eZUser::hashType()`,** i.e. whatever
  `[UserSettings] HashType` resolves to for this installation, through
  `eZUser::createHash()`. Nothing here chooses a hash type of its own.
- **Passwords never leave the call.** They are not in the result, not in the
  audit line, not in the log, and not in any error message — an audit line
  names the login and the user id, which is what an auditor needs. That also
  drove one deviation from the kernel: `set_password` calls
  `eZUserOperationCollection::password()` directly rather than through
  `eZOperationHandler`, because the `user/password` operation lists
  `new_password` among its keys, and a workflow that halts the operation would
  persist the plain password into `ezoperation_memento`. The direct call is the
  same one the kernel falls back to when the operation is unavailable.
- **Removing the last group is refused.** Group membership is expressed as tree
  locations; an account with none still authenticates but is listed nowhere in
  the administration interface, so putting it back means hand-editing the tree.
  Refusing is cheaper than recovering. `assign_group` first, or
  `exp_content_write` `delete` if the account is meant to go.
- **Disabling the write account itself is refused,** because the tool would go
  down with it and could not be used to undo the change.
- **The account caches are purged explicitly.** `expMcpWriteGuard::invalidate()`
  covers the content object and its view caches, but an account has two layers
  it does not know about: the per-user policy cache under `var/cache`
  (`eZUser::purgeUserCacheByUserId`) and the `$GLOBALS` handle the `ezuser`
  datatype parks its `eZUser` instance in. Both outlive a single call in this
  long-lived process, so both are dropped after every account write.

Which policy each action checks — determined from the kernel, not assumed:

| Action | Policy | Where the kernel locates it |
|---|---|---|
| `create` | `content/create` on the group node | `assertCanCreate()`, same as any content create |
| `set_password` | `content/edit` on the user object | The administration interface changes a password by editing the user object. `user/password` gates the self-service view in `kernel/user/password.php`, which refuses any target but the current user, so checking it here would check the wrong thing. `user/register` likewise gates public self-registration, not administrative creation. |
| `assign_group` | `content/create` on the group node | `eZContentOperationCollection::addAssignment()` checks exactly that — and *skips* nodes it may not create in, reporting success while changing nothing, which is why the check is made explicitly first |
| `remove_group` | `content/remove` on the user object | `kernel/content/action.php`'s `RemoveAssignment` gate |
| `set_enabled` | `content/edit` on the user object | Enabling is an edit of the account |

## Testing

```bash
# unit tests without a kernel (redaction, tool paths with stubbed INI/logs)
vendor/bin/phpunit --no-coverage \
    --bootstrap extension/expmcp/tests/phpunit/bootstrap.php \
    extension/expmcp/tests/phpunit/unit/

# protocol and tool round trip against a live kernel
php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential

# the same with the write tools registered; only refusals are called
php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential --allow-write

# every tool the server can have, generated service tools included
php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential --profile=all
```

The probe speaks real MCP over stdio. It keeps stdin open for the exchange; a
plain shell pipe closes the stream and the event loop shuts down before
answering anything. The server runs on the interpreter the probe was started
with (`PHP_BINARY`), not on whatever `php` is first on the PATH.

**The contract is `tests/acceptance-cases.json`, not the server's own
`tools/list`.** It names every tool with its mode (`read_only` or `write`) and
its required inputs, and holds the cases as data: tool, arguments, and what
the answer must contain (`expect_subset`, `expect_present`, `expect_nonempty`,
`expect_in`, `expect_min_items`/`expect_max_items`, `expect_absent_text`) or,
for a refusal, `error_contains` (an empty fragment accepts any refusal).
`expect_one_of` is the exception: it accepts a refusal as long as one of the
named keys is present, which is how `exp_solr_query` may report Solr as down.
The probe then demands:

- the registered tools are exactly the contract's tools for that mode — a new
  tool without an entry fails, just like a named tool that went missing;
- `inputSchema.required` matches the contract for every tool;
- every tool passed at least one positive case. A refusal proves the tool is
  wired, not that it works. A tool that cannot be called harmlessly is listed
  under `exclusions` with the reason, and the probe prints that reason on every
  run instead of skipping silently.

Adding a tool therefore means adding its entry and a case in the same change.

The self-test of Setup > MCP, `./console ext:expmcp:selftest` and the cronjob
part `mcp` run this same probe in read-only mode and keep its result for the
dashboard; the `skip` lines of excluded tools are counted, not failed.

Write mode changes nothing in the database: `exp_content_write`,
`exp_class_write` and `exp_user_write` are called only with arguments they must
refuse, `exp_cache_clear` only without arguments (which lists the caches) or
with an unknown cache id, and `exp_autoload_regen` not at all. The write actions
of `exp_trash` (`restore`, `purge`) are not called in this mode either: whether
they change anything depends on what happens to be in the trash. Their refusal
is tested in read-only mode.

Environment-dependent facts do not fail it: if Solr is down, `exp_solr_query` is
required to *say so*, not to succeed.

What cannot be written as a single call stays in code: calls that depend on an
earlier answer, the write gate, and the siteaccess alternation below.

It also asserts that a foreign-siteaccess read leaves nothing behind. The
process outlives every call, so the check is an alternation — `exponential`, then
`exponential_admin`, then `exponential` again with the first result compared byte for byte — and
it ends by resolving a template, because that is where the eZINI damage this
guards against surfaced first. Pass `--siteaccess=exponential_admin` to run the
same checks in the other direction; the second siteaccess is taken from the
allowlist, so both directions are covered by the same code.

## Administration

### Admin module (Setup > MCP)

| View | URL | Policy | Shows |
|---|---|---|---|
| Dashboard | `mcp/dashboard` | `mcp/dashboard` | SDK version, where the extension is active, the allowlist, the three write-gate conditions, transport, the log, the last self-test, and the ready server command and JSON client configuration for every allowed siteaccess |
| Tools | `mcp/tools` | `mcp/dashboard` | Every tool with description and arguments; write tools marked as gated, and which tools a started server really registered |
| Console | `mcp/console` | `mcp/console` | Runs one **read-only** tool on one allowed siteaccess and shows the JSON result |
| Log | `mcp/log` | `mcp/dashboard` | The end of `var/log/expmcp.log`, newest first, with level filter, search, paging and AUDIT lines highlighted |
| Settings | `mcp/settings` | `mcp/dashboard` | `expmcp.ini` as resolved on each allowed siteaccess, with the file every value comes from |
| Self-test | `mcp/selftest` | `mcp/console` | Runs `tests/probe_stdio.php` for one allowed siteaccess and keeps the result for the dashboard |

The module exists on every siteaccess that activates the extension. The
Administrator role has both policies; give other roles `mcp/dashboard` for
the read-only views and `mcp/console` only to those who may start the server
process. Details in [doc/admin-module.md](doc/admin-module.md).

### Command line

```bash
./console ext:expmcp:status     -s <siteaccess>            # dashboard as text (--json)
./console ext:expmcp:tools      -s <siteaccess>            # tools and arguments (--name, --json, --read-only)
./console ext:expmcp:call       -s <siteaccess> --tool=exp_system_info [--args='{...}'] [--raw]
./console ext:expmcp:selftest   -s <siteaccess>            # the probe, result kept for the dashboard
./console ext:expmcp:log        -s <siteaccess> --level=warning --audit --grep=<text>
./console ext:expmcp:log-rotate -s <siteaccess> --dry-run
./console ext:expmcp:prune      -s <siteaccess> --dry-run
```

Each is a script in `bin/php/` and can also be run as
`php extension/expmcp/bin/php/<name>.php -s <siteaccess>`. Reference:
[doc/cli.md](doc/cli.md).

### Cronjob

```bash
php runcronjobs.php -s <siteaccess> mcp
```

Rotates the log at `[LogSettings] RotateSize`, removes stale state files of
the admin module, and runs the self-test. Hourly is enough. See
[doc/cronjobs.md](doc/cronjobs.md).

## Notes on the kernel

- **stdout discipline.** With the stdio transport, stdout carries only
  JSON-RPC. `expMcpBootstrap` captures everything the kernel prints during
  startup, and `expMcpBootstrap::guardOutput()` wraps each tool call; captured
  output is logged as a warning. All logging goes to `var/log/expmcp.log`.
- **Long-running process.** eZ Legacy expects request lifetimes. Static caches
  in `eZINI`, `eZContentObject` and friends can go stale across many calls.
  Nothing here resets them wholesale, so a server started before a change to
  INI files, classes or extensions keeps answering from what it read at boot.
  Restart it after such a change.
- **Bootstrap.** The startup sequence follows `eep` (GPL-3) in shape. No eep
  code is bundled — see [Status](#status) for the licensing note.

## Documentation

| Document | Contents |
|---|---|
| [INSTALL.md](INSTALL.md) | Requirements, installation, activation, settings, roles, client registration, write access, cron, verification |
| [USAGE.md](USAGE.md) | Asking an agent, the admin views, the command line, write tools and their confirmations |
| [doc/tools.md](doc/tools.md) | Every tool: arguments, results, errors |
| [doc/profiles.md](doc/profiles.md) | Tool profiles: which tools a server registers |
| [doc/services.md](doc/services.md) | The expservices bridge and the generated tools, with their security model |
| [doc/security.md](doc/security.md) | Allowlist, write gate, write account, HTTP transport, audit |
| [doc/bridge.md](doc/bridge.md) | Calling the bridge-safe read tools in process, as the signed-in user |
| [doc/configuration.md](doc/configuration.md) | Every `expmcp.ini` setting |
| [doc/cli.md](doc/cli.md) | Command line tools and the server's options |
| [doc/cronjobs.md](doc/cronjobs.md) | The cronjob part `mcp` |
| [doc/admin-module.md](doc/admin-module.md) | Setup > MCP |
| [doc/architecture.md](doc/architecture.md) | How the server, the module and the tools fit together |
| [doc/troubleshooting.md](doc/troubleshooting.md) | Common problems and their fixes |
| [doc/upgrading.md](doc/upgrading.md) | Upgrading from ezmcp 0.2.0: the renamed names and the compatibility switches |
| [doc/changelog/](doc/changelog/) | Changes per version |
