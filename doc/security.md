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
`trash.restore`, `trash.purge`, `class.set_field`, `class.add_attribute`,
`class.remove_attribute`, `cache.clear`, `autoload.regen`.

Read them with `./console ext:expmcp:log -s <siteaccess> --audit` or in the
admin log view, which highlights them. Keep rotated copies as long as your
audit policy requires (`[LogSettings] RotateKeep`).

## stdout discipline

With the stdio transport, stdout carries only JSON-RPC. One stray `echo`
from kernel code would corrupt the stream and disconnect the client. expmcp
sends errors to stderr (`display_errors=stderr`), captures everything the
kernel prints during the boot and during each tool call, and writes it to
the log instead. It never logs to stdout.
