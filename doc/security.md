# Security

expmcp gives an AI agent direct access to a running CMS. This page states
what protects that access, what does not, and why the defaults are what they
are.

Summary:

- **Fail-closed siteaccess allowlist.** No tool, not even a read-only one,
  runs on a siteaccess that is not listed.
- **Read-only by default.** Write tools exist only when three independent
  conditions hold, one of them a command line flag.
- **No permission model of its own.** Writes run as a named account and are
  checked with that account's roles and policies.
- **The HTTP transport is unauthenticated.** Use stdio on a workstation;
  put a reverse proxy in front of HTTP on a server.
- **Every completed write is an AUDIT log line.**

## The siteaccess allowlist

`[Security] AllowedSiteAccesses[]` in `expmcp.ini` gates everything:

- the server refuses to start on a siteaccess that is not listed:

  ```
  expmcp: Siteaccess 'site' is not permitted by [Security] AllowedSiteAccesses in expmcp.ini. Allowed: admin, editor
  ```

- every tool call checks it again;
- an empty list denies every siteaccess;
- the admin module, the CLI commands and the cronjob only offer allowed
  siteaccesses.

Set it in your own settings with a leading empty entry, which resets the
array inherited from the extension's defaults:

```ini
[Security]
AllowedSiteAccesses[]
AllowedSiteAccesses[]=<siteaccess>
```

Without the reset line your entries are *appended* to whatever an earlier
layer set. The extension's own default is an empty list on purpose: the
names belong to the installation, not to expmcp, so out of the box every
siteaccess is refused until you list it.

Think about which siteaccess you allow. The server runs with that
siteaccess's settings, database and design: an administration siteaccess
usually sees everything, a public siteaccess may see less. Read-only tools
can read every content object, every role and the files under `var/log`.

## The write gate

The five write tools (`exp_content_write`, `exp_class_write`, `exp_user_write`,
`exp_cache_clear`, `exp_autoload_regen`) and the `restore`/`purge` actions of
`exp_trash` need **all three** of:

1. `[Security] AllowWrite=true` in `expmcp.ini`,
2. `--allow-write` on the server's command line,
3. the **stdio** transport.

If any one is missing, the write tools are **not registered**: they do not
appear in `tools/list` and a call to one fails as an unknown tool. The
server log says which condition closed the gate, at every start:

```
INFO      Read-only: the --allow-write command line flag was not given
INFO      Read-only: [Security] AllowWrite is not "true" in expmcp.ini
WARNING   Write tools enabled {"siteaccess":"<siteaccess>","account":"<login>"}
```

Two switches in two places mean that a committed INI file alone cannot hand
an agent write access, and neither can a command line alone.

`--allow-write` together with `--transport=http` is **refused**, not
silently downgraded, because someone who asked for write access and did not
get it should find out at once:

```
expmcp: --allow-write cannot be combined with the 'http' transport. This SDK version authenticates no HTTP caller and validates no Origin header, so any web page open in a browser could reach the endpoint; granting that write access to the CMS is not defensible. Use the stdio transport for write access.
```

The admin module never starts the server with `--allow-write`, and its
console refuses a write tool name before starting anything. The CLI command
`ext:expmcp:call` passes `--allow-write` only when you give it that option.

## The write account

Writes run as the account named in `[Security] WriteUserLogin`. expmcp logs
that account in for the process (without a session) and lets the kernel's
own policy checks decide:

| Operation | Policy checked |
|---|---|
| create content | `content/create` for that class under the parent node |
| update content | `content/edit` on the object |
| delete content, purge trash | `content/remove` on the object |
| restore from trash | `content/restore` on the object |
| change a class | `class/update` |

A refusal names the account and the operation, for example:

```
"error": "The write account 'anonymous' may not create 'folder' under node 2."
```

Use `exp_role_describe` with `login` (and `module`/`function`) to see why.

Choose a dedicated account with exactly the rights the agent should have.
Using an administrator account gives the agent administrator rights on the
allowed siteaccesses.

If `WriteUserLogin` is empty or names no account, the first write fails
with an error that says so; read-only use is unaffected.

## Confirmations built into the write tools

The write tools refuse the destructive cases until the caller has seen the
size of the damage:

- **`exp_content_write` delete** counts the nodes, subtree included. More
  than one node needs `confirm_nodes` equal to that count; a wrong number is
  refused. Deletion goes to the trash unless `move_to_trash: false`.
- **`exp_class_write` remove_attribute** counts the objects of the class and
  needs `confirm_objects` equal to that count, **even when it is 0**. The
  data is removed from every object and does not go to the trash.
