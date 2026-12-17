# Security

expmcp gives an AI agent direct access to a running CMS. This page states
what protects that access, what does not, and why the defaults are what they
are.

Summary:

- **Fail-closed siteaccess allowlist.** No tool, not even a read-only one,
  runs on a siteaccess that is not listed.
- **Read-only by default.** Write tools exist only when independent
  conditions hold: over stdio two settings of two places (the INI and a
  command line flag), over HTTP two INI settings and a caller with an agent
  token.
- **No permission model of its own.** Writes run as a named account, or as
  the user of the caller's agent token, and are checked with that account's
  roles and policies.
- **Per-agent tokens identify callers.** A token belongs to a user, expires,
  can be revoked, and works only while the user holds the policy `mcp/use`.
- **The HTTP transport is off by default.** When switched on it checks the
  `Host` header, refuses every `Origin` not listed in full (none is by
  default) and asks for a bearer token; it offers write tools only to
  callers with an agent token and only with `[Security] AllowHttpWrite=true`.
  Use stdio on a workstation; put a reverse proxy in front of HTTP on a
  server.
- **Every completed write is an AUDIT log line.**
- **Dataset export and import are off by default** and gated separately
  (`[Dataset] AllowExport`, `AllowImport`, the policy `mcp/dataset_export`,
  `*/*` for the import); the export is default-deny anonymization with a
  leak scan, and no original file ever leaves the server.
- **Returned content is data, not instructions.** The server's
  `initialize` instructions say so to the client, and error messages and
  stderr are redacted like answers.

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

The write tools (`exp_content_write`, `exp_cache_clear`, `exp_autoload_regen`,
`exp_class_write`, `exp_user_write`, `exp_trash_write`, `exp_content_job_write`,
`exp_location_write`, `exp_content_meta_write`, `exp_url_write`,
`exp_role_write`, `exp_service_write` and the generated write services) need
one of two separate gates:

- **stdio:** `[Security] AllowWrite=true` and `--allow-write` on the server's
  command line.
- **http:** `[Security] AllowWrite=true` and `[Security] AllowHttpWrite=true`,
  and then only for callers with a per-agent token. The flag is not used.

