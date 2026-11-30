# Troubleshooting

Start with the status and the self-test; between them they name most
problems:

```bash
php bin/php/console ext:expmcp:status -s <siteaccess>
php bin/php/console ext:expmcp:selftest -s <siteaccess>
php bin/php/console ext:expmcp:log -s <siteaccess> --level=warning --lines=20
```

The server writes start-up errors to stderr as one line beginning with
`expmcp:` and to `var/log/expmcp.log`. An AI client usually shows only "failed
to connect"; run the same command in a terminal to see the line.

## After the update from ezmcp 0.2.0

- **The client reports the server as failed.** It is registered with
  `extension/ezmcp/bin/php/ezmcp_server.php`, which no longer exists. Put the
  stand-in in place or re-register the client with
  `extension/expmcp/bin/php/server.php` ([upgrading.md](upgrading.md#old-entry-point-legacyezmcpbinphpezmcp_serverphp)).
- **Every siteaccess is refused.** The allowlist is in an `ezmcp.ini` file and
  `[Compatibility] LegacySettings` is disabled, or the file sets nothing an
  `expmcp.ini` file does not override. `ext:expmcp:status` lists the values
  taken from `ezmcp.ini`; rename the files to `expmcp.ini.append.php`.
- **The log view is empty.** The log is now `var/log/expmcp.log`; the old
  entries stay in `var/log/ezmcp.log`.
- **Answers end with "Deprecated tool name".** The client or a prompt still
  calls an `ez_*` name, and `[Compatibility] LegacyToolNames=enabled` keeps
  it working. Replace `ez_` by `exp_`.
- **`Tool not found: "ez_…".`** Since 0.3.2 `[Compatibility] LegacyToolNames`
  is `disabled` by default, so the old names are not registered. Call the
  `exp_*` name, or set `LegacyToolNames=enabled` while clients still use the
  old ones.
- **Classes are missing or the wrong ones load.** `extension/ezmcp` and
  `extension/expmcp` are both complete copies; both carry `expMcpAdmin` and the
  module `mcp`. Keep only expmcp (the stand-in directory with nothing but
  `bin/php/ezmcp_server.php` is fine), then regenerate the autoloads.

## The SDK or vendor/autoload.php is missing

Symptoms: `ext:expmcp:status` shows `SDK  NOT INSTALLED (composer install in extension/expmcp)`;
the dashboard says "None found. Run composer install in extension/expmcp.";
the server stops with a class-not-found error for a `Mcp\...` class (or, on
an installation not yet upgraded to 3.0.0, a `PhpMcp\...` class -- see
[upgrading.md](upgrading.md#upgrading-from-032-to-300)).

Fix: the SDK belongs into the installation's root `vendor/`, like every
other PHP dependency. Require it in the root `composer.json` and install
there:

```bash
composer require mcp/sdk:~0.10.0
composer install
```

The HTTP transport additionally needs a PSR-7/PSR-17 implementation
(`guzzlehttp/psr7`; it comes with `guzzlehttp/guzzle`). Without one,
`--transport=http` stops with `No PSR-17 ... factories found`.

Only a standalone installation, whose root does not provide the SDK, runs
`composer install` inside `extension/expmcp` (the messages above still name
that variant). The server loads the root `vendor/autoload.php` first and the
extension's only when the root has no SDK.

The server also needs the installation's own root `vendor/autoload.php`. If
that is missing it stops at once:

```
expmcp: vendor/autoload.php missing — run 'composer install'.
```

## No expmcp class can be found / the module "mcp" does not exist

Symptoms: `Class "expMcpAdmin" not found` from a CLI command; `mcp/dashboard`
answers with "module not found"; no MCP entry under Setup.

The extension autoload map and the INI cache are generated, not committed:

```bash
php bin/php/ezpgenerateautoloads.php -e
php bin/php/ezcache.php --clear-tag=ini
php bin/php/ezcache.php --clear-id=template,template-override,design_base
```

On a server with persistent PHP workers, restart the workers too.

The MCP server itself does not depend on the autoload map (it loads its
classes explicitly), so the server may work while the CLI commands and the
module do not.

## Siteaccess is not allowed

```
expmcp: Siteaccess 'site' is not permitted by [Security] AllowedSiteAccesses in expmcp.ini. Allowed: admin, editor
FAIL The siteaccess site is not on the allowlist of expmcp.ini.
```

Add it to `[Security] AllowedSiteAccesses[]` in your override (see
[configuration.md](configuration.md#security)). If the message says
`The allowlist is empty, which denies every siteaccess.`, your list starts
with the reset line but has no entries, or expmcp's settings are not read at
all on that siteaccess (next section).

If you added the siteaccess and it is still refused, check what that
siteaccess really resolves:

```bash
php bin/php/console ext:expmcp:call -s <allowed siteaccess> --tool=exp_ini_resolve \
    --args='{"file":"expmcp.ini","block":"Security","setting":"AllowedSiteAccesses"}'
```

and clear the INI cache (`php bin/php/ezcache.php --clear-tag=ini`).

## The extension is not active on that siteaccess

expmcp can be active globally (`ActiveExtensions[]=expmcp`) or per
siteaccess (`ActiveAccessExtensions[]=expmcp`). When it is not active on the
siteaccess you start the server or a CLI command with:

- the extension's own `expmcp.ini` defaults are not read, only values from
  `settings/override` or other active extensions;
- the module `mcp` and its menu entry do not exist there;
- the cronjob part `mcp` is unknown there
  (`php runcronjobs.php -s <siteaccess> mcp` prints
  `Notice: No scripts found for execution.`);
- `ext:expmcp:*` commands still run (the extension autoload map is shared by
  all siteaccesses), but report the settings that siteaccess resolves, and
  `ext:expmcp:status` exits with 1 when that siteaccess is not allowed.

Per-siteaccess activation has to be added to **each** siteaccess's own
`settings/siteaccess/<name>/site.ini.append.php`. `ActiveAccessExtensions`
is not carried over from one siteaccess to another (for example through
`ExtensionSettingsSiteAccess`), so a second administration siteaccess needs
its own line.

The dashboard and `ext:expmcp:status` list where the extension is active and
how ("access extension", "Active everywhere").

## Write tools do not appear

Expected unless all three gate conditions hold. The log says which one is
missing at every start:

```
INFO      Read-only: the --allow-write command line flag was not given
INFO      Read-only: [Security] AllowWrite is not "true" in expmcp.ini
INFO      Read-only: [Security] AllowHttpWrite is not "true" in expmcp.ini (over http writes are open to per-agent token callers only)
```

A read-only server registers no write tool. `exp_system_info` lists each
one under `not_registered` with the reason (`write gate closed: …`).

When the gate is open:

```
WARNING   Write tools enabled {"siteaccess":"<siteaccess>","account":"<login>"}
INFO      Listening {"transport":"stdio","siteaccess":"<siteaccess>","write":true}
```

Check, in order:

1. `AllowWrite=true` resolves on that siteaccess (`exp_ini_resolve`, or the
   Settings view). The value must be exactly `true`.
2. The client starts the server with `--allow-write` (check the arguments in
   the MCP client's server configuration).
3. The transport is stdio.

A write that is refused although the tools exist is a policy question:
`exp_role_describe` with `login` = the write account, `module` and
`function` shows what the account may do.

`--allow-write` with `--transport=http` does not start at all; that is
intended (see [security.md](security.md#the-write-gate)).

## "Tool not found" (invalid params)

A client that calls a tool the server did not register gets the JSON-RPC
error *Invalid params* (`-32602`) with the message `Tool not found:
"<name>".` (`-32601`, method not found, was the answer up to 0.3.x; the
specification asks for `-32602`). The server logs such a call as a warning,
not as an error: it is the client's mistake (a typo, an old tool name), and
nothing on the server needs fixing. A tool is not registered when

- `[Tools] Disabled[]` names or matches it (`exp_render` is listed there by
  default);
- the profile does not select it (`[Tools] Profile`, `--profile`);
- it is a write tool and the write gate is closed (previous section);
- the part of the installation it needs is missing. These tools are then
  left out of every profile: `exp_content_job` and `exp_content_job_write`
  (content jobs, `expContentJob`), `exp_service` and `exp_service_write`
  (the extension expservices), `exp_access_check`
  (`expContentAccessReport`), `exp_audit` (the audit trail, `expAudit`). A
  part that ships in an extension counts only while that extension is
  active on the siteaccess;
- it is an old `ez_*` name and `[Compatibility] LegacyToolNames` is
  disabled (the default).

`exp_system_info` names every tool left out under `not_registered`, with the
reason. `ext:expmcp:tools --profile=<name>` says the same per tool, and
`ext:expmcp:call` refuses such a tool before starting a server:

```
FAIL exp_render is switched off by [Tools] Disabled[]=exp_render in expmcp.ini, so no server registers it. Remove that entry (settings/override/expmcp.ini.append.php) to call it.
FAIL exp_audit is not registered: it needs the audit trail (expAudit), which this installation does not have.
```

## A tool call comes back with isError

Since 0.3.2 a tool that refuses or fails answers with `isError: true`; the
text is still the JSON with `error` and, where there is one, a `hint`.
Clients that showed such answers as successful results before now show them
as failed calls. The rule: a top-level `error` string makes an answer an
error, unless it says `"performed": true` or carries `job_id`.
An answer cut to `[ToolSettings] ResponseMaxBytes` is no error; it says so
under `response_truncated`.

## The client disconnects or reports a protocol error (stdout discipline)

With stdio, a single byte on stdout that is not JSON-RPC breaks the
connection. expmcp captures kernel output, but check:

- `php bin/php/console ext:expmcp:log -s <siteaccess> --grep="Stray output"` or
  `--grep="wrote to stdout"` — captured output is logged as a warning, with
  the text. It points at the code that printed.
- PHP's own start-up messages (a missing module, a deprecation from
  `php.ini`) are printed before any PHP code runs. Run
  `php -v` with the same binary: if it prints warnings, fix the PHP
  configuration. `display_startup_errors` writes to stdout.
- A wrapper script around `php` must not print anything either.

Run the probe; it reports a malformed answer as a failed handshake or check:

```bash
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess>
```

## HTTP: the server does not start

```
expmcp: The HTTP transport is off. Set [TransportSettings] AllowHttp=true in expmcp.ini to start it, and use per-agent tokens; it is reachable by every local process and, without the Host/Origin check, by web pages in a browser. The stdio transport needs neither.
```

The HTTP transport is off by default. Set, in your override:

```ini
[TransportSettings]
AllowHttp=true
```

and send an agent token with every request ([security.md](security.md#agent-tokens)).
The shared `HttpToken` is deprecated and read-only. Without it the server starts,
but warns on stderr and in the log: `HTTP transport without [TransportSettings]
HttpToken: requests without any token are still admitted as legacy callers, so
every local process can call the tools.`

## HTTP: 401 or 403

The gate in front of the HTTP endpoint answers with a JSON-RPC error body:

| Status | Message | Cause |
|---|---|---|
| 403 | `Host not allowed.` | The host of the `Host` header is not on `[TransportSettings] AllowedHosts[]` (default `localhost`, `127.0.0.1`, `[::1]`). Behind a proxy: pass a `Host` header that is on the list, or add the name |
| 403 | `Origin not allowed.` | The request carries an `Origin` header that is not on `[TransportSettings] AllowedOrigins[]` (empty by default), typically a web page in a browser |
| 401 | `A valid bearer token is required.` | The bearer token is missing, malformed, unknown, revoked or expired, its user is missing or disabled, or (with `HttpToken` set) a request carries none or a different one. The log names the reason and the token's prefix; a valid token whose user lacks the policy `mcp/use` gets 403 |
| 404 | `Not found. The MCP endpoint is /mcp.` | The token and host were fine, the path is not `[TransportSettings] Path` |
| 400 | `More than one Host header.`, `More than one Content-Length header.`, `Malformed ...` | The listener could not read the request; nothing reached a tool |
| 408 | `Request incomplete.`, `Request body incomplete.` | The request did not arrive completely within 10 seconds |
| 413 / 431 | `Request body exceeds ...`, `Request headers too large.` | Body over 4 MiB, head over 64 KiB |

Answers of the SDK itself after the gate: **405** for `GET` (the server
opens no event stream; clients fall back to POST), **400** with
`Mcp-Session-Id header must be a valid UUID` or a missing session id,
**404** with `Session not found or has expired.` (see below).
Each refusal is logged as `HTTP request refused` with status, reason, host
and origin.

## HTTP: the port is in use

```
expmcp: Cannot listen on tcp://127.0.0.1:8080: Address already in use (48)
```

Port 8080 is a common default of other servers (application servers, PHP
worker servers, proxies, development servers). Set another port:

```ini
[TransportSettings]
Port=8099
```

or pass `--port=<n>`. Find the owner of a port with `ss -ltnp | grep :8080`.

## HTTP: "Refusing to bind"

The server binds only `127.0.0.1`, `::1` or `localhost`. That is a security
decision, not a bug: put a reverse proxy in front (see
[security.md](security.md#the-http-transport)).

## "Session not found or has expired."

The session of the client is gone: the server was restarted (sessions live
in its memory), the client sent `DELETE`, or the session sat idle longer
than its TTL: `[ServerSettings] SessionTtlSeconds` with stdio (default 30
days; the SDK's own default would be an hour), `[TransportSettings]
HttpSessionTtlSeconds` over HTTP (default 3600). A well-behaved client initializes again. With
stdio there is no new session without a new process: reconnect the server
in the client.

## Web endpoint: 503 while a session is open

The web endpoint keeps its sessions in the table `expmcp_session`. When that
table cannot be read (database down, table missing, permissions), the endpoint
answers `503` instead of `404`, so the client retries with the same session
instead of starting a new one. Check the database connection and that the
table exists (`ext:expmcp:schema -s <siteaccess> --dry-run`).

## 404 after the upgrade to 8.0.0

Web sessions opened before the upgrade carry no recorded principal. The SDK
serves such a session to no one, so the first request of an old session
answers `404` ("Session not found or has expired."), also for the token that
opened it. This happens once: the client initializes again and gets a new,
bound session. Nothing needs to be repaired on the server.

## 8.0.0 does not run on PHP 8.1

expmcp 8.0.0 needs PHP 8.2 or newer (`mcp/sdk` 0.10 requires it). On an
installation running PHP 8.1, `composer install` fails and the extension
cannot be run; stay on 7.1.0 or move the installation to PHP 8.2 or newer
first.

## Web endpoint: login redirect, 401 without a token, 404

- **A redirect to the login page** (302) means the siteaccess has
  `RequireUserLogin=true` and `mcp/endpoint` is not on its
  `[SiteAccessSettings] AnonymousAccessList[]`. The extension adds it; a
  siteaccess that resets the list in its own settings must list it again, and
  `[RoleSettings] PolicyOmitList[]` must contain it too. Clear the INI cache
  after the change.
- **401 although the token is right**: the web server dropped the
  `Authorization` header before PHP saw it. With Apache and PHP-FPM add
  `SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` (or `CGIPassAuth On`
  on Apache 2.4.13 and later). The endpoint reads `HTTP_AUTHORIZATION` and
  `REDIRECT_HTTP_AUTHORIZATION`, never the query string.
- **404 `Not found.`**: `[HttpEndpoint] Enabled` is not `true` for that
  siteaccess, or the siteaccess is not on `[Security] AllowedSiteAccesses[]`.
  Both look the same on purpose.
- **403**: the `Host` is not on `[HttpEndpoint] AllowedHosts[]` (an empty list
  refuses every host) or the `Origin` is not on `AllowedOrigins[]` (the message names
  `[TransportSettings]`; for the endpoint the list is `[HttpEndpoint]`), or the
  token is valid but its user lacks the policy `mcp/use`.
- **A POST is refused before PHP** (403/405 from a request filter, a WAF, a
  rule on `/mcp`): MCP clients POST JSON; allow the path for POST.
- **`/mcp` does not exist**: the short path needs a global URL alias `mcp` to
  `mcp/endpoint`; otherwise use `/<siteaccess>/mcp/endpoint`.

## The handshake answers another protocol version

Since 3.0.0, expmcp negotiates `2024-11-05`, `2025-03-26`, `2025-06-18` and
`2025-11-25`, and answers each with the version asked for. A client asking
for a version the SDK does not know gets `2025-11-25` back and decides
whether to continue. `2026-07-28` has no `initialize`: a client on that
version sends the version with every request, which only the HTTP
transport serves. The admin console and `ext:expmcp:call` ask for
`2025-11-25` and stop with `The server answered the handshake with protocol
version "..."` only when the answer is none they know.

## Results are stale after a change made elsewhere

The server is a long-running process. It reads `expmcp.ini` and other INI
files once, and the kernel keeps static caches of objects and classes. A
change made outside the server (an INI file, a class edited in the
administration interface, new PHP code) may not be visible to a server that
is already running.

Restart the server: reconnect it in the MCP client or restart the client
session. Writes made *through* expmcp clear the caches of the touched objects
themselves.

The same applies to the web side: on a server with persistent PHP workers,
the admin module's classes are the ones the workers loaded at start;
restart the workers after updating the extension.

## The log stays empty or is not written

The log is written by whichever system user starts the server. If
`var/log/expmcp.log` was created by one user (say, your shell user) and the
web server runs as another, servers started from the admin console cannot
write to it. They still work, but do not log; the dashboard shows "Not
writable for the web server".

Fix: run the CLI commands and the cronjob as the web server's user, or let
`php bin/php/console ext:expmcp:log-rotate -s <siteaccess> --force` recreate the log
writable for every user.

## The console or self-test times out

Raise `[AdminSettings] ConsoleTimeout` or `SelfTestTimeout`. On a loaded
machine the server start (kernel boot) is the slow part; the processes run
at `[AdminSettings] Nice` priority, which makes them yield to everything
else.

If the PHP binary is wrong (FPM instead of the CLI), set
`[AdminSettings] PhpBinary` to the CLI binary; the dashboard and
`ext:expmcp:status` show which binary is used.

## exp_solr_query says Solr is not usable

```json
{ "error": "Solr did not return a usable response.", "server_uri": "...", "hint": "..." }
```

The answer also carries `http_status` and a `hint` that depends on it:

- no `http_status`: no HTTP answer at all. The Solr instance is down or not
  reachable at `solr.ini [SolrBase] SearchServerURI`
  (`extension/ezfind_server/solr.sh status`).
- `404` or `405`: Solr runs, but the **core does not exist** (Solr 10 answers
  a POST to an unknown core with 405). Check the core name in
  `SearchServerURI` for this siteaccess.
- `401` or `403`: the credentials in `[SolrBase] SearchServerUserPass` were
  refused.

`eZSolrBase is unavailable` means ezfind is not active on the siteaccess.
All of these are reported as results and do not fail the self-test.

## exp_search finds nothing, or is refused

- **Nothing is found although the content exists.** With Solr, eZ Find's
  language filter applies: by default a siteaccess finds the content of its
  main language only. The answer names the filter in `language_filter`, and
  the `hint` of an empty answer repeats it. Pass `language: "all"` or a
  locale such as `ger-DE` to search other languages.
- **A trailing `?` finds less than the word alone.** It no longer does: plain
  text is normalised (lowercased, punctuation removed), so `Bruch?` is
  searched as `bruch`. Use `wo?d` or `wor*` with operators if a wildcard is
  meant; then the text is passed on as given.
- **`searched_text` and `shortened` appear in the answer.** The text was
  normalised or cut to 10 words (short words first), because Solr refuses a
  query with more clauses than `maxClauseCount`. Shorten the text yourself or
  add a `class_identifier` filter.
- **`The search failed: ...`** carries Solr's own message (a syntax error, the
  clause limit). Only an answer that is missing altogether is reported as a
  server that does not run. `exp_solr_query` shows the raw reply.

## Running the CLI as root

```
Running scripts as root may be dangerous.
If you think you know what you are doing, you can run this script with the
root account by appending the parameter --allow-root-user.
```

Prefer running as the installation's owner. If you must use root, append
`--allow-root-user`.

What expmcp does for you: after a run as root it hands `var/mcp` and the state
files written by `writeState()` to the owner and group of `var/`. A deploy user who owns
`var/`, with the web server in its group, can therefore still write the state
afterwards. Nothing is changed for a normal user, when `var/` itself belongs to
root, or when `var/mcp` is a link. If the hand-over fails, the state is still
written and one warning per process is logged.

A `var/mcp` that is already owned by root (from an older release) is handed
back on the next run as root. Files already inside stay root-owned until they
are rewritten; to fix everything at once, run this by hand:

```
chown -R <owner>:<group> var/mcp
```

Everything else a root run creates in `var/` (caches, logs, storage) stays
root-owned. Fixing that is the administrator's job; expmcp only looks after
`var/mcp`.
