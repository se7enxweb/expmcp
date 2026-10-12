# Architecture

expmcp is a long-running PHP process that boots the Exponential kernel once
for one siteaccess and then answers MCP requests from an AI client. It is
built on [`php-mcp/server`](https://github.com/php-mcp/server) (MIT), which
provides JSON-RPC framing, protocol negotiation, sessions and both
transports on a ReactPHP event loop. expmcp itself only provides the kernel
binding: boot, output discipline, the security gate and the tools.

## Process model

```
AI client (any MCP client)
   |  stdio: newline-delimited JSON-RPC         or   HTTP POST /mcp (loopback, AllowHttp=true)
   v
bin/php/server.php --siteaccess=<sa> [--transport=..] [--allow-write] [--profile=<name>]
   |-- vendor/autoload.php (root); extension/expmcp/vendor/autoload.php only if the root has no SDK
   |-- expMcpBootstrap::boot()      eZScript for <sa>, no session, modules + extensions, output captured
   |-- expMcpSettings::ini()        expmcp.ini (+ legacy ezmcp.ini values): log, transport, security
   |-- expMcpSecurity               allowlist (refuses to start on an unlisted <sa>) + write gate
   |-- transport                    stdio, or expMcpHttpTransport (only with AllowHttp=true; Host/Origin/token gate)
   |-- expMcpToolSelection          the profile ([Tools] Profile or --profile), Enabled[], Disabled[]
   |-- expMcpServerFactory::build() registers from expMcpToolTable the native tools the profile selects,
   |                                whose optional part exists (write tools only if the gate is open)
   |                                and, with [Services] Enabled, one generated tool per expservices
   |                                service (expMcpServiceCatalog); sets the instructions; installs
   |                                expMcpDispatcher
   `-- Server::listen(transport)   event loop until the client closes stdin / the process is stopped

per tools/call:
   expMcpDispatcher -> handler closure -> tool->run()
     expMcpToolBase::guard()        allowlist again (for the siteaccess the call names), output captured,
                                    limit clamping noted, secrets and personal data redacted
     expMcpDispatcher::present()    compact JSON, [ToolSettings] ResponseMaxBytes, isError for an error answer
```

A tool call costs milliseconds, because the kernel is already booted; a
start of the server costs roughly half a second to two seconds.

One server serves one siteaccess. To work with two siteaccesses, register
two servers.

## Components

| File | Role |
|---|---|
| `bin/php/server.php` | Entry point: options, autoloaders, boot, transport, error handling. Loads the extension's classes with `require_once`, because they are needed before the kernel (and its autoloader) exists |
| `classes/expmcpbootstrap.php` | Boots the kernel with all output captured; `guardOutput()` wraps each tool call |
| `classes/expmcplogger.php` | PSR-3 logger that writes only to the log file, never to stdout |
| `classes/expmcpsecurity.php` | Siteaccess allowlist and the three-way write gate, with the reasons a gate is closed |
| `classes/expmcpwriteguard.php` | Logs the write account in, checks policies, writes AUDIT lines, drops in-process caches after a write |
| `classes/expmcpsettings.php` | Reads `expmcp.ini` and, with `[Compatibility] LegacySettings`, applies values of not yet renamed `ezmcp.ini` files; reports each one |
| `classes/expmcptoolselection.php` | Tool profiles: which tools a server registers (`[Tools] Profile`, `--profile`, `Enabled[]`, `Disabled[]`), with the reason for each |
| `classes/expmcpidentity.php` | Runs one call as `[Services] ServiceUserLogin` and switches back; checks `ezjscore/call` |
| `classes/expmcpservicecatalog.php` | Turns the expservices declarations into tool definitions (names, schemas, required arguments, annotations) and writes the per-signature handler file |
| `classes/expmcpauditbranch.php` | Audit taxonomy branch `system.mcp.*` for the kernel's audit trail |
| `classes/expmcptooltable.php` | `expMcpToolTable`: the native tools, declared once — tool class, description and schema methods, title, write/destructive/idempotent, the optional part of the installation each needs, enums. Source of the schemas (with the shared `limit`/`offset` bounds) and the MCP annotations |
| `classes/expmcpserverfactory.php` | Builds the SDK server and registers the tools of the table (and their old `ez_*` names as deprecated aliases with `[Compatibility] LegacyToolNames`); writes the instructions; installs the dispatcher |
| `classes/expmcpdispatcher.php` | `expMcpDispatcher`: replaces the SDK's dispatcher; how a tool answer reaches the client (compact JSON, size limit, `isError`) |
| `classes/expmcphttptransport.php` | `expMcpHttpTransport`: the SDK's streamable HTTP transport with a Host/Origin/bearer-token gate in front of its request handler |
| `classes/expmcpredactor.php` | Redaction of secrets (always) and personal data (`[Privacy] RedactPersonalData`) |
| `legacy/ezmcp/bin/php/ezmcp_server.php` | Stand-in for the entry point of 0.2.0, to be copied to `extension/ezmcp/bin/php/`; replaces itself with `bin/php/server.php` |
| `classes/tools/*.php` | One class per tool (or pair of tools); each has static `description()` and `inputSchema()` and an instance `run()` |
| `classes/admin/*.php` | The admin module, CLI and cronjob support (`expMcp*` classes) |
| `modules/mcp/` | Admin module views |
| `design/admin/templates/mcp/` | Admin module templates |
| `bin/php/*.php` | CLI commands, reachable as `php bin/php/console ext:expmcp:<name>` |
| `cronjobs/` | The cronjob part `mcp` |
| `tests/probe_stdio.php` | Protocol and tool probe over real stdio |

## Tool registration

The native tools are declared once, in `expMcpToolTable`, rather than
discovered from attributes. The schemas and descriptions are part of the
contract with the agent: a generated schema drifts silently, and the
description decides whether the right tool is picked at all. Each row names
the tool class and the static methods that give its description and input
schema, a human-readable title, whether the tool writes (and if so whether
it is destructive and idempotent), the optional part of the installation it
needs (`feature`) and enums added to its schema.

From the table come:

- **the input schema**: the class's own schema plus the bounds every list
  tool shares — `limit` with `minimum` 1, `maximum` `[ToolSettings] MaxLimit`
  and `default` `DefaultLimit`; `offset` with `minimum` 0 — and the table's
  enums (`exp_access_check.function`, `exp_audit.channel`/`severity`), each
  only where the class does not state it itself;
- **the MCP annotations** of every tool: `title`, `readOnlyHint` (true only
  for read tools without side effects; `exp_render` fills caches and is not
  marked read-only), `destructiveHint`, `idempotentHint` and
  `openWorldHint: false` (every tool acts on this installation only);
- **whether it is registered at all**: a tool whose `feature` is missing
  (`expMcpToolBase::featureAvailable()`: the class exists and, for a part
  that ships in an extension such as eztags, expservices or ezfind, that
  extension is active) is not registered and is named under
  `not_registered` in `exp_system_info` with the reason, e.g. `needs the
  extension expservices, which this installation does not have`. Without
  the write gate the write tools are likewise left out, with
  `write gate closed: …`.

The handlers stay in `expMcpServerFactory`: closures whose parameter names
mirror the input schema; the SDK maps incoming arguments onto them by name.
The tool classes therefore have no coupling to the SDK.

The admin module, `ext:expmcp:tools` and `ext:expmcp:call` read the same
table (`expMcpToolCatalog`), so what they show is what a server registers,
without a second list to maintain.

After the registration the factory writes the `instructions` of the
`initialize` answer: what the tools are for, the siteaccess, the profile
and how many tools it registered, and whether the server writes (naming the
write account) or is read-only (with the reasons, pointing to
`exp_system_info` for the tools left out).

The generated service tools are the deliberate exception: one tool per
expservices service, built from the service declarations by
`expMcpServiceCatalog` ([services.md](services.md)). The SDK binds arguments by
parameter name, so their handlers are written once per distinct parameter
list into a cached PHP file (`var/cache/expmcp-<uid>/handlers-<hash>.php`); the
catalogue itself is cached as JSON next to it. Building it takes about 80 ms,
reading it from the cache about 15 ms.

## How an answer reaches the client

`php-mcp/server` 3.3.0 would turn a handler's return value into
pretty-printed JSON and set `isError` only when the handler throws. The
tools here report refusals as data (`{"error": …, "hint": …}`), which then
arrived as successful calls. `expMcpDispatcher` replaces the SDK's
dispatcher in the server's protocol (`install()`, after `build()`; the SDK
offers no hook for it) and every native tool's result passes through
`expMcpDispatcher::present()`:

- **compact JSON**: no indentation, slashes and Unicode unescaped;
- **a size limit**: at most `[ToolSettings] ResponseMaxBytes` bytes (100000;
  `0` switches it off). A larger answer keeps as many rows of its biggest
  list as fit and says so under `response_truncated` (`reason`,
  `max_bytes`, `list`, `returned`, `of`, `hint`); an answer without a list
  is cut and returned as `partial`;
- **`isError: true`** when the answer is an error: a top-level `error` key
  with a non-empty string — unless the answer says `"performed": true` (the
  work was done, the error is a side note) or carries `found` or `job_id`
  (a record that has an error field of its own). An error nested deeper,
  such as one failed row in a list, is data. The text is the same JSON,
  hints included.

The generated service tools, whose handlers the service catalog builds, get
the same treatment in the dispatcher when they answer with one JSON text
item. A call through an old `ez_*` name returns the tool's answer as the
first content item and a deprecation note as a second one.

## The HTTP transport

`--transport=http` starts only with `[TransportSettings] AllowHttp=true`.
The SDK's `StreamableHttpServerTransport` checks no `Host` or `Origin` and
answers `Access-Control-Allow-Origin: *`; its request handler is private.
`expMcpHttpTransport` therefore re-implements its `listen()` and passes a
middleware to ReactPHP's `HttpServer` before the SDK's handler. The
middleware refuses with a JSON-RPC error body:

- **403** when the host of the `Host` header, or of the `Origin` header when
  one is sent, is not on `[TransportSettings] AllowedHosts[]`;
- **401** when `[TransportSettings] HttpToken` is set and the request has no
  matching `Authorization: Bearer <token>`.

A request that passes gets the checked origin in
`Access-Control-Allow-Origin` (with `Vary: Origin`) instead of `*`.
Refusals are logged as warnings. The server still binds loopback only, and
never registers write tools over HTTP.

## Output discipline

With stdio, stdout is the protocol channel. expmcp:

1. sets `display_errors=stderr` before anything else runs;
2. captures everything the kernel prints while booting and logs it as a
   warning;
3. runs each tool inside `ob_start()`/`ob_get_clean()` and logs captured
   output as `Stray output during tool call`;
4. writes its own log only to the log file.

Fatal start-up errors go to stderr as one line prefixed `expmcp:` and to the
log, and the process exits with code 1 (2 for usage errors and a missing
`vendor/autoload.php`).

## Long-running process and kernel caches

The kernel is designed for request lifetimes. Static caches in `eZINI`,
`eZContentObject`, class attribute caches and the design resources stay
populated for the life of the server. Consequences:

- **Writes through expmcp** drop the caches of the objects they touched
  (`eZContentObject::clearCache()`, `eZContentCacheManager::clearObjectViewCacheArray()`),
  so the next read in the same server sees the new state.
- **Changes made elsewhere** (an INI file edited, a class changed in the
  administration interface, new PHP classes) may not be visible to a server
  that is already running. Restart the server: reconnect it in the MCP
  client or restart the client session.
- `exp_autoload_regen` runs the generator in a separate process and says that
  new classes are not visible to the running server until it restarts.

## How the admin module, CLI and cronjob reach the server

None of them boots the MCP server inside their own request. They start
`bin/php/server.php --siteaccess=<name>` as a child process
(`proc_open`, at `nice` priority, with a timeout and a minimal environment
of `PATH`, `HOME` and `LANG`, none of the web server's variables), do the MCP handshake over its stdin/stdout, call
`tools/list` and the requested tool, and close stdin, which ends the
server. The answer they show is therefore byte for byte what an AI client
receives, and a web request never loads a second siteaccess in-process.

The self-test runs `tests/probe_stdio.php`, which does the same with its own
client and checks every tool.

## Logging

One log, `var/log/expmcp.log` by default:

```
[2026-10-11 05:35:55] INFO      Read-only: the --allow-write command line flag was not given
[2026-10-11 05:35:55] INFO      Listening {"transport":"stdio","siteaccess":"<siteaccess>","write":false}
```

Format: `[timestamp] LEVEL message {json context}`. The SDK logs through the
same logger, so connection and session events appear too. The file is
written by whichever system user starts the server; see
[troubleshooting.md](troubleshooting.md#the-log-stays-empty-or-is-not-written)
for what that means when the web server and a shell user both start it.

## Dependencies

expmcp needs `php >= 8.1, < 8.6`, `ext-json`, `ext-mbstring`,
`php-mcp/server ^3.3` (which brings `php-mcp/schema`, ReactPHP,
`opis/json-schema` and PSR interfaces) and `psr/log`. In an installation
whose root `composer.json` requires `php-mcp/server`, they live in the
root `vendor/`, like every other PHP dependency; the extension has no
`vendor/` of its own. The extension's `composer.json` is for a standalone
installation: there `composer install` in `extension/expmcp/` fills
`extension/expmcp/vendor/`. The server loads the root `vendor/autoload.php`
first and the extension's only when the root does not provide the SDK —
never both, so two SDK versions cannot mix.

expmcp depends on no other extension. `exp_solr_query` needs ezfind on the
siteaccess and reports its absence as a result rather than failing to start.