If the gate of the transport is not met, the write tools are **not registered**: they do not
appear in `tools/list` and a call to one fails as an unknown tool. Over HTTP the open gate is
not enough for a caller: a write tool is listed and callable only for a caller with an agent
token ([Writes over HTTP](#writes-over-http)). The
server log says which condition closed the gate, at every start:

```
INFO      Read-only: the --allow-write command line flag was not given
INFO      Read-only: [Security] AllowWrite is not "true" in expmcp.ini
WARNING   Write tools enabled {"siteaccess":"<siteaccess>","account":"<login>"}
```

A server without write access registers no write tool at all;
`exp_system_info` lists them under `not_registered` with the reason
(`write gate closed: …`). Since 0.3.2 no tool mixes reading and writing:
the read halves `exp_trash` (list) and `exp_content_job` (list, status) are
separate tools from `exp_trash_write` and `exp_content_job_write`, so the
tool list alone tells a client which calls change something. The MCP
annotations say the same: `readOnlyHint` is true only for tools that change
nothing, and every write tool carries `destructiveHint`/`idempotentHint`.

Two switches in two places mean that a committed INI file alone cannot hand
an agent write access, and neither can a command line alone.

`--allow-write` together with `--transport=http` is **refused**, not
silently downgraded, because someone who asked for write access and did not
get it should find out at once:

```
expmcp: --allow-write cannot be combined with the 'http' transport. Over HTTP writes are opened by [Security] AllowHttpWrite=true (with AllowWrite=true) for per-agent token callers only; the flag is not used there. Drop --allow-write, or use the stdio transport.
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
| create content | `content/create` for that class under the parent node, in the language created in (the default language when none is given) |
| update content | `content/edit` on the object, in its initial language (the one that is edited) |
| delete content | `content/remove` on the object, then the kernel's removal information for the whole subtree (see below) |
| purge one trashed object | `content/remove` on the object; `content/cleantrash` when only the trash row is left and the object cannot be loaded. Checked before the confirmation preview |
| empty the trash (`purge_all`) | `content/cleantrash` |
| restore from trash | `content/restore` on the object and `content/create` of its class below the target node (as content/restore) |
| change a class | `class/update` |
| add or remove a group of an account | `content/edit` on the account or `content/manage_locations`; for adding also `content/create` of the account's class below the group, for removing `canRemove`/`canRemoveLocation` on that location (as content/action) |
| node priority | `content/edit` on the **parent** node (as content/action) |
| end sessions | `setup/administrate` (the view setup/session) |
| reset failed logins | `user/preferences` (the view user/setting; `setting` is a view, not a policy function) |
| regenerate autoloads | `setup/setup` (the view setup/extensions) |

A refusal names the account and the operation, for example:

```
"error": "The write account 'anonymous' may not create 'folder' under node 2."
```

Use `exp_role_describe` with `login` (and `module`/`function`) to see why.

Choose a dedicated account with exactly the rights the agent should have.
Using an administrator account gives the agent administrator rights on the
allowed siteaccesses.

**With an agent token the account is the token's user**, not
`WriteUserLogin`: the policies in the table above are checked for that user,
and the AUDIT line names the user and the token's prefix. The user is fetched
afresh on every write, so a changed role or a disabled account applies at
once; a missing or disabled user fails the write with a message that says so.
`WriteUserLogin` is the account of every caller without an agent token (stdio
without `--token-file`/`EXPMCP_TOKEN`).

If `WriteUserLogin` is empty, names no account or names a **disabled**
account, the first write fails with an error that says so; read-only use is
unaffected.

## Confirmations built into the write tools

The write tools refuse the destructive cases until the caller has seen the
size of the damage:

- **`exp_content_write` delete** counts the nodes, subtree included. More
  than one node needs `confirm_nodes` equal to that count; a wrong number is
  refused. Before removing, it asks the kernel what content/removeobject
  asks (`subtreeRemovalInformation()`) and refuses when any node of the
  subtree may not be removed by the write account, an object in it is being
  published, or a node has more descendants than `content.ini
  [RemoveSettings] MaxNodesRemoveSubtree` (100 by default). Deletion goes to
  the trash unless `move_to_trash: false`.
- **`exp_class_write` remove_attribute** counts the objects of the class and
  needs `confirm_objects` equal to that count, **even when it is 0**. The
  data is removed from every object and does not go to the trash.
- **`exp_trash_write` purge** needs `confirm: true`, `purge_all` needs
  `confirm_objects` equal to the number of trashed objects.
- **`exp_cache_clear` without arguments** only lists the caches.
- **Unknown attribute identifiers** in `exp_content_write` are an error, not
  a silent no-op.
- Settable class fields in `exp_class_write`, and the attribute fields of
  `set_attribute_field`, are enums in the schema.
- **`exp_user_write`** refuses to remove an account's last group, to
  disable the write account itself and to change the groups of the write
  account (`assign_group`, `remove_group`), and never returns, logs or
  audits a password.
- **`exp_location_write`** refuses `move`, `add_location`, `remove_location`
  and `swap` on the write account's object and on every group or ancestor
  it takes its roles from (its group list as `eZUser::groups()` builds it).
- **`exp_content_write` delete** refuses the same objects: the write
  account and every group or ancestor it takes its roles from. `update` of
  the account's own object stays allowed; it changes no role and no group.

These are checks against mistakes, not against a hostile caller: an agent
that reads the count can repeat the call with it. The protection against a
hostile caller is the gate and the write account's policies.

## Agent tokens

An agent token ties one caller to one user. It reads

```
expmcp_<8 characters [a-z0-9]>_<43 characters base64url>
```

The prefix is public and finds the row; the rest is 256 random bits. Only the
SHA-256 of the whole token is stored (table `expmcp_token`), so a token cannot be
read back: the full value exists once, in the answer that creates or rotates it.
Lists and logs show the prefix at most.

A token is checked, in this order: form, known prefix, hash, not revoked, not
expired, the user exists, the user is enabled, the user holds a policy
`mcp/use`. The first failure refuses it with one of the reasons `malformed`,
`unknown`, `revoked`, `expired`, `user_missing`, `user_disabled`, `no_policy`;
a client sees only a generic 401 (or 403 for `no_policy`), the log names the
reason and the prefix.

The check is repeated before **every** tool call, not once per session. A
revoked or expired token, a disabled user or a removed role stops a running
stdio or HTTP process at its next call. One exception: a user's group
membership comes from the kernel's per-user cache, so moving a user out of a
group that carries the role takes effect when that cache is rewritten or the
process restarts.

Lifetime comes from `[TokenSettings]`: `DefaultLifetimeDays` (90) when none is
given, at most `MaxLifetimeDays` (365). Tokens are managed through `expMcpTokenService` (`create()`, `verify()`,
`revoke()`, `rotate()`, `listTokens()`). A revoked token stays as a record and
keeps its first revocation time; rotating issues a new token for the same user,
name and scopes and revokes the old one in the same transaction. `LastUsedInterval` (60) limits how often a token's last use is written.

How a client presents a token:

- **stdio:** `--token-file=<path>` (a regular file, not a link, readable by its
  owner only, i.e. mode 600) or the environment variable `EXPMCP_TOKEN`; the
  file wins. The token is verified once at start and a bad one stops the server
  with the reason. Without either the server runs in legacy mode.
- **http:** `Authorization: Bearer <token>` on every request. `--token-file` is
  refused over HTTP.

A token is a password for its user: keep it out of INI files in the repository,
out of tool arguments and out of logs. The redactor masks values that look like
tokens in answers and log lines.

## mcp/use and scopes

A token works only while its user holds the policy **`mcp/use`**, read from the
user's roles on every check. It has the limitation `Profile`, which narrows the
tool profiles ([`[ToolProfile_<name>]`](profiles.md)) the user's tokens may
use. A policy without the limitation, or a role assignment limited to a subtree
or section, counts as "every profile"; several policies add up. A malformed
policy entry refuses the token (`no_policy`), it is never read as unlimited.

A token can additionally carry **scopes**: names of profile blocks it was
created for. The tools a call may use are those that every narrowing allows:

- the tool is registered on this server (profile, `Enabled[]`, `Disabled[]`,
  write gate);
- a write tool also needs the write rule of the transport (below);
- if the token has scopes, a profile among them selects the tool;
- if the policies carry profiles, a profile among them selects the tool. A
  profile that no longer exists selects nothing, and an empty list allows no
  tool.

A tool outside the set is not listed and a call to it fails as an unknown tool,
the answer for a name that was never registered.

## Managing tokens

Tokens are issued, rotated and revoked in Setup > MCP > Tokens (view `mcp/tokens`) or with the commands
`ext:expmcp:token_create`, `token_list`, `token_revoke` and `token_rotate`.

- **Who may issue for whom.** The policy **`mcp/tokens`** opens the view. Its limitation **Owner** has the values
  `Self` (only tokens of the user's own account; the user login of the create form is fixed to it) and `Any`
  (tokens of every account). A policy without the limitation counts as `Any`, so `Any` is for administrators only:
  with it a user can obtain a token that acts as someone else. A token can never exceed its user, because the
  user's `mcp/use` policies are checked on every call; the user must exist, be enabled and hold `mcp/use` when the
  token is issued.
- **Re-authentication.** Every change asks the acting user to confirm who they are. Where the kernel has
  "Verify it's you" (`[ReauthSettings]`) and the group `[ReauthGroup_mcp]` is enabled and applies to the user, the
  kernel's confirmation must be fresh. Otherwise the form asks for the user's own password on every change. expmcp
  ships `[ReauthGroup_mcp]` with rules for the create, rotate and revoke buttons. A failed confirmation changes
  nothing and is recorded.
- **The secret is shown once.** The new token appears a single time on the page that issues or rotates it
  (`Cache-Control: no-store`); it is never put into the session, a log or the audit. Reloading does not issue a
  second one. On the command line it is printed once or written with `--output=<file>` (mode 0600, never
  overwriting).
- **Audit.** Every management action is recorded in the audit trail, done or refused, with the acting user, the
  transport (`admin` or `cli`) and the token's prefix, never the token: `token.create`, `token.rotate`,
  `token.revoke` and `token.reauth_refused`. The command line has no re-authentication: shell access is the
  authority, and the operating system user is recorded.

## Writes over HTTP

Over HTTP the server never knows who calls unless the caller presents an agent
token. Writes are therefore open to token callers only, behind two settings:

1. `[Security] AllowWrite=true`, and
2. `[Security] AllowHttpWrite=true` (shipped as `false`).

The `--allow-write` flag does not apply over HTTP and is refused there. With the
gate open the write tools are registered, but the principal registry shows them
only to token principals: a caller with the shared token or with no token
neither sees nor can call one. A write runs as the **token's user**, checked
against that user's roles ([The write account](#the-write-account)); every
AUDIT line carries the token's prefix. The bridge transport (the in-process
bridge) never writes, whatever the settings say.

## The HTTP transport

The streamable HTTP transport of `mcp/sdk` authenticates nobody by itself,
and its default protection (a CORS and a DNS-rebinding middleware) follows
the SDK's defaults, not this installation's settings. A web page open in a
browser on the same
machine could therefore POST to `http://127.0.0.1:<port>/mcp` and drive the
server; DNS rebinding makes even the loopback binding reachable. expmcp
closes this in three steps:

1. **Off unless switched on.** `--transport=http` refuses to start until
   `[TransportSettings] AllowHttp=true` is set:

   ```
   expmcp: The HTTP transport is off. Set [TransportSettings] AllowHttp=true in expmcp.ini to start it, and use per-agent tokens; it is reachable by every local process and, without the Host/Origin check, by web pages in a browser. The stdio transport needs neither.
   ```

2. **A gate in front of the SDK** (`expMcpHttpGate`, the one and only
   PSR-15 middleware of the SDK's `StreamableHttpTransport`; it runs before
   the SDK reads the request, for both protocol eras) refuses with **403**
   - every request whose `Host` header names a host outside
     `[TransportSettings] AllowedHosts[]` (default `localhost`, `127.0.0.1`,
     `[::1]`; DNS rebinding);
   - every request that carries an `Origin` header not listed in
     `[TransportSettings] AllowedOrigins[]`. That list holds whole origins --
     scheme, host and port, `http://localhost:3000` -- and is **empty by
     default**, so every request a web page makes is refused. A host-only
     check would not do: every other web application on `localhost`, on
     whatever port, is the same host. MCP clients outside a browser send no
     `Origin` and are not affected;

   and every request whose bearer token is not valid with **401** and
   `WWW-Authenticate: Bearer`:
   - a token that starts with `expmcp_` is an agent token and is verified
     ([Agent tokens](#agent-tokens)); a valid token whose user lacks the
     policy `mcp/use` gets **403**;
   - any other value must equal the deprecated shared
     `[TransportSettings] HttpToken` (compared in constant time). With it set,
     a request without a bearer header is refused too. The shared token
     identifies no user and never writes;
   - a request without any token is refused with **401**, unless
     `[TransportSettings] AllowAnonymousHttp=true` (default `false`) admits
     it as a read-only legacy caller while `HttpToken` is empty. With that
     switch on, every process on the machine can call the read tools, so it
     is for a single-user workstation only. A malformed `Authorization`
     header is always refused.

   A CORS preflight (`OPTIONS`) is answered by
   the gate itself, with **204**, only for a listed origin and without the
   token (browsers send none with a preflight); it never reaches the SDK.
   Every other preflight gets **403**. Answers name the checked origin in
   `Access-Control-Allow-Origin` instead of `*`.
   Without an `HttpToken` the server starts, but logs and prints a warning:
   every local process can then call the read tools without a token. The
   token check is the point of the agent tokens: give every client its own
   and leave `HttpToken` empty only on a machine where that is acceptable.

   **Sessions.** The listener keeps its own session table in front of the
   SDK: a session id presented by another caller gets **404**, the same
   answer as an id that never existed (since 8.0.0; before it was 403, which
   confirmed that the session exists), a binding ends after
   `[TransportSettings] HttpSessionTtlSeconds` of inactivity, and an id that
   is not a UUID gets **404**. Behind it the SDK binds each session to the
   caller as well (`StreamableHttpTransport::PRINCIPAL_ATTRIBUTE` is set to
   `token:<id>`, `shared` or `legacy`) and answers another caller with
   **404**; the SDK alone would answer **400** instead of the 404 for a
   non-UUID id.

   The gate uses only public interfaces: the SDK's transport takes a list
   of PSR-15 middleware, and `expMcpHttpTransport::handle()` -- the only
   place a transport is made -- passes exactly the gate. Nothing of the SDK
   is reached into by reflection. The listener asks the gate as soon as it
   has read the head, so a refused client gets neither `100 Continue` nor a
   reader for its body. A request the listener cannot read (malformed, two
   `Host` or `Content-Length` headers, head over 64 KiB, body over 4 MiB) is
   refused with 400, 413 or 431 and never reaches a tool. The whole request
   has to arrive within 10 seconds (`expMcpHttpTransport::READ_DEADLINE`),
   else 408: the listener serves one connection at a time, and a client
   sending a byte now and then must not hold it.

3. **Loopback only.** The server refuses to bind anything but a loopback
   address (`127.0.0.1`, `::1`, `localhost`):

   ```
   expmcp: Refusing to bind 0.0.0.0. expmcp checks Host, Origin and the bearer token, but it speaks plain HTTP; on a routable interface the token would cross the network in clear text. Bind 127.0.0.1 and put a reverse proxy in front that terminates TLS.
   ```

Therefore:

- **On a workstation, use the stdio transport.** It has no network surface.
- **If you need HTTP**, set `AllowHttp=true`, create an agent token for each
  client, and keep `AllowedHosts[]` to the names the client really uses. The
  shared `HttpToken` is deprecated and read-only; do not build on it.
  List an origin in `AllowedOrigins[]` only for a browser application
  that is meant to call the tools.
- **On a server, terminate HTTP at a reverse proxy** that does TLS and
  checks credentials; it must pass a `Host` header that is on
  `AllowedHosts[]`.
- **Writes over HTTP** need `AllowHttpWrite=true` and an agent token (see
  [Writes over HTTP](#writes-over-http)).

A proxy sketch (nginx):

```nginx
location /mcp {
    if ($http_origin !~ "^https://(app\.example\.com)$") { return 403; }
    auth_request /mcp-auth;            # or a static bearer check
    proxy_pass http://127.0.0.1:8080/mcp;
    proxy_http_version 1.1;
}
```

## The web endpoint

Since 6.3.0 the module view `mcp/endpoint` answers MCP requests inside the
web stack, with no listener process. It is off (`[HttpEndpoint] Enabled=false`)
and answers 404 until switched on, and also 404 on a siteaccess that is not on
`[Security] AllowedSiteAccesses[]`.

- **A per-agent token is always required.** A request without a bearer token,
  with a malformed one or with an unknown one is refused with 401 and
  `WWW-Authenticate: Bearer`; refused tokens go to the audit trail. The
  legacy caller of the listener (`AllowAnonymousHttp=true`) does not exist
  here.
- **No shared token.** `[TransportSettings] HttpToken` is never accepted; a
  bearer that does not start with `expmcp_` is refused. The token is read from
  the `Authorization` header only, never from the query string.
- **No web session.** The signed-in user and the web session play no part: the
  token decides who acts and with which rights (`mcp/use` and scopes as
  everywhere). A session the kernel opened because a cookie came along is
  closed at once, no `Set-Cookie` is ever sent, and write tools do not start a
  session for their account. Every answer carries `Cache-Control: no-store`.
- **Sessions are bound to tokens.** MCP sessions live in the table
  `expmcp_session`, each row owned by the token that opened it; another token
  presenting the id gets "Session not found or has expired." (404), as does an
  id that is not a UUID. The SDK binds the session to the token: the endpoint
  sets the request attribute `StreamableHttpTransport::PRINCIPAL_ATTRIBUTE` to
  `token:<id>`, the SDK records it in a new session and serves the session to
  that principal only. A session without a recorded principal (opened before
  the binding existed) is served to no one and answers 404, so a client
  initializes again. A revoked token no longer passes verification, so its sessions are unusable. Expired rows are
  removed by the cronjob part `mcp` (`cronjobs/mcp_prune.php`).
- **Host and Origin** are checked with `[HttpEndpoint] AllowedHosts[]` and
  `AllowedOrigins[]`, not the listener's lists. An empty host list refuses every
  host; there is no loopback default. A body over `MaxBodyBytes` is refused
  with 413.
- **`PolicyOmitList` and `AnonymousAccessList`.** The extension lists
  `mcp/endpoint` in `[RoleSettings] PolicyOmitList[]` and
  `[SiteAccessSettings] AnonymousAccessList[]`. Without the first the kernel
  asks for a policy of the (anonymous) user; without the second a siteaccess
  with `RequireUserLogin=true` redirects to the login page. Both are safe
  because the view checks the token itself and never trusts the kernel's user.
  A siteaccess that resets `AnonymousAccessList[]` must list the view again.
- **Writes.** The write gate is the one of the HTTP transport
  ([Writes over HTTP](#writes-over-http)): `AllowWrite` and `AllowHttpWrite`,
  per-agent tokens only.

## A request guard in front of the endpoint

The endpoint refuses a wrong token with 401 or 403, but nothing limits how
often a client may try. A request guard loaded in front of the site
(request-shield, `CjwNetwork\RequestShield`) adds two things: a request budget
for the MCP paths, and a ban for a client that keeps running into a budget.

- expmcp reports every refused token sign-in on the web endpoint to the guard
  by consuming the budget `mcp-auth`. The guard must define a budget of that
  name. The answer of the current request is not changed; the budget decides
  from the next request on.
- expmcp counts only when a guard is loaded and active. Without one, or on the
  stdio transport (no client address), nothing is counted and no setting is
  needed.
- An MCP client cannot solve a browser check, so the guard's rules for the MCP
  paths pause a client that exceeded a budget instead of challenging it.
- A guard that fails while counting never turns a refused sign-in into a server
  error: the failure is ignored and the usual 401 or 403 goes out.

## Read-only tools that deserve a thought

- **`exp_log_tail`** reads any file below `var/log` of the installation and
  below the `log` directory of the started siteaccess's own `VarDir` (for
  example `var/shop/log/error.log`), given relative to the first or with
  the second's path in front (subdirectories included, e.g. `expmcp/…`; the
  listing without `file` shows only the files directly in each directory).
  The log directories of other siteaccesses are not read, and a VarDir that
  is absolute or contains `..` is ignored. Every answer names the directory
  (`log_dir`), the `scope` (`installation` or `siteaccess`) and the
  `siteaccess`. Path traversal is blocked by real-path containment. Secrets are always redacted and, while
  `[Privacy] RedactPersonalData` is on, e-mail and IP addresses as well, but
  the logs may still contain internal details or other personal data. Do not allow a siteaccess for agents
  that must not see them.
- **`exp_content_query`** includes hidden and invisible nodes, and
  **`exp_content_get`** returns any object by id. Treat everything stored in
  the content tree of an allowed siteaccess as readable by the agent.
- **`exp_fetch`** executes only fetches whose declared operation types are all
  `read` (an array or a plain string), and never a raw fetch
  (`ezfind/rawSolrRequest`, anything named `raw*`): those pass a free request
  to a backend and would go around the restrictions of `exp_solr_query`.
- **`exp_template_resolve`** refuses a template path that is not a `.tpl`
  path below `templates/`: `..`, backslashes, NUL bytes, absolute file system
  paths (`//…`, a drive letter, `~`) and URL schemes are answered with an
  error, the same rule as `exp_template_inspect check` and `exp_render`.
- **`exp_system_info`** reports the absolute installation root and the
  database name (not credentials).
- **`exp_ini_resolve`** can read any INI setting of the siteaccess, which
  includes the database settings. It takes a bare file name only
  (`site.ini`, never a path): before 8.2.0 a name such as `../.git/config`
  read INI-shaped files outside the settings directories. Keep secrets out of INI files where you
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
  visitor sees. Its `language` argument only widens the language filter of
  eZ Find for the call, not the account's rights.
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

- **Same gate as before.** exp_location_write, exp_content_meta_write, exp_url_write, exp_role_write and
  exp_content_job_write (`cancel`) exist only behind the three-way write gate and act as
  `[Security] WriteUserLogin`. expmcp adds no permission model: each action checks the write account's own
  rights as the matching kernel view does (node rights `canMoveFrom`, `canHide`, `canSwap`, `canRemove`,
  create below the target, `canAssignSection`, assignable states, `canVersionRemove`, edit, and the policies
  `content/manage_locations`, `content/urltranslator`, `content/cleantrash`, `content/jobs`,
  `setup/managecache`, `setup/administrate`, `user/preferences`, `role/assign|update|create`).
- **Counted confirmation.** A subtree change of more than one node needs `confirm_nodes` equal to the size
  the tool reported; destructive single changes (`remove_translation`, `remove_drafts`, `restore_version`,
  `kill_sessions`, `unlock`, every role change) need `confirm: true`; emptying the trash needs
  `confirm_objects` equal to the current count. A confirmation that no longer matches is refused, so a
  model cannot confirm blind.
- **Large changes run as content jobs** from `[ContentJobSettings] SynchronousLimit` nodes on, created as
  the write account, so the job worker checks that account's rights again, batch by batch, and keeps the
  subtree locked against concurrent changes. A job can be cancelled through exp_content_job_write only by its
  owner or an account with `content/jobs`.
- **URLs are never overwritten silently.** `force: true` replaces only another custom alias or wildcard; a
  node's generated URL is never replaced or removed. Replacing an alias needs the same right as removing it,
  checked for every alias at the path before anything is removed: edit on the node it leads to, or
  `content/urltranslator` for an alias to a module URL or to a node that no longer exists.
- **Roles have a switch of their own.** exp_role_write refuses everything unless
  `[Security] AllowRoleWrite=true` (default false), on top of the write gate. It never changes the roles
  of the write account or of any group the account belongs to, and never changes a policy of a role the
  account holds. Every role change needs `confirm: true`, and a change for a user group `confirm_users`
  equal to its number of accounts. See [Role write](#role-write) for what this does and does not
  guarantee.
- **Audit.** Every write is logged as `AUDIT <area>.<action>` in the expmcp log and, where the kernel has an
  audit trail, recorded as `system.mcp.<area>.<action>` (branch `expMcpAuditBranch`), next to the kernel's
  own events (content.node.move, access.role.assign, content.job.create ...).
- **Not offered**: role removal, section or state group administration, schema or INI changes. Use the
  administration interface for those.

## Workflow instance tools

`exp_workflow_instance` reads and `exp_workflow_instance_write` fires or votes on the transitions of the extension
expworkflow. The write tool exists only in the profiles `content` and `all`, behind [the write gate](#the-write-gate),
and needs the policy `expworkflow/transition` for the acting user (the write account over stdio, the token's user over HTTP).

**Separation of duties is the policy's job.** Over stdio every agent acts as the single write account, so all of
them are one voter: a quorum of two cannot be reached by two agents, and the engine's "already voted" refusal
applies to that one account. The tool adds no rule of its own. Where a workflow needs two different people, give the
acting user a policy that does not cover that transition, or let the people vote in the administration interface;
do not rely on several agents standing for several people. Over HTTP the token's user is the voter (see
[Writes over HTTP](#writes-over-http)).

**Stale reads are refused strictly.** The write call carries the `stage` and the `seen_modified` value of the last
read. Any change to the instance since then refuses the call with `outdated`, so a second voter has to read the
status again before voting.

**The read identity.** The user-dependent reads (status, history, transitions) run as the read identity: the token's
user, else `[Services] ServiceUserLogin`, else the anonymous user, with which transitions is empty and status mostly
answers not found. Whether the content object may be read is decided with the same identity. An instance of content that
identity may not read is answered exactly like an id that does not exist, so the tool is no way to find out which
ids are in use. The write tool applies the same rule with the acting user. Users in the history are ids, never
logins, names or addresses.

**Comments.** History comments are redacted (including e-mail addresses) and cut at 500 characters. The comment of
a write call is stored redacted in the started (or refused) audit entry, never in the completed one. Every answer names the
siteaccess it was read on and says that no other one was looked at (`siteaccess`, `not_looked_at`).

## Read identity

Most read-only tools ask the kernel directly and see everything, as above. The reads whose answer only
means something for a user run as the **user of the caller's agent token**, and for every caller
without one as **`[Services] ServiceUserLogin`** (the anonymous user when empty):
`exp_search`, which filters by that user's policies, and every service read through `exp_service` or
a generated `exp_svc_*` tool, where the service's own access check decides. The account is switched in
for the one call and switched back in a `finally` block, so a write account activated earlier in the
same process stays the current user of the write tools. Choose accounts (the service account and the users of the tokens) with exactly the reading
rights the agent should have; each also needs `ezjscore/call`, because the web route of the services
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
`exp_commerce`, `exp_info_collection`, `exp_inventory` and every service tool, and further:

- `exp_content_get` and `exp_content_versions` (`get`): the login and e-mail of a user account
  attribute (`ezuser`) and the value of an `ezemail` attribute; the password hash of an account
  attribute is masked always, whatever the setting. In bridge mode the whole account value is
  withheld.
- `exp_solr_query`: documents of user classes are filtered out of the query itself
  (`-meta_class_identifier_ms:(...)` as an extra `fq`; for a KNN filter the
  exclusion is also its `preFilter`, see below). Redacting only the answer was not enough:
  `q`, `fq` and `sort` on their account or text fields, read back through `num_found` and the order
  of the ids, gave the values away one letter at a time. For the same reason local params are allowed only as one exact KNN filter
  (`{!knn f=<field> topK=<n>}[<numbers>]` in `fq`): `join`, `graph`, `parent`, `child`, `mlt` and
  the like run an inner query over every document, and recognising them by pattern lost to every
  new spelling (escapes, Unicode whitespace) Solr still reads. A KNN filter collects its `topK`
  nearest over the whole index first, so a plain exclusion `fq` would only remove the user documents
  among them afterwards (`topK=500` gave 499 hits, and `num_found` would count how many user
  documents lie near a vector). While redacting, the tool therefore rebuilds the one allowed KNN form
  to take the exclusion as its `preFilter`; a client cannot name a `preFilter` itself. The hits of
  such a filter come back in index order, without score. Relevance is computed from term statistics over the whole index, user documents
  included, so the answer carries none: no `score` or `[explain]` in `fl`, `sort` only by stored
  fields (index order when none is given), and no functions (`docfreq`, `ttf`, `idf`, `query()`
  and the function parsers `frange`, `func`, `boost`). Escapes that cannot be resolved are refused,
  not checked half-resolved. A document that still slips through with
  an `attr_user_account_*` field keeps only its `meta_*`/`main_node_meta_*` fields, `id`,
  `content_type_s`, `timestamp`, `_version_` and `score`; e-mail addresses in every other document
  are masked.
- `exp_solr_query` refuses every way into another core (`fromIndex`, `shards`, `collection`,
  `zkHost`, `solrUrl`, `crossCollection`, `xcjf`) after resolving Lucene escapes, since Solr
  unescapes a quoted `_query_` value before reading its local params (`fromInde\x=` is `fromIndex=`).
- `exp_index_check` and `exp_index_write`: documents and objects of user-account classes are left
  out on both sides, whatever the setting (`-meta_class_identifier_ms:(...)` on every Solr read, the
  classes skipped in the database), and an object of such a class is refused; the answers carry ids,
  languages, classes and dates, never a field value. They read and write only documents of this
  installation (`meta_installation_id_ms`) in the core of the siteaccess they run for.
- `exp_log_tail`: e-mail and IP addresses in the lines, before the `contains` filter is applied.
- `exp_user_get`: the e-mail of the account, and its login and name (the name is the person's full name; the login often a name or an
  address itself) unless the account was looked up by exactly that login, so a
  `user_id` cannot be used to read logins.
- Error messages and stderr: the message of a tool failure, a boot error on
  stderr of the server, and the stderr shown by the console, the self-test
  and `console ext:expmcp:call` are redacted like a tool answer (secrets
  always; e-mail and IP addresses while redaction is on, and also when
  `expmcp.ini` cannot be read).
- E-mail masking reads Unicode: addresses with letters of any script, an
  internationalised domain (`anna@müller.de`), a punycode top-level part and
  a URL-encoded `%40` are masked like plain ASCII addresses.

Information collection
values are not returned at all unless asked for and redaction is off; session lists are counts only.
Switching redaction off hands the data to the AI client and its provider: decide that as you would
for any data processor.

## The services bridge

Off by default (`[Services] Enabled=false`). Reads: only the domains of `AllowedReadDomains[]`, never
a service declared as a write, as `ServiceUserLogin` with `ezjscore/call` and the service's own access
check. Writes: only behind the write gate, only services listed in `AllowedWriteServices[]` (empty
denies all; an unlisted generated write tool is not even registered), as `WriteUserLogin`, with
expservices' POST/token check satisfied through `$trustRequest` for exactly that call.

**A service counts as a read only when it shows it**: its declaration says `write => false` (or
`read => true`), or its method name reads unambiguously as a read. The name is read word by word
(camelCase and snake_case), never by prefix: an undeclared service is a read only when the whole
first word is a reading verb (`get`, `list`, `fetch`, `find`, `search`, `count`, `describe`, `read`,
`show`, `has`, `is`, `exists`, `resolve`, `check`, `info`), no other word of the name is a writing
verb, and the second word is no particle that makes a phrasal verb of the first (`checkIn`,
`checkOut`). `getOrCreate`, `fetchAndStore` and `readMarkAll` therefore count as writes, and `getaway`
is no `get`. Everything else is a write. A declared write, or a name whose first word is a writing
verb (`set`, `add`, `remove`, `delete`, `mark`, `toggle`, `login`, ...), is a write whatever else is
declared. A missing or wrong declaration thus costs a read, never an unguarded write.

Native ezjscore functions run only when `AllowedNativeFunctions[]` names them and only behind the
write gate, because nothing declares whether they write. They run as `WriteUserLogin` (which needs
`ezjscore/call` and the function's own `Functions[]` policy), for that one call, and leave the
audit line `service.native`. Details: [services.md](services.md).

## Role write

`exp_role_write` changes who may do what. Even with the write gate open it refuses every action until
`[Security] AllowRoleWrite=true`; it never assigns, removes or changes roles of the write account
itself or of a group that account belongs to, never changes a policy of a role the account holds, and
it asks for `confirm: true` on every action and the member count for a group.

**Granting.** The tool looks for a privilege escalation check of the kernel (`expRoleGrantCheck`,
"the account can only grant what it holds itself"). **This kernel has no such class.** The tool then
fails closed: `assign` and `add_policy` are refused unless the write account holds `*/*` itself, i.e.
is an administrator who can grant everything anyway. Where the class is present, a grant beyond what the
account holds is refused with `PreventPrivilegeEscalation`.

**What "cannot widen its own rights" means here, and no more:** expmcp's own write tools refuse the
direct routes to the account's own rights -- its role assignments and the policies of its roles
(`exp_role_write`), its group memberships (`exp_user_write` `assign_group`/`remove_group`), the tree
position of its account and of every group above it (`exp_location_write`) and the deletion of either
(`exp_content_write` `delete`). **The generated service tools are not covered.** A write service of
expservices (`exp_svc_*` or `exp_service_write`) of the domains `user`, `usergroup` or `role` -- or any
other that moves, removes or assigns -- runs as the write account with only that account's policies and
the service's own checks; expmcp does not know what its arguments mean (an object id, a node id, a role
id, a login) and therefore cannot tell whether a call targets the account itself. Such services are
refused unless listed in `[Services] AllowedWriteServices[]`; do not list one there for a write account
whose own rights must stay fixed. It is not a proof against every indirect route either:
an account allowed to edit content that other code turns into rights (a workflow, an extension that
reads permissions from content) is outside what expmcp can see. Give the write account only the
rights the agent should have; that remains the actual limit.

## File sources (SSRF)

`exp_content_write` can read files the caller names: an `ezimage`, `ezbinaryfile` or `ezmedia` value
`{"source": "<path or URL>"}`, and images in `html`/`markdown` text when `[RichText] ImageParentNodeID`
is set. A tool that fetches what an AI client names is a server-side request forgery and a local file
read waiting to happen, so `expMcpFileSource` refuses everything that is not allowed, and the defaults
allow nothing. Only behind the write gate; the write account's permissions apply to the object the
file goes into (and `content/create` of `[RichText] ImageClass` for image objects).

**Local files.** Only below `[FileImport] AllowedDirectories[]`. The path is resolved with
`realpath()` and must lie below a resolved allowed directory, so `..`, a symlink pointing out, or a
symlinked directory inside cannot escape; only regular files. The file is opened through the resolved
path and resolved once more after opening (same path, same inode), so swapping in a symlink between the
check and the read is refused. List directories that hold import material only -- never the
installation root, `var/` or `settings/`.

**URLs.** Only `http`/`https`, ports 80 and 443, no credentials in the URL, and only a host on
`[FileImport] AllowedHosts[]` (exact name, or `*.example.org` for subdomains). Then:

- **Every resolved address is checked** (A and AAAA, and the system resolver, which reads
  `/etc/hosts`): loopback, private (RFC 1918), shared (100.64/10), link-local (169.254/16, which
  includes cloud metadata services at 169.254.169.254, and fe80::/10), unique local (fc00::/7),
  multicast, documentation, benchmarking and the other reserved ranges of IPv4 and IPv6 are refused.
  IPv4 inside IPv6 is unpacked and checked as IPv4: IPv4-mapped (`::ffff:127.0.0.1`),
  IPv4-compatible, NAT64 (`64:ff9b::/96`) and 6to4 (`2002::/16`); Teredo is refused. One bad address
  refuses the host, even when another one is public.
- **DNS rebinding**: the request goes to the URL rebuilt from the checked, normalized host (lower
  case, no trailing dot, no fragment), and the connection is pinned to the checked address twice:
  `CURLOPT_CONNECT_TO` (every host and port go to that address) and `CURLOPT_RESOLVE`. Where PHP
  has `CURLOPT_PREREQFUNCTION` (PHP 8.4+, curl 7.80+) the connected address is compared with the
  checked one after connecting and before the request is sent; in every case `CURLINFO_PRIMARY_IP`
  is compared after the transfer, and an answer from another address is discarded. No proxy is
  used (a proxy would resolve the name itself). PHP's curl binding has no open-socket callback,
  so these are the hooks there are.
- **Redirects** are not followed by curl. Each `Location` is resolved and checked like the first
  URL -- scheme, credentials, port, host list, every address -- at most 3 hops, never from `https`
  to `http`. A refused hop is never requested.
- **Size**: `[FileImport] MaxBytes` (20 MB) is enforced while the bytes arrive; the transfer stops
  there. No content decoding is asked for, so a compressed body is not inflated.
- **Timeout**: `[FileImport] TimeoutSeconds` (20) for the whole request.
- TLS certificates are verified.

**Type.** The MIME type is sniffed from the content (`finfo`), never taken from the file name, the URL
or a `Content-Type` header, and must be on the list of the target (`AllowedImageMimeTypes[]`,
`AllowedFileMimeTypes[]`, `AllowedMediaMimeTypes[]`). SVG and HTML are on no default list. The stored
file name gets the extension of the sniffed type (`evil.php` holding a PNG is stored as
`evil.php.png`; a type without a known extension gets `.bin`), path separators, control characters
and `|` are replaced.

**Order.** Nothing is downloaded, no image object created and no link URL registered before the
write's own permission and existence checks passed: rich text is first converted in plan mode
([tools.md](tools.md#file-sources-files-images-and-media), "Order of a write"). A reused image
object must be of `[RichText] ImageClass` and readable by the write account.

**Temporary files** go to a directory of their own (mode 0700) below `<VarDir>/cache/expmcp/file-import/`
of the siteaccess and are removed after every item, also when it failed.

**Never silent.** Each refusal names the source and the reason (`host not allowed`, `resolves to a
private or reserved address`, `too large`, `mime not allowed`, `not below a directory of
[FileImport] AllowedDirectories[]`, ...). A refused attribute value rejects the item before
anything is written; a refused rich text image stays a link with a warning. A dry run checks the
sources (including the DNS answers) but downloads and creates nothing.

What remains: an allowed host is trusted to serve what it serves -- a public file host on the list
lets the write account store any file of an allowed type from it. Keep `AllowedHosts[]` to the hosts
an import really needs.

## Dataset export and import

The dataset feature ([dataset.md](dataset.md)) takes data out of an installation and writes a whole
installation's worth into another, so it has gates of its own on top of the ones above.

**Export** reads everything a rule file selects.

- Off until `[Dataset] AllowExport=true`, for every entry point.
- The admin view `mcp/dataset` and the tool need the policy **`mcp/dataset_export`** (the tool
  checks it for the account the call runs as: the write account when the write gate is open, else
  `[Services] ServiceUserLogin`, else anonymous). Only the Administrator role has it in a new
  installation; grant it only to whoever may take data out. The CLI is gated by the shell account,
  and `--user` records the run for an account that must hold the policy.
- `exp_dataset_export` is in the shipped `[Tools] Disabled[]`; it is registered only once an
  operator removes it from there, and never through the in-process bridge.
- The admin view and the tool take a rule file only from `[Dataset] RuleFiles[]`: no upload, no free
  path, so no caller can make the export read an arbitrary file. Packages are inspected and imported
  only from inside `[Dataset] PackageDir` (`..` and outside paths refused).
- What leaves: **default-deny** anonymization (every value replaced unless `Keep[]` names it), never
  user accounts, never an original file (generated placeholders of the same type and size), then a
  **leak scan** (e-mail, IBAN, phone, IP, deny-listed names) that stops the package. Single false
  positives are dismissed in the rule file (`LeakAllow[]`, `LeakAllowLocation[]`,
  `LeakAllowEmailDomain[]`); the only global override is `dataset_export.php --allow-findings` on
  the shell - neither the admin view nor the MCP tool can set it. The report lists every attribute
  exported in clear text and masked findings only.
- Pseudonyms are keyed with a per-run secret that never leaves the run directory (the public rule
  file checksum is never a key); remote ids the kernel did not generate are pseudonymized; URL
  aliases and wildcards are off by default and replaced segment by segment when on; dates move by a
  random per-run offset; comments and processing instructions never pass.
- Packages and run directories are written `0640`/`0750`, protected by deny files (`.htaccess`,
  `index.html`) and removed after `[Dataset] KeepPackagesHours` (in the var directory of every
  siteaccess). When a run ends, the files that hold source values or keys (staging copy,
  selection, secret) are removed at once; an error's detail stays in the run's `error.log`.

**Import** creates languages, sections, states, classes, content, roles, policies and test
accounts. It treats the package as untrusted input, whoever made it.

- Off until `[Dataset] AllowImport=true`. The tool needs the write gate; tool and CLI need an
  importing account with **`*/*`**: the import creates roles and policies, so a limited account
  could widen its own rights through it. Step 5 (roles and policies) additionally needs `[Security]
  AllowRoleWrite=true`, for the tool and the CLI, like `exp_role_write`; the CLI also needs the
  siteaccess on `[Security] AllowedSiteAccesses[]`, as does `dataset_target_prepare.php`.
- Dry run by default; a real run needs `confirm_objects` equal to the package's object count and
  `confirm_package` equal to the package sha256 of the dry run, so a confirmation never covers
  another file.
- Denied datatypes (`ezuser`, `ezinisetting`, `ezpackage`, `ezsubtreesubscription`: accounts,
  settings, packages, subscriptions) are never created or written; accounts are never imported, not
  even the administrator with matching ids; test accounts only from the rule file, with strong
  passwords. Serialized class fields must be lists of texts (no PHP objects), package files must
  carry the id of their name, duplicate ZIP entries refuse the package, file names a web server
  executes are refused and only a fixed list of file extensions is imported. Kernel tables are never
  written as extra tables; wildcards leading outside the installation are refused. Details:
  [dataset.md](dataset.md#what-an-import-refuses).
- `*/*` policies of the package and role assignments outside the package are left out unless the
  rule file says `[Import] AllowFullAccessRoles=true`; a role the importing account or its groups
  hold is never changed.
- Database errors are exceptions during the whole import: a failing step is rolled back and never
  leaves a half-written transaction or a stopped process.
- The preflight refuses every id or remote id collision instead of letting the kernel overwrite a
  foreign record (on SQLite even a unique-index clash deletes the other row). **Never import into a
  populated installation**; the safe target is a fresh one with its own database and var directory.
- A matched role keeps a `*/*` policy the target has, and the import never removes an assignment,
  so the importing account cannot lock itself out.

Every export, download and import step is an `AUDIT dataset.*` line without any value
([Audit trail](#audit-trail)).

## Tool profiles narrow, never widen

`[Tools] Profile`, `Enabled[]`, `Disabled[]` and `--profile` only choose among the tools the other
gates allow. No profile registers a write tool without the write gate or a write service without the
allowlist. `Disabled[]` is the kill switch for a single tool and wins over everything else.

## The admin module

- Seven policy functions: `mcp/dashboard` (every view that only reads),
  `mcp/console` (the console and the self-test, which start the server
  process), `mcp/dataset_export` (the dataset export view and the download
  of its packages), `mcp/audit` (the audit trail), `mcp/tokens` (the Tokens
  tab, limited by Owner Self or Any, see [Managing tokens](#managing-tokens))
  `mcp/index` (no view: what `exp_index_write` asks of
  the write account before it changes the search index) and `mcp/use` (no
  view: the tool profiles a user's agent tokens may use). Grant `mcp/console`
  only to people who may run the server, `mcp/dataset_export` only to people
  who may take data out and `mcp/tokens` with Owner Any only to administrators.
- Running anything needs a POST with a valid form token. The views act on a
  POST only when ezformtoken really checks it: the extension is in
  `ActiveExtensions[]`, its `request/input` listener is registered and it is
  not switched off. That the class can be loaded proves nothing (the
  autoload map knows it also when the extension is inactive), so it is not
  the test. Otherwise console and self-test run nothing and say why, and the
  settings view shows the stored values without refreshing.
- The console runs a read-only tool that is not in the configured profile on
  a server started with `--profile=all`. That is intended: the console is a
  diagnostic for people holding `mcp/console`, and the server it starts is
  still read-only (no `--allow-write`), limited to the allowlisted
  siteaccess, and `[Tools] Disabled[]` still removes a tool there. A tool an
  operator wants out of reach of the console belongs in `Disabled[]`, not
  merely outside the profile.
- The console offers only tools registered as read-only **without side
  effects**: `exp_render`, which fills caches and carries no read-only hint,
  is not offered even where the profile has it.
- The processes it starts get none of the web server's environment
  variables, only `PATH`, `HOME` and `LANG`, and run at `nice` priority with a timeout.
- See [admin-module.md](admin-module.md).

## Audit trail

A write is recorded **before** it runs. Every call of a write tool goes through
the reference handler, which writes a `started` entry to the table
`expmcp_audit` of the siteaccess's database and only then runs the tool; if
that entry cannot be written, the tool does not run. Read tools are not
recorded.

Phases, one row each, rows of one call share a `correlation` id:

| Phase | When |
|---|---|
| `started` | Before the tool runs: tool, redacted arguments, user, token, transport, siteaccess |
| `done` | The tool finished without an error; the actions it reported are stored with their details |
| `failed` | The tool returned an error or threw; the redacted message is stored |
| `refused` | The call was not run: the token no longer verifies, the caller may not write, or the tool is not in the caller's tool set; the redacted arguments are stored |
| `auth_failed` | A sign-in was refused (see below) |

A `started` entry without a later entry of the same correlation, older than 60
seconds, is an **unfinished write**: the process died in the middle of it.

**`[Audit] RequireAuditStore`** (default `true`) makes the entry a
precondition. With the table missing or the database failing, the write is
answered with an error that names the reason and `ext:expmcp:schema --install`, and the tool is
not called. With `false` the write runs unrecorded and the server logs an
error for each one. At start a server with write tools checks for the table: a
missing table is logged as an error (a warning with `false`), the server still
starts and reads work, and `ext:expmcp:status` and the dashboard show `audit
store missing: writes are refused`. Create the table before using writes:
`php bin/php/console ext:expmcp:schema -s <siteaccess> --install` (`--dry-run`
first). A database that is down refuses writes; the write itself needs the same
database.

**Masking and size.** Arguments and outcomes pass the redactor (secret names,
token shapes) and, with `[Privacy] RedactPersonalData` on, e-mail addresses are
masked. Above `[Audit] MaxArgumentBytes` the stored value is replaced by
`{"truncated":true,"bytes":<n>,"head":"..."}`. The table is not tamper-evident;
where that is needed keep the kernel audit trail (below).

**Refused sign-ins.** A refused token or a wrong shared HTTP token is
recorded as `auth_failed`, never with the token itself. The reason is stored in
the `action` column, and in `outcome` as `{"reason":...,"prefix":...}` with the
token's prefix. Reasons: `malformed` (not a token; empty prefix), `unknown`
(no such token or wrong secret; the prefix as presented), `revoked`,
`expired`, `user_missing`, `user_disabled`, `no_policy` (the user lacks
`mcp/use`) and `shared_token_mismatch` (HTTP, empty prefix). Over stdio
a refused start is recorded before the process ends. At most
`[Audit] MaxAuthFailedPerMinute` (default 60) are stored per minute; beyond
that nothing is inserted and one warning per minute says so, so a flood of bad
tokens cannot fill the table.

**Reading.** `php bin/php/console ext:expmcp:audit -s <siteaccess>` with
`--phase`, `--user`, `--tool`, `--since`, `--unfinished` and `--json`
([cli.md](cli.md#extexpmcpaudit)), or Setup > MCP > Audit, which needs the policy
`mcp/audit` (it shows client arguments, so give it to auditors only; see
[admin-module.md](admin-module.md#audit)).

**Pruning.** Nothing prunes automatically. `ext:expmcp:audit -s <siteaccess>
--prune --older-than-days=<n> [--dry-run]` removes older entries;
`[Audit] RetentionDays` (365) is the value suggested when `<n>` is left out.

**The log line and the kernel mirror.** Independently of the table, every
completed write is logged at WARNING level with the prefix `AUDIT`, the action
and its details, plus the account:

```
WARNING   AUDIT content.delete {"node_id":455,"object_id":585,"affected_nodes":2,"move_to_trash":true,"account":"<login>"}
```

Actions: `content.create`, `content.update`, `content.delete`,
`trash.restore`, `trash.purge`, `trash.purge_all`, `class.set_field`, `class.add_attribute`,
`class.remove_attribute`, `class.set_attribute_field`, `cache.clear`, `autoload.regen`,
`class.create`, `user.*`, `location.*`, `meta.*`, `url.*`, `role.*`, `section.*`, `state.*`, `job.cancel`,
`service.call`, `service.native`; and the dataset runs `dataset.export`, `dataset.export.download`,
`dataset.import`, `dataset.import.start` and `dataset.import.step<N>` (rule file and package
checksums, counts, mode, entry point, account, result, also `failed` and `interrupted`; never a
value).

Where the kernel has an audit trail (expAudit), every one of them is also
recorded as the event `system.mcp.<action>` (the taxonomy branch
`expMcpAuditBranch`, registered in `settings/audit.ini.append.php`), carrying
the call's correlation id so the two records can be matched. That mirror is
buffered by the kernel and can be switched off or sampled, which is why it is
not the precondition; a failing mirror never fails the write that already
happened. Service writes are additionally recorded by expservices itself as
`service.<domain>.<method>`.

Read the log lines with `php bin/php/console ext:expmcp:log -s <siteaccess> --audit` or in the
admin log view, which highlights them. Keep rotated copies as long as your
audit policy requires (`[LogSettings] RotateKeep`).

## stdout discipline

With the stdio transport, stdout carries only JSON-RPC. One stray `echo`
from kernel code would corrupt the stream and disconnect the client. expmcp
sends errors to stderr (`display_errors=stderr`), captures everything the
kernel prints during the boot and during each tool call, and writes it to
the log instead. It never logs to stdout.

## The mcp/use policy

An agent token works only while its user holds a policy `mcp/use`, checked from the roles on every
verification. Role assignments are read fresh, so a removed role stops the token in a running stdio or HTTP
process at its next call; the user's group membership still follows the per-user cache, so moving a user out of
a group that carries the role takes effect when that cache is rewritten or the process restarts. The limitation `Profile` narrows the tool profiles; a policy without it, or a role
assignment limited to a subtree or section, counts as "every profile". A malformed policy entry is refused
(`no_policy`), never read as unlimited.
