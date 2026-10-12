# Command line

All commands run from the installation root. Each one is a script in
`extension/expmcp/bin/php/`. On an Exponential 6 installation with the root
`./console`, they are also reachable as `./console ext:expmcp:<name>`:

```bash
./console list | grep mcp
```

```
  cron:mcp                                   Rotate var/log/expmcp.log once it reaches [LogSettings] RotateSize, keeping Ro... (+2 more)
ext:expmcp  — extension/expmcp/bin
  ext:expmcp:call            Run one MCP tool on a siteaccess through the real stdio server and print the JSON result
  ext:expmcp:server    Start the MCP server for one siteaccess (stdio for a local AI client, or HTTP); see --help
  ext:expmcp:log             Show the end of the MCP server log, filtered by --level, --audit or --grep
  ext:expmcp:log-rotate      Rotate the MCP server log at [LogSettings] RotateSize (--force rotates now, --dry-run shows)
  ext:expmcp:prune           Remove stale self-test and state files of the MCP admin module (--dry-run shows them)
  ext:expmcp:selftest        Run the MCP self-test (protocol probe) for a siteaccess and record the result for the dashboard
  ext:expmcp:status          Show the MCP server status: SDK, siteaccesses, allowlist, write gate, transport, log, last self-test
  ext:expmcp:tools           List the MCP tools with their arguments (--name=<tool> for one, --json for the schemas)
```

The two forms are equivalent:

```bash
./console ext:expmcp:status -s <siteaccess>
php extension/expmcp/bin/php/status.php -s <siteaccess>
```

Common rules:

- **`-s <siteaccess>` (or `--siteaccess=<siteaccess>`) matters.** The
  commands read `expmcp.ini` as that siteaccess resolves it, and `call`,
  `selftest` and the cronjob start the server for it. Use a siteaccess where
  expmcp is active and that is on the allowlist.