- **`exp_trash` purge** needs `confirm: true`.
- **`exp_cache_clear` without arguments** only lists the caches.
- **Unknown attribute identifiers** in `exp_content_write` are an error, not
  a silent no-op.
- Settable class fields in `exp_class_write`, and the attribute fields of
  `set_attribute_field`, are enums in the schema.
- **`exp_user_write`** refuses to remove an account's last group and to
  disable the write account itself, and never returns, logs or audits a
  password.

These are checks against mistakes, not against a hostile caller: an agent
that reads the count can repeat the call with it. The protection against a
hostile caller is the gate and the write account's policies.

## The HTTP transport has no authentication and no Origin check

This is a property of `php-mcp/server` 3.3, not a configuration mistake:

- its streamable HTTP transport sends `Access-Control-Allow-Origin: *` and
  validates no `Origin` header (verified in the response headers);
- its request handler is private and the version accepts no middleware, so
  expmcp cannot insert an authentication check of its own.

**Consequence:** binding to loopback does not make the HTTP transport safe
on a workstation. Any web page open in a browser on that machine can POST to
`http://127.0.0.1:<port>/mcp` and drive the server, the DNS rebinding
scenario the MCP specification tells servers to defend against.

Therefore:

- **On a workstation, use the stdio transport.** It has no network surface.
- **On a server, terminate HTTP at a reverse proxy** that checks `Origin`,
  requires credentials and does TLS. The server refuses to bind anything but
  a loopback address (`127.0.0.1`, `::1`, `localhost`), so the proxy cannot
  be bypassed:

  ```
  expmcp: Refusing to bind 0.0.0.0. This SDK version has no middleware hook, so expmcp cannot authenticate HTTP callers itself; binding a routable interface would expose unauthenticated access to the CMS. Bind 127.0.0.1 and put a reverse proxy in front that terminates TLS and checks credentials.
  ```

- **Writes are never available over HTTP** (see the write gate).

A proxy sketch (nginx):

```nginx
location /mcp {
    if ($http_origin !~ "^https://(app\.example\.com)$") { return 403; }
    auth_request /mcp-auth;            # or a static bearer check
    proxy_pass http://127.0.0.1:8080/mcp;
    proxy_http_version 1.1;
    proxy_buffering off;               # required if EnableJsonResponse=false
}
```

## Read-only tools that deserve a thought

- **`exp_log_tail`** reads any file directly under `var/log`. Path traversal
  is blocked by real-path containment, but the logs themselves may contain
  personal data or internal details. Do not allow a siteaccess for agents
  that must not see them.
- **`exp_content_query`** includes hidden and invisible nodes, and
  **`exp_content_get`** returns any object by id. Treat everything stored in
  the content tree of an allowed siteaccess as readable by the agent.
- **`exp_fetch`** executes only fetches whose declared operation types are all
  `read`.
- **`exp_system_info`** reports the absolute installation root and the
  database name (not credentials).
- **`exp_ini_resolve`** can read any INI setting of the siteaccess, which
  includes the database settings. Keep secrets out of INI files where you
  can (environment or a file outside the settings tree), and remember that
  anything an agent reads goes into its context.

- **`exp_content_versions`** shows unpublished work: drafts and pending
  versions of every object, with their values (`get`). Like the other read
  tools it runs with no logged-in user and sees all of them. Creators are
  given by id only.
- **`exp_content_relations`** and **`exp_content_meta`** see hidden nodes
  and objects of every section, as `exp_content_query` does.
- **`exp_url`** `links` lists the external URLs the content links to,
  including ones in unpublished or restricted content.
- **`exp_siteaccess`** `describe` reads another siteaccess's settings and is
  gated by `[Security] AllowedSiteAccesses` exactly like `exp_ini_resolve`'s
  `siteaccess` argument. It reports the database name and handler, never
  credentials. `list` names every siteaccess of the installation and marks
  which are allowed; `match` names the siteaccess an address reaches but
  reads nothing of it.
- **`exp_access_check`** answers whether any user may do something and
  which policy refuses it — the role layout of the installation, one
  question at a time. It changes nothing and signs nobody in.
- **`exp_module`** and **`exp_extension`** describe code, not data: views,
  policy functions, load order, metadata (author and copyright lines as the
  extension states them).
- **`exp_cache_info`** reports cache directories (relative to the
  installation root), file counts and sizes, and the OPcache/APCu state of
  the server's PHP. Counting is bounded by `[ToolSettings] ScanMaxFiles`.
