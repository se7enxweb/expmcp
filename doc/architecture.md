# Architecture

expmcp is a long-running PHP process that boots the Exponential kernel once
for one siteaccess and then answers MCP requests from an AI client. It is
built on [`php-mcp/server`](https://github.com/php-mcp/server) (MIT), which
provides JSON-RPC framing, protocol negotiation, sessions and both
transports on a ReactPHP event loop. expmcp itself only provides the kernel
binding: boot, output discipline, the security gate and the tools.

## Process model

```
AI client (Claude Code, ...)
   |  stdio: newline-delimited JSON-RPC         or   HTTP POST /mcp (loopback, behind a proxy)
   v
bin/php/server.php --siteaccess=<sa> [--transport=..] [--allow-write] [--profile=<name>]
   |-- vendor/autoload.php (root), then extension/expmcp/vendor/autoload.php (SDK)
   |-- expMcpBootstrap::boot()      eZScript for <sa>, no session, modules + extensions, output captured
   |-- expMcpSettings::ini()        expmcp.ini (+ legacy ezmcp.ini values): log, transport, security
   |-- expMcpSecurity               allowlist + write gate
   |-- expMcpToolSelection          the profile ([Tools] Profile or --profile), Enabled[], Disabled[]
   |-- expMcpServerFactory::build() registers the native tools the profile selects (write tools only if
   |                                the gate is open) and, with [Services] Enabled, one generated tool
   |                                per expservices service (expMcpServiceCatalog)
   `-- Server::listen(transport)   event loop until the client closes stdin / the process is stopped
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
| `classes/expmcpserverfactory.php` | Builds the SDK server and registers the tools, and their old `ez_*` names as deprecated aliases with `[Compatibility] LegacyToolNames` |
| `legacy/ezmcp/bin/php/ezmcp_server.php` | Stand-in for the entry point of 0.2.0, to be copied to `extension/ezmcp/bin/php/`; replaces itself with `bin/php/server.php` |
| `classes/tools/*.php` | One class per tool (or pair of tools); each has static `description()` and `inputSchema()` and an instance `run()` |
| `classes/admin/*.php` | The admin module, CLI and cronjob support (`expMcp*` classes) |
| `modules/mcp/` | Admin module views |
| `design/admin/templates/mcp/` | Admin module templates |
| `bin/php/*.php` | CLI commands, reachable as `./console ext:expmcp:<name>` |
| `cronjobs/` | The cronjob part `mcp` |
| `tests/probe_stdio.php` | Protocol and tool probe over real stdio |

## Tool registration

Tools are registered by hand in `expMcpServerFactory` rather than discovered
from attributes. The schemas and descriptions are part of the contract with
the agent: a generated schema drifts silently, and the description decides
whether the right tool is picked at all.

Handlers are closures whose parameter names mirror the input schema; the SDK
maps incoming arguments onto them by name. The tool classes therefore have no
coupling to the SDK.

The admin module and `ext:expmcp:tools` read the same registrations
(`expMcpToolCatalog` parses the factory and calls the tool classes' static
methods), so a tool added to the server shows up there without a second list
to maintain.

The generated service tools are the deliberate exception: one tool per
expservices service, built from the service declarations by
`expMcpServiceCatalog` ([services.md](services.md)). The SDK binds arguments by
parameter name, so their handlers are written once per distinct parameter
list into a cached PHP file (`var/cache/expmcp/<uid>/handlers-<hash>.php`); the
catalogue itself is cached as JSON next to it. Building it takes about 80 ms,
reading it from the cache about 15 ms.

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
  that is already running. Restart the server; in Claude Code, reconnect it
  from `/mcp` or start a new session.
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

`composer.json` of the extension requires `php >= 8.1` and
`php-mcp/server ^3.3`, which brings `php-mcp/schema`, ReactPHP,
`opis/json-schema` and PSR interfaces. They are installed into
`extension/expmcp/vendor/` (not committed). The root `vendor/autoload.php` of
the installation is loaded first, so a package both provide (such as
`psr/log`) comes from the root.

expmcp depends on no other extension. `exp_solr_query` needs ezfind on the
siteaccess and reports its absence as a result rather than failing to start.

## Registries in the extension point survey

The kernel's extension point survey (Setup > RAD tools > Extension point survey, `setup/radsurvey/(show)/registries`)
counts and checks the registries expmcp declares in `settings/rad.ini.append.php` (format: the kernel's
`settings/rad.ini`, doc/bc/6.0/rad-extension-surface.md "Registries declared in rad.ini"):

| Registry | Read from | Each entry must be |
| --- | --- | --- |
| `expmcp_tools` | `expMcpToolCatalog::nativeClasses()` (the registrations of `expMcpServerFactory`) | a class extending `expMcpToolBase` |
| `expmcp_bridge_tools` | `expMcpBridge::tools()` | a class extending `expMcpToolBase` (listed, not added) |
| `expmcp_profiles` | `[ToolProfile_<name>]` | any |
| `expmcp_profile_tools` | `[ToolProfile_<name>] Tools[]` | a tool the server registers (listed, not added) |
| `expmcp_allowlists` | `[Security] AllowedSiteAccesses[]`, `[Services] AllowedReadDomains[]`, `AllowedWriteServices[]`, `AllowedNativeFunctions[]` | any (listed, not added) |

A profile naming a tool the server does not register is shown as broken. The generated tools `exp_svc_*` are not
listed here: each is a remote service of expservices, counted by the kernel's registry of remote services.