- `./console help ext:expmcp:<name>` or `--help` shows every option.
- These are ordinary kernel CLI scripts: run as **root** they stop and ask
  for `--allow-root-user` (`-r`). Prefer running them as the user that owns
  the installation (the web server's user), so files they create in `var/`
  stay writable for the web server.
- Exit code 0 means PASS, 1 means FAIL; the last line says which.

The MCP server itself (`bin/php/server.php`) is not a kernel CLI script and
does not use `-s`; see [Starting the server](#starting-the-server).

## ext:expmcp:status

The dashboard as text: SDK, where the extension is active, the allowlist,
the write gate, transport, log and the last self-test, and the ready
server command for each allowed siteaccess (`--json` also carries the JSON
client configuration).

```bash
./console ext:expmcp:status -s <siteaccess>
./console ext:expmcp:status -s <siteaccess> --json
```

```
MCP server (exponential-expmcp 0.3.1), siteaccess admin

Server software
  SDK                    php-mcp/server 3.3.0, php-mcp/schema 1.0.2
  Autoloader             extension/expmcp/vendor/autoload.php
  Entry point            extension/expmcp/bin/php/server.php
  PHP binary             /usr/bin/php
  Tools                  37 read-only, 10 write (gated)
  Generated tools        838 read, 305 write
  Profile                core (ini), 28 tools

Transport
  Default                stdio
  HTTP                   127.0.0.1:8099/mcp, plain JSON, with sessions

Siteaccesses
  admin                  access extension, allowed
  editor                 access extension, allowed
  Allowlist              admin, editor

Write gate (all three must hold)
  1 AllowWrite=true      met
  2 --allow-write        given per process
  3 stdio transport      met
  Write account          <login>

Log
  File                   var/log/expmcp.log, 42.4 KB
  Entries                516 info, 1 warnings, 1 errors, 0 AUDIT

Last self-test
  Result                 PASSED, 42 ok, 0 failed, 0 skipped, 1.9 s
  When                   2026-10-11 05:33:35, siteaccess admin, admin

Connect an MCP client
  expmcp-admin: php /path/to/exponential/extension/expmcp/bin/php/server.php --siteaccess=admin
```

(Example output; `admin` and `editor` are the siteaccess names of the
installation it was taken from.)

Exit code 1 when the SDK is not installed or no siteaccess is allowed.

## ext:expmcp:tools

Every tool with description and arguments, read from the server's own
registrations. Write tools are listed and marked, because they exist only
when the gate is open.

| Option | Meaning |
|---|---|
| `--name=<tool>` | Only this tool, with its full description and argument descriptions |
| `--schema` | Also print each tool's JSON input schema under its arguments |
| `--json` | Name, description, write flag and input schema as JSON |
| `--read-only` | Leave out the write tools |
| `--profile=<name>` | Say for this profile which tools a server registers and why (default `[Tools] Profile`) |
| `--active` | Only the tools the profile registers (write tools counted as if the gate were open) |
| `--native` / `--generated` | Only the native tools, or only the generated service tools (`exp_svc_*`) |
| `--profiles` | List the profiles with their tool counts and stop |

Every line names whether the tool is registered and why: `registered: profile core`,
`not registered: not in profile core`, `[Tools] Disabled[]=exp_render`,
`not in [Services] AllowedWriteServices[]`, `[Services] Enabled is not true`.

```bash
./console ext:expmcp:tools -s <siteaccess> --read-only
./console ext:expmcp:tools -s <siteaccess> --name=exp_class_list --schema
./console ext:expmcp:tools -s <siteaccess> --json > tools.json
./console ext:expmcp:tools -s <siteaccess> --profiles
./console ext:expmcp:tools -s <siteaccess> --profile=content --active
./console ext:expmcp:tools -s <siteaccess> --profile=all | wc -l
```

```
exp_ini_resolve  [read-only]
  Resolves an Exponential INI setting for a siteaccess and reports which file each value came from, in load o...
    file *                 string
    block                  string
    setting                string
```

`*` marks a required argument. The last line counts the tools listed, for
example `47 tool(s), 28 registered by profile core (ini); * = required argument. Run one with ext:expmcp:call (write tools need --allow-write).`

## ext:expmcp:call

Runs one tool through the real server over stdio, exactly as an AI client
would, and prints the JSON result.

| Option | Meaning |
|---|---|
| `--tool=<name>` | The tool, e.g. `exp_system_info`. An old name (`ez_system_info`) is accepted while `[Compatibility] LegacyToolNames` is enabled; the answer then ends with a deprecation note |
| `--args='<json>'` | Arguments as a JSON object, default `{}` |
| `--raw` | Print the whole JSON-RPC response instead of the decoded result |
| `--allow-write` | Start the server with `--allow-write` (write tools; needs `[Security] AllowWrite=true`) |
| `--timeout=<s>` | Seconds the call may take, default `[AdminSettings] ConsoleTimeout` |
| `--profile=<name>` | Tool profile the server starts with. Default: `[Tools] Profile` when that profile has the tool, else `all`, so every tool can be called |

```bash
./console ext:expmcp:call -s <siteaccess> --tool=exp_system_info
./console ext:expmcp:call -s <siteaccess> --tool=exp_ini_resolve \
    --args='{"file":"site.ini","block":"SiteSettings","setting":"DefaultAccess"}'
./console ext:expmcp:call -s <siteaccess> --tool=exp_class_list --args='{"limit":2}'
./console ext:expmcp:call -s <siteaccess> --tool=exp_class_describe --args='{"identifier":"no_such_class"}' --raw
```

```
{
    "file": "site.ini",
    "siteaccess": "admin",
    "block": "SiteSettings",
    "setting": "DefaultAccess",
    "value": "site",
    "is_array": false,
    "defined_in": "settings/override/site.ini.append.php"
}
PASS exp_ini_resolve on admin: 32 ms call, 455 ms start to stop, 13 tools registered
```

The final line reports the time of the call and of the whole server start,
and how many tools the started server registered (16 when the write gate is
open). The JSON result is printed on stdout and this line on stderr, so
`> result.json` captures only the result.

`PASS` (exit code 0) means the tool answered without an error. A tool that
answers with an `error` key (see [tools.md](tools.md#conventions-shared-by-all-tools))
prints the JSON and then `FAIL`, with exit code 1:

```
{
    "error": "eZSolrBase is unavailable — the ezfind extension is not active for this siteaccess."
}
FAIL exp_solr_query on admin: 25 ms call, 937 ms start to stop, 13 tools registered, the tool reported an error
```

Refusals happen before the server starts:

```
FAIL exp_cache_clear is a write tool. Pass --allow-write (and set [Security] AllowWrite=true) to run it.
FAIL The siteaccess site is not on the allowlist of expmcp.ini.
```

With `--allow-write` the call **can change content**. It acts as
`[Security] WriteUserLogin` and is logged as an AUDIT line.

## ext:expmcp:selftest

Runs the protocol probe (`tests/probe_stdio.php`) for the siteaccess and
stores the result where the dashboard shows it.

```bash
./console ext:expmcp:selftest -s <siteaccess>
./console ext:expmcp:selftest -s <siteaccess> --summary
```

```
PASS self-test on admin: 42 ok, 0 failed, 0 skipped, 2.9 s
```

Without `--summary` every check is printed (see
[the probe](#testsprobe_stdiophp)). The server is started read-only.

## ext:expmcp:log

The end of the server log, oldest of the shown entries first.

| Option | Meaning |
|---|---|
| `--lines=<n>` | Number of entries, default 50 |
| `--level=<level>` | Lowest level: `debug`, `info`, `notice`, `warning`, `error` (default `debug`, everything) |
| `--audit` | Only AUDIT lines (completed writes) |
| `--grep=<text>` | Only entries containing this text (case-insensitive) |
| `--regex=<pattern>` | Only entries matching this PCRE pattern, given with delimiters, e.g. `"/exp_(class\|ini)_/i"` |
| `--json` | Entries as JSON |

```bash
./console ext:expmcp:log -s <siteaccess> --lines=3 --level=warning
./console ext:expmcp:log -s <siteaccess> --audit
./console ext:expmcp:log -s <siteaccess> --grep="Read-only"
./console ext:expmcp:log -s <siteaccess> --regex='/^Read-only: the --allow-write/' --lines=1
```

An invalid pattern stops with
`FAIL --regex is not a valid PCRE pattern (give it with delimiters, e.g. "/text/i").`

The last line summarises: `3 of 824 entries shown, var/log/expmcp.log, 69.2 KB`.

## ext:expmcp:log-rotate

Rotates the log once it reaches `[LogSettings] RotateSize`: `expmcp.log`
becomes `expmcp.log.1`, older copies move up, copies beyond `RotateKeep` are
removed, and a new empty log writable for every user is created.

| Option | Meaning |
|---|---|
| `--force` | Rotate now, whatever the size |
| `--dry-run` | Only say what would be done |

```bash
./console ext:expmcp:log-rotate -s <siteaccess> --dry-run
```

```
var/log/expmcp.log: 69.6 KB, RotateSize 10.0 MB, RotateKeep 5
PASS not rotated: below RotateSize
```

## ext:expmcp:prune

Removes files the admin module left in its state directory
(`<var dir>/mcp/`) when a request was killed half-way, older than
`[AdminSettings] PruneAge`. Stored results (last self-test, resolved
settings, tool lists) are kept.

| Option | Meaning |
|---|---|
| `--age=<seconds>` | Minimum age, default `PruneAge` |
| `--dry-run` | Only list what would be removed |

```bash
./console ext:expmcp:prune -s <siteaccess> --dry-run
```

```
PASS 0 file(s) to remove, 7 kept, in var/mcp (age >= 3600 s)
```

## Starting the server

```bash
php extension/expmcp/bin/php/server.php --help
```

```
expmcp — MCP server for Exponential

  php extension/expmcp/bin/php/server.php --siteaccess=<name> [options]

  --siteaccess=<name>       Siteaccess to run under (required, must be on
                            [Security] AllowedSiteAccesses in expmcp.ini)
  --transport=stdio|http    Transport, default [TransportSettings] DefaultTransport
  --host=<ip>               HTTP only, loopback addresses only,
                            default [TransportSettings] Host
  --port=<n>                HTTP only, default [TransportSettings] Port (8080 when unset)
  --path=<path>             HTTP only, default [TransportSettings] Path (/mcp when unset)
  --profile=<name>          Tool profile ([ToolProfile_<name>] of expmcp.ini),
                            default [Tools] Profile
  --allow-write             Arm write tools (also needs [Security] AllowWrite=true
                            and the stdio transport)
  --help                    This text
```

It can also be started as `./console ext:expmcp:server --siteaccess=<name>`;
the console's own banner goes to stderr, so stdout stays clean for the
protocol. For client registrations the direct `php .../bin/php/server.php`
form is the simpler one.

Clients registered with ezmcp 0.2.0 start `extension/ezmcp/bin/php/ezmcp_server.php`.
The stand-in `legacy/ezmcp/bin/php/ezmcp_server.php`, copied there, keeps them
working; see [upgrading.md](upgrading.md#old-entry-point-legacyezmcpbinphpezmcp_serverphp).

You rarely start the stdio server by hand: the AI client starts it (see
[INSTALL.md](../INSTALL.md#9-register-the-server-with-an-mcp-client)). Started in
a terminal it waits for JSON-RPC on stdin.

A typical registration, as JSON client configuration (where it lives depends
on the MCP client):

```json
{
  "mcpServers": {
    "expmcp-<siteaccess>": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=<siteaccess>"]
    }
  }
}
```

The HTTP transport runs until stopped:

```bash
php extension/expmcp/bin/php/server.php --siteaccess=<siteaccess> --transport=http --port=8099
```

```bash
curl -s -X POST http://127.0.0.1:8099/mcp \
  -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-03-26","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'
```

```
{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":"2025-03-26","capabilities":{"tools":{}},"serverInfo":{"name":"exponential-expmcp","version":"0.2.0"},"instructions":"..."}}
```

The response carries an `Mcp-Session-Id` header that later requests must
send back (unless `Stateless=true`). Read [security.md](security.md#the-http-transport-has-no-authentication-and-no-origin-check)
before exposing it.

Exit codes: 0 after a clean shutdown, 1 for a refused start (siteaccess
not allowed, `--allow-write` with HTTP, non-loopback host, port in use,
kernel boot failure), 2 for a missing `--siteaccess` or a missing
`vendor/autoload.php`.

## tests/probe_stdio.php

The protocol probe that the self-test runs. It starts the server, speaks
real MCP over stdio and checks it against the tool contract
`tests/acceptance-cases.json`, never against the server's own `tools/list`:
the handshake, that exactly the contracted tools are registered with their
required inputs, every case of the contract (positive ones and refusals such
as an unknown class or a path outside `var/log`), calls that depend on an
earlier answer, a siteaccess alternation that proves a foreign
`exp_ini_resolve` read leaves nothing behind, the old `ez_*` tool names
(registered as deprecated aliases, or refused, as `[Compatibility]
LegacyToolNames` says), and the write gate. Every tool
needs at least one passing positive case, unless the contract excludes it
with a reason; the probe then prints a `skip` line with that reason. It
exits non-zero when any check failed, so it fits CI.

```bash
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess>
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess> --allow-write   # write tools registered, only refusals called
```

```
expmcp probe (siteaccess: admin, mode: read_only)

-- protocol --
  ok    initialize returns a result
  ok    server identifies itself
  ok    tools capability advertised

-- inventory (extension/expmcp/tests/acceptance-cases.json) --
  ok    every contract tool is registered
  ok    no tool is registered that the contract does not name
  ...
-- cases --
  ok    exp_system_info: system info reports the booted siteaccess
  ...
  ok    exp_solr_query: solr answers or states why it cannot
        (answered with error)
  ...
  ok    exp_user_get: user get resolves a login
  ok    every tool passed a positive case

-- chained --
  ok    exp_user_get resolves a user id

-- siteaccess alternation --
  ok    exp_ini_resolve answers for editor
  ...
-- write gate --
  ok    calling an unregistered write tool is refused

probe passed
```

The siteaccess alternation needs a second allowed siteaccess and is skipped
with a `skip` line when the allowlist holds only one. The self-test runs the
probe in read-only mode.

Facts that depend on the environment do not fail it: if Solr is down,
`exp_solr_query` only has to say so. The probe keeps stdin open for the
whole exchange; a plain shell pipe would close the stream before the server
answers.