- **`exp_search`** is the one tier 1 tool that runs as an account: it
  searches as `[Services] ServiceUserLogin` (the anonymous user when empty)
  and finds what that account may read. Choosing a powerful account there
  widens what the search reveals; leaving it empty keeps it to what a
  visitor sees.
- **`exp_audit`** runs as `[Services] ServiceUserLogin` and answers only what that account's
  `audit/read` policy (with its `Channel` limitation) allows. Logins, the actor, IP addresses and user
  agents are redacted by default, and event objects keep their name only when they are not people.
  Free text an event carries in `reason` is returned as recorded.
- **`exp_commerce`** returns order totals and items; the customer's e-mail, account name and every
  value of the account information (address, phone) are redacted by default. The ordering user is
  given by id.
- **`exp_info_collection`** never returns submitted values unless the call asks for them *and*
  `[Privacy] RedactPersonalData=false`; the user identifier of a submission is never returned.
- **`exp_inventory`** reports sessions as a count only.
- **`exp_db_schema`** and **`exp_system_check`** return DDL and upgrade SQL as text and never run it;
  neither reports connection settings. `exp_system_check files` is bounded by `[ToolSettings]
  ScanMaxFiles` and a 20 second budget, and skips the setup tests that write files, fetch URLs or
  run programs.
- **`exp_template_inspect check`** parses with caching and compiling off and writes nothing.
- **`exp_render`** is off by default: rendering runs template code, which can have side effects
  (fetches, counters, cache blocks), and writes compiled templates. It runs as `ServiceUserLogin` and
  refuses nodes that account cannot read; it does not use the content view cache.
- **`exp_workflow`** returns user and creator ids only, never workflow process parameters or
  mementos (serialized request state).
- **`exp_media missing`** and **`exp_system_check files`** read the file system and are bounded; both
  run inside the MCP server process with its user's permissions.

## The write tools of 0.3.0

- **Same gate as before.** exp_location_write, exp_content_meta_write, exp_url_write, exp_role_write and the
  `cancel` action of exp_content_job exist only behind the three-way write gate and act as
  `[Security] WriteUserLogin`. expmcp adds no permission model: each action checks the write account's own
  rights as the matching kernel view does (node rights `canMoveFrom`, `canHide`, `canSwap`, `canRemove`,
  create below the target, `canAssignSection`, assignable states, `canVersionRemove`, edit, and the policies
  `content/manage_locations`, `content/urltranslator`, `content/cleantrash`, `content/jobs`,
  `setup/managecache`, `user/setting`, `role/assign|update|create`).
- **Counted confirmation.** A subtree change of more than one node needs `confirm_nodes` equal to the size
  the tool reported; destructive single changes (`remove_translation`, `remove_drafts`, `restore_version`,
  `kill_sessions`, `unlock`, every role change) need `confirm: true`; emptying the trash needs
  `confirm_objects` equal to the current count. A confirmation that no longer matches is refused, so a
  model cannot confirm blind.
- **Large changes run as content jobs** from `[ContentJobSettings] SynchronousLimit` nodes on, created as
  the write account, so the job worker checks that account's rights again, batch by batch, and keeps the
  subtree locked against concurrent changes. A job can be cancelled through exp_content_job only by its
  owner or an account with `content/jobs`.
- **URLs are never overwritten silently.** `force: true` replaces only another custom alias or wildcard; a
  node's generated URL is never replaced or removed.
- **Roles have a switch of their own.** exp_role_write refuses everything unless
  `[Security] AllowRoleWrite=true` (default false), on top of the write gate. It never changes the roles
  of the write account or of any group the account belongs to, and never changes a policy of a role the
  account holds, so the account cannot widen its own rights. The kernel's `PreventPrivilegeEscalation`
  applies: the write account cannot grant what it does not hold itself. Every role change needs
  `confirm: true`, and a change for a user group `confirm_users` equal to its number of accounts.
- **Audit.** Every write is logged as `AUDIT <area>.<action>` in the expmcp log and, where the kernel has an
  audit trail, recorded as `system.mcp.<area>.<action>` (branch `expMcpAuditBranch`), next to the kernel's
  own events (content.node.move, access.role.assign, content.job.create ...).
- **Not offered**: role removal, section or state group administration, schema or INI changes. Use the
  administration interface for those.

## Read identity

Most read-only tools ask the kernel directly and see everything, as above. The reads whose answer only
means something for a user run as **`[Services] ServiceUserLogin`** (the anonymous user when empty):
`exp_search`, which filters by that user's policies, and every service read through `exp_service` or
a generated `exp_svc_*` tool, where the service's own access check decides. The account is switched in
for the one call and switched back in a `finally` block, so a write account activated earlier in the
same process stays the current user of the write tools. Choose an account with exactly the reading
rights the agent should have; it also needs `ezjscore/call`, because the web route of the services
requires it and the bridge is never more permissive than that route.

## The in-process bridge

A tool called in another extension's process through `expMcpBridge` runs in bridge mode: as
`eZUser::currentUser()` (never the service or write account), limited to what that user may read,
hidden nodes as the siteaccess shows them, and never writing. Only the ten tools that declare
themselves in `bridgeSafe()` are offered; the allowlist still applies. Details in
[bridge.md](bridge.md).

## Personal data

`[Privacy] RedactPersonalData=true` (the default) replaces personal data with `"[redacted]"` before an
answer leaves the server: e-mail and IP addresses, user agents, names and postal addresses of
customers, phone numbers, password hashes, session ids and tokens. It applies to `exp_audit`,
`exp_commerce`, `exp_info_collection`, `exp_inventory` and every service tool. Information collection
values are not returned at all unless asked for and redaction is off; session lists are counts only.
Switching redaction off hands the data to the AI client and its provider: decide that as you would
for any data processor.

## The services bridge

Off by default (`[Services] Enabled=false`). Reads: only the domains of `AllowedReadDomains[]`, never
a service declared as a write, as `ServiceUserLogin` with `ezjscore/call` and the service's own access
check. Writes: only behind the write gate, only services listed in `AllowedWriteServices[]` (empty
denies all; an unlisted generated write tool is not even registered), as `WriteUserLogin`, with
expservices' POST/token check satisfied through `$trustRequest` for exactly that call. Native ezjscore
functions only when `AllowedNativeFunctions[]` names them. Details: [services.md](services.md).

## Role write

`exp_role_write` changes who may do what. Even with the write gate open it refuses every action until
`[Security] AllowRoleWrite=true`; it never assigns, removes or changes roles of the write account
itself or of a group that account belongs to (an agent cannot widen its own rights), and it asks for
`confirm: true` on every action and the member count for a group.

## Tool profiles narrow, never widen

`[Tools] Profile`, `Enabled[]`, `Disabled[]` and `--profile` only choose among the tools the other
gates allow. No profile registers a write tool without the write gate or a write service without the
allowlist. `Disabled[]` is the kill switch for a single tool and wins over everything else.

## The admin module

- Two policy functions: `mcp/dashboard` (every view that only reads) and
  `mcp/console` (the console and the self-test, which start the server
  process). Grant `mcp/console` only to people who may run the server.
- Running anything needs a POST with a valid form token (`ezformtoken` must
  be active); without it the console runs nothing.
- The processes it starts get none of the web server's environment
  variables, only `PATH`, `HOME` and `LANG`, and run at `nice` priority with a timeout.
- See [admin-module.md](admin-module.md).

## Audit trail

Every completed write is logged at WARNING level with the prefix `AUDIT`, the
action and its details, plus the account:

```
WARNING   AUDIT content.delete {"node_id":455,"object_id":585,"affected_nodes":2,"move_to_trash":true,"account":"<login>"}
```

Actions: `content.create`, `content.update`, `content.delete`,
`trash.restore`, `trash.purge`, `trash.purge_all`, `class.set_field`, `class.add_attribute`,
`class.remove_attribute`, `class.set_attribute_field`, `cache.clear`, `autoload.regen`,
`user.*`, `location.*`, `meta.*`, `url.*`, `role.*`, `job.cancel`, `service.call`.

Where the kernel has an audit trail (expAudit), every one of them is also
recorded as the event `system.mcp.<action>` (the taxonomy branch
`expMcpAuditBranch`, registered in `settings/audit.ini.append.php`); a failing
audit write never fails the write that already happened. Service writes are
additionally recorded by expservices itself as `service.<domain>.<method>`.

Read them with `./console ext:expmcp:log -s <siteaccess> --audit` or in the
admin log view, which highlights them. Keep rotated copies as long as your
audit policy requires (`[LogSettings] RotateKeep`).

## stdout discipline

With the stdio transport, stdout carries only JSON-RPC. One stray `echo`
from kernel code would corrupt the stream and disconnect the client. expmcp
sends errors to stderr (`display_errors=stderr`), captures everything the
kernel prints during the boot and during each tool call, and writes it to
the log instead. It never logs to stdout.
