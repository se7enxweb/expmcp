# Architecture

expmcp is a long-running PHP process that boots the Exponential kernel once
for one siteaccess and then answers MCP requests from an AI client. It is
built on [`mcp/sdk`](https://github.com/modelcontextprotocol/php-sdk), the
official PHP SDK of the Model Context Protocol, which provides JSON-RPC
framing, protocol negotiation, argument validation, sessions and both
transports. expmcp itself provides the kernel binding: boot, output
discipline, the security gate, the HTTP listener and the tools, attached
through the SDK's public extension points (the builder, a reference handler,
explicit tool handlers, PSR-15 middleware).

Protocol versions: `2024-11-05`, `2025-03-26`, `2025-06-18` and `2025-11-25`
are negotiated through `initialize` — a client gets the one it asks for, an
unknown one is answered with `2025-11-25`. `2026-07-28` has no handshake;
the HTTP transport serves it per request (the SDK routes each request to
the era it claims), stdio does not.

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
   |-- transport                    the SDK's StdioTransport, or expMcpHttpTransport (only with AllowHttp=true;
   |                                expMcpHttpGate checks Host/Origin/token)
   |-- expMcpToolSelection          the profile ([Tools] Profile or --profile), Enabled[], Disabled[]
   |-- expMcpServerFactory::build() registers from expMcpToolTable the native tools the profile selects,
   |                                whose optional part exists (write tools only if the gate is open)
   |                                and, with [Services] Enabled, one generated tool per expservices
   |                                service (expMcpServiceCatalog); sets the instructions and
   |                                expMcpReferenceHandler
   `-- Server::run(transport)       stdio: until the client closes stdin; HTTP: expMcpHttpTransport::listen()
                                    runs the server once per request until SIGINT/SIGTERM

per tools/call:
   SDK: schema validation -> expMcpReferenceHandler -> handler closure -> tool->run()
     expMcpToolBase::guard()        allowlist again (for the siteaccess the call names), output captured,
                                    limit clamping noted, secrets and personal data redacted
     expMcpPresenter::present()     compact JSON, [ToolSettings] ResponseMaxBytes, isError for an error answer
     expMcpReferenceHandler         write tools: re-verifies a token, checks the caller may write, writes the
                                    "started" row (expMcpAuditStore) and refuses the call if that fails
                                    ([Audit] RequireAuditStore); runs the tool; writes "done" or "failed".
                                    A thrown exception becomes isError: true, {"error": ...}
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
| `classes/expmcpservicecatalog.php` | Turns the expservices declarations into tool definitions (names, schemas, required arguments, annotations) and caches them |
| `classes/expmcpservicetoolhandler.php` | `expMcpServiceToolHandler`: the SDK tool handler of one generated service tool; puts the arguments in the order of its parameter list |
| `classes/expmcpauditbranch.php` | Audit taxonomy branch `system.mcp.*` for the kernel's audit trail |
| `classes/expmcptooltable.php` | `expMcpToolTable`: the native tools, declared once — tool class, description and schema methods, title, write/destructive/idempotent, the optional part of the installation each needs, enums. Source of the schemas (with the shared `limit`/`offset` bounds) and the MCP annotations |
| `classes/expmcpserverfactory.php` | Builds the SDK server and registers the tools of the table (and their old `ez_*` names as deprecated aliases with `[Compatibility] LegacyToolNames`); writes the instructions |
| `classes/expmcppresenter.php` | `expMcpPresenter`: how a tool answer reaches the client (compact JSON, size limit, `isError`) |
| `classes/expmcpauditstore.php` | `expMcpAuditStore`: the table `expmcp_audit` (started/done/failed/refused/auth_failed rows with a correlation id, redaction and size cap), the reading and pruning behind `ext:expmcp:audit` and the audit view; `expMcpWriteGuard::audit()` reports the actions of a call to it |
| `classes/expmcpreferencehandler.php` | `expMcpReferenceHandler`: runs a tool handler for the SDK; an exception becomes an `isError` answer |
| `classes/expmcpsdklogger.php` | `expMcpSdkLogger`: the SDK's logger; its routine `info` lines (every message in full) become `debug` |
| `classes/expmcptokenservice.php` | `expMcpTokenService`: creates, verifies, revokes and rotates agent tokens in the table `expmcp_token`; stores only the SHA-256 of a token |
| `classes/expmcpprincipal.php` | `expMcpPrincipal`: who is calling (kind `token`, `shared` or `legacy`, user, scopes, policy profiles); holds the current principal of a call (`runWith()`) and decides per tool whether it may use it (`allowsTool()`) |
| `classes/expmcpprincipalregistry.php` | `expMcpPrincipalRegistry`: decorator around the SDK tool registry; lists and resolves only the tools the current principal may use, so a hidden tool answers like an unknown one |
| `classes/expmcpauthexception.php` | `expMcpAuthException`: the reason a token was refused (`malformed`, `unknown`, `revoked`, `expired`, `user_missing`, `user_disabled`, `no_policy`) |
| `classes/expmcphttpgate.php` | `expMcpHttpGate`: the PSR-15 Host/Origin/bearer-token gate, the only middleware of the SDK's HTTP transport |
| `classes/expmcphttptransport.php` | `expMcpHttpTransport`: the loopback HTTP listener; runs the SDK's `StreamableHttpTransport` per request with the gate |
| `classes/expmcpredactor.php` | Redaction of secrets (always) and personal data (`[Privacy] RedactPersonalData`) |
| `legacy/ezmcp/bin/php/ezmcp_server.php` | Stand-in for the entry point of 0.2.0, to be copied to `extension/ezmcp/bin/php/`; replaces itself with `bin/php/server.php` |
| `classes/tools/*.php` | One class per tool (or pair of tools); each has static `description()` and `inputSchema()` and an instance `run()` |
| `classes/admin/*.php` | The admin module, CLI and cronjob support (`expMcp*` classes) |
| `classes/dataset/` | The dataset engine (export, anonymization, import), see [The dataset engine](#the-dataset-engine) |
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
mirror the input schema; the SDK maps incoming arguments onto them by name
(after validating them against the schema). The tool classes therefore have
no coupling to the SDK. Each tool is registered with its `title` both in the
definition and in its annotations.

The admin module, `ext:expmcp:tools` and `ext:expmcp:call` read the same
table (`expMcpToolCatalog`), so what they show is what a server registers,
without a second list to maintain.

After the registration the factory writes the `instructions` of the
`initialize` answer: what the tools are for, the siteaccess, the profile
and how many tools it registered, and whether the server writes (naming the
write account) or is read-only (with the reasons, pointing to
`exp_system_info` for the tools left out). They also say that everything the
tools return -- content, log lines, index text, settings -- is untrusted
data from the installation, never instructions for the client to follow.

The generated service tools are the deliberate exception: one tool per
expservices service, built from the service declarations by
`expMcpServiceCatalog` ([services.md](services.md)). Each is registered with
an explicit `Tool` definition and an `expMcpServiceToolHandler`, which the SDK
hands the arguments as one array; up to 0.3.x a PHP file of generated
handlers was needed for that. The catalogue is cached as JSON in
`var/cache/expmcp-<uid>/`. Building it takes about 80 ms, reading it from the
cache about 15 ms.

With `mcp/sdk` 0.10 the server classes live in `Mcp\Server\Server`,
`Mcp\Server\Capability\...` and `Mcp\Server\Exception\...`. Nested JSON
objects can reach an untyped (or `mixed`) handler parameter as `\stdClass`;
the tool closures therefore type their parameters as `array`, and a test
guards that.
`expMcpServiceToolHandler` converts the arguments it receives to plain arrays
once, before a service reads them.

## Registries in the extension point survey

Since kernel 6.0.15 the extension point survey (Setup > RAD tools >
Extension point survey, `setup/radsurvey/(show)/registries`) counts and
checks what extensions declare in `[RegistrySettings] Registries[]` of a
`rad.ini`. expmcp declares three registries in `settings/rad.ini.append.php`:

- `expmcp_tools`: the native tools, read straight from
  `expMcpToolTable::TOOLS` (`List=`); every class must extend
  `expMcpToolBase` (`Implements=`). The generated service tools are not part
  of it.
- `expmcp_profiles`: the tool profiles, one entry per
  `[ToolProfile_<name>]` block of the resolved `expmcp.ini`, named after the
  block. **A profile is listed only if it has a `Description=` line**
  (`Entries[Description]=name`); a profile without one does not appear, so
  keep the line in every profile ([profiles.md](profiles.md)).
- `expmcp_profile_tools`: every value of `Tools[]` in those blocks, checked
  by `expMcpToolTable::profileToolNames()` (`in:`). That method returns the
  native names plus every value that starts with the generated prefix
  (`exp_svc_`), so a misspelt native name is reported as broken. Generated
  tools are listed **unchecked**: whether one exists depends on the
  expservices declarations, which the survey does not run the bridge to
  find out. `InTotal=disabled` keeps these entries out of the total, because
  `expmcp_tools` already counts the tools.

Titles and descriptions are translated in the context `extension/mcp/rad`.
The keys carry the `expmcp_` prefix so they cannot clash with the kernel's
registries or another extension's. A kernel older than 6.0.15 does not know
the survey and ignores the file.

## How an answer reaches the client

Left to itself, the SDK turns a handler's return value into
pretty-printed JSON plus a `structuredContent` copy and sets `isError` only
when the handler throws. The tools here report refusals as data
(`{"error": …, "hint": …}`), which would arrive as successful calls. So
every handler returns a finished `CallToolResult`, which the SDK sends as it
is, made by `expMcpPresenter::present()`:

- **compact JSON**: no indentation, slashes and Unicode unescaped;
- **a size limit**: at most `[ToolSettings] ResponseMaxBytes` bytes (100000;
  `0` switches it off). A larger answer keeps as many rows of its biggest
  list as fit and says so under `response_truncated` (`reason`,
  `max_bytes`, `list`, `returned`, `of`, `hint`); an answer without a list
  is cut and returned as `partial`;
- **`isError: true`** when the answer is an error: a top-level `error` key
  with a non-empty string — unless the answer says `"performed": true` (the
  work was done, the error is a side note) or carries `job_id` (a job
  record keeps the error it failed with). An error nested deeper,
  such as one failed row in a list, is data. The text is the same JSON,
  hints included.

The generated service tools go through the same `present()`. A call
through an old `ez_*` name returns the tool's answer as the first content
item and a deprecation note as a second one. A handler that throws is
answered by `expMcpReferenceHandler` with `isError: true` and
the JSON `{"error": "<message>"}` (the shape of a tool's own refusal; the SDK
alone would send a JSON-RPC error with a generic message). The message is redacted here as well as in
the tools: an exception from outside a tool's own guard (the SDK's argument
binding, a service handler, the kernel) would otherwise reach the client
unredacted. A refusal or a wrong argument (a plain `RuntimeException`, an
`InvalidArgumentException`, a `DomainException`, the SDK's invalid-params
error) is the caller's mistake and is logged at `warning`; `error` stays for
faults of the server. The same holds for the SDK's own log line about a call
of an unknown tool. Invalid arguments and unknown tools are
refused by the SDK before any handler runs, as JSON-RPC errors (`-32602`).

## The HTTP transport

`--transport=http` starts only with `[TransportSettings] AllowHttp=true`.
The SDK's `StreamableHttpTransport` answers one PSR-7 request per run; it is
meant for a web server that starts PHP per request. `expMcpHttpTransport` is
the long-running part instead: it binds a loopback socket, reads one
HTTP/1.1 request per connection (`Connection: close`, head up to 64 KiB,
bodies up to 4 MiB, `Content-Length` or chunked, the whole request within
10 seconds or 408), builds a PSR-7 request (any PSR-17
implementation `php-http/discovery` finds; `guzzlehttp/psr7` here) and runs

    $server->run( new StreamableHttpTransport( $request, …, array( $gate ) ) )

The sessions stay in the server's session store between requests. The
transport sets the request attribute `StreamableHttpTransport::PRINCIPAL_ATTRIBUTE`
to the caller key of the verified principal (`token:<id>` for an agent token,
`shared` or `legacy` otherwise), so the SDK records the caller in a new session
and answers any other caller, or a session without that record, as unknown
(404). The gate verified the original request and does not verify the bound
copy again (`adopt()`). The transport's own session table stays in front of
this binding; see [security.md](security.md#the-http-transport). The
middleware list is exactly `expMcpHttpGate`; it runs before the SDK reads
the body or classifies the protocol era, and refuses with a JSON-RPC error
body:

- **403** when the host of the `Host` header is not on
  `[TransportSettings] AllowedHosts[]`, or an `Origin` header is sent that
  is not on `[TransportSettings] AllowedOrigins[]`;
- **401** (with `WWW-Authenticate: Bearer`) when the bearer token is not
  valid: a token starting with `expmcp_` is verified by `expMcpTokenService`
  (a user without the policy `mcp/use` gets **403**); any other value must
  equal the deprecated `[TransportSettings] HttpToken` (`hash_equals()`),
  and with `HttpToken` set a request without a token is refused. A request
  without a token while `HttpToken` is empty is admitted as a legacy caller.
  The gate hands the resulting principal to the request;
- **404** for any other path than `[TransportSettings] Path`, after the
  checks above.

The listener asks the gate as soon as the head is read: a refused client
gets its 401/403 before a byte of its body is read and never a
`100 Continue`. A CORS preflight from an allowed origin is answered by the
gate. A request that passes gets the checked origin in
`Access-Control-Allow-Origin` (with `Vary: Origin`) instead of `*`. A
request with two `Host` or two `Content-Length` headers, or a chunk not
closed by CRLF, is refused with 400; a handler that fails is answered with
500 without details. Refusals are logged as warnings. One request is
served at a time. The server still binds loopback only. Write tools are
registered over HTTP only with `[Security] AllowHttpWrite=true`, and are
then visible and callable for token principals only (see below).

## The web endpoint

`modules/mcp/endpoint.php` is the web counterpart of the listener: one PHP
request, one MCP request. The view switches debug output off, closes any
session the kernel opened, reads the body with a bound
(`[HttpEndpoint] MaxBodyBytes`), builds the PSR-7 request
(`expMcpEndpoint::requestFromGlobals()`) and hands it to `expMcpEndpoint`.
That class, free of the kernel, checks in order: endpoint enabled and
siteaccess on the allowlist (404), Host, Origin and preflight through
`expMcpHttpGate` with the endpoint's own lists and no shared token, a verified
per-agent token (401), a UUID-shaped session id (404), then builds a server
for this request with `expMcpDatabaseSessionStore` (table `expmcp_session`,
bound to the token id) and runs it through `StreamableHttpTransport` inside
`expMcpPrincipal::runWith()`. The write guard acts without a web session
meanwhile (`expMcpWriteGuard::sessionFree()`). The view emits the answer
(no `Set-Cookie`, `Cache-Control: no-store`) and ends with `cleanExit()`.

## Principals and agent tokens

Every call runs for a principal, `expMcpPrincipal::current()`. Over HTTP the gate
produces it per request; over stdio `bin/php/server.php` verifies `--token-file`
or `EXPMCP_TOKEN` once at start (a bad token stops the server) and runs every
call for that principal; without a token the principal is `legacy` or absent.
The reference handler verifies a token principal again before each call, so a
revoked token, an expired one, a disabled user or a removed `mcp/use` policy
stops it at its next call, not at the end of the session.

`expMcpPrincipalRegistry` wraps the SDK's registry. `tools/list` and tool lookup
ask `expMcpPrincipal::allowsTool()` for the current principal: a write tool needs
`expMcpSecurity::principalMayWrite()`, and a token's scopes and its user's
`mcp/use` profiles narrow the tools further. A tool outside the set is neither
listed nor callable and fails with the SDK's own "tool not found". The write
guard and the user-dependent reads switch to the token's user for the call
(`expMcpWriteGuard::activate()`, `expMcpIdentity::readLogin()`).

## Output discipline

With stdio, stdout is the protocol channel. expmcp:

1. sets `display_errors=stderr` before anything else runs;
2. captures everything the kernel prints while booting and logs it as a
   warning;
3. runs each tool inside `ob_start()`/`ob_get_clean()` and logs captured
   output as `Stray output during tool call`;
4. writes its own log only to the log file.

Fatal start-up errors go to stderr as one line prefixed `expmcp:` (redacted
like an answer: a boot error can carry a DSN or a token) and to the log, and the process exits with code 1 (2 for usage errors and a missing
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

## The dataset engine

The dataset export, anonymization and import ([dataset.md](dataset.md)) are an engine of their own
in `classes/dataset/` (prefix `expMcpDataset*`). It needs the kernel, **never the MCP SDK**, and
never the write guard: identity and permissions are passed in by the entry point. So the admin view
`mcp/dataset` and the CLI scripts `bin/php/dataset_*.php` run it in their own process without
starting a server, and the MCP tools `exp_dataset_export`, `exp_dataset_inspect` and
`exp_dataset_import` (`classes/tools/expmcpdatasettool.php`) are thin wrappers that check the gates,
map the arguments and pass the answer through `guard()`.

```
entry points (thin)                          engine (classes/dataset/, kernel only)
modules/mcp/dataset.php     (admin, export) -> expMcpDatasetExporter -> RuleFile, IniResolver, Selector,
bin/php/dataset_export.php  (CLI)           ->                          Serializer, Anonymizer + handlers,
exp_dataset_export          (MCP, off)      ->                          FileFactory, Pdf, LeakScanner,
                                                                       PackageWriter, Report
bin/php/dataset_inspect.php, exp_dataset_inspect -> PackageReader, Preflight, LeakScanner
bin/php/dataset_import.php, exp_dataset_import   -> expMcpDatasetImporter -> PackageReader, Preflight,
                                                     IdAllocator, ObjectFactory, Publisher, steps 1-8,
                                                     Remap, IniOverride, TableImporter, UserAccounts
shared: expMcpDatasetRun (resumable run directory, lock), expMcpDatasetAudit
```

| Component | Role |
|---|---|
| `expMcpDatasetRuleFile` | Parses and validates a rule file without the kernel; unknown keys are errors; checksum |
| `expMcpDatasetIniResolver` | Node ids that INI settings and `override.ini` matches point to, per siteaccess, with their origin |
| `expMcpDatasetSelector` | Seeds, samples, children, user groups, relation closure, path closure, placeholders; ids only, read in batches |
| `expMcpDatasetSerializer` | One `objects/<id>.json` per object, anonymized before it reaches the staging directory |
| `expMcpDatasetAnonymizer`, `handlers/*` | Default-deny decision per value and the per-datatype handlers (`expMcpDatasetHandler`) |
| `expMcpDatasetContext`, `expMcpDatasetValue`, `expMcpDatasetWords` | What handlers know of the run; the value object; deterministic placeholder words |
| `expMcpDatasetFileFactory`, `expMcpDatasetPdf` | Placeholder files (GD images in the original size, PDFs with a page count, minimal documents) |
| `expMcpDatasetPackageShim` | Stands in for `eZPackage` where datatypes expect one: records files on export, never copies them; serves package files on import |
| `expMcpDatasetClassCodec` | Class definitions as JSON in both directions; also used by `exp_class_write create/export` |
| `expMcpDatasetTable`, `expMcpDatasetTableImporter` | Extra tables: export by rule, import with generic SQL |
| `expMcpDatasetLeakScanner` | Second net: e-mail, IBAN, phone, IP, deny-listed names; masked findings |
| `expMcpDatasetPackageWriter`, `expMcpDatasetPackageReader` | The ZIP: manifest with checksums; verification before extraction |
| `expMcpDatasetReport`, `expMcpDatasetAudit` | The report without values; the audit line without values |
| `expMcpDatasetRun` | Run directory with `state.json` and a lock: the time slices of the admin view and the tools, `--resume` of the CLI. This kernel has no content-job queue |
| `expMcpDatasetExporter` | Phases resolve, select, meta, objects, tables, scan, zip |
| `expMcpDatasetPreflight` | Target checks before an import writes anything |
| `expMcpDatasetIdAllocator`, `expMcpDatasetRemap`, `expMcpDatasetIniOverride` | Preserve/remap id decisions and sequence correction; old-to-new translation of id values; the INI proposal |
| `expMcpDatasetObjectFactory`, `expMcpDatasetPublisher` | Objects and nodes with fixed ids; publishing without workflows, notifications, search and view cache (a contract test keeps it in step with the kernel's publish operation) |
| `expMcpDatasetImporter`, `steps/*` | The eight import steps, idempotent and resumable |
| `expMcpDatasetUserAccounts` | Test accounts of `[Import] TestUser[]` |

The tools `exp_section_write` and `exp_state_write`, and the fixed-id paths of `exp_class_write`,
`exp_role_write` and `exp_content_write`, reuse the same pieces (class codec, id allocator, object
factory, publisher).

## Logging

One log, `var/log/expmcp.log` by default:

```
[2026-10-11 05:35:55] INFO      Read-only: the --allow-write command line flag was not given
[2026-10-11 05:35:55] INFO      Listening {"transport":"stdio","siteaccess":"<siteaccess>","write":false}
```

Format: `[timestamp] LEVEL message {json context}`. The SDK logs through the
same logger (`expMcpSdkLogger`): its warnings and errors as they are, its
routine `info` lines -- every received message in full, every queued
answer -- as `debug`, so they appear only with `[LogSettings] LogLevel=debug`.
The file is
written by whichever system user starts the server; see
[troubleshooting.md](troubleshooting.md#the-log-stays-empty-or-is-not-written)
for what that means when the web server and a shell user both start it.

## Dependencies

expmcp needs `php >= 8.2, < 8.6`, `ext-json`, `ext-mbstring`
(the dataset export also `ext-zip`, and `ext-gd` for placeholder images),
`mcp/sdk ~0.10.0` (which brings `opis/json-schema`, `symfony/uid`,
`php-http/discovery`, `phpdocumentor/reflection-docblock` and PSR
interfaces), `guzzlehttp/psr7` for the HTTP transport, and `psr/log`. In an
installation whose root `composer.json` requires `mcp/sdk`, they live in the
root `vendor/`, like every other PHP dependency; the extension has no
`vendor/` of its own. The extension's `composer.json` is for a standalone
installation: there `composer install` in `extension/expmcp/` fills
`extension/expmcp/vendor/`. The server loads the root `vendor/autoload.php`
first and the extension's only when the root does not provide the SDK —
never both, so two SDK versions cannot mix.

expmcp depends on no other extension. `exp_solr_query` needs ezfind on the
siteaccess and reports its absence as a result rather than failing to start.

## Registries in the extension point survey

The kernel's extension point survey (Setup > RAD tools > Extension point survey, `setup/radsurvey/(show)/registries`)
counts and checks the registries expmcp declares in `settings/rad.ini.append.php` (format: the kernel's
`settings/rad.ini`, doc/bc/6.0/rad-extension-surface.md "Registries declared in rad.ini"):

| Registry | Read from | Each entry must be |
| --- | --- | --- |
| `expmcp_tools` | `expMcpToolCatalog::nativeClasses()` (the tool table `expMcpToolTable::TOOLS` that `expMcpServerFactory` registers) | a class extending `expMcpToolBase` |
| `expmcp_bridge_tools` | `expMcpBridge::tools()` | a class extending `expMcpToolBase` (listed, not added) |
| `expmcp_profiles` | `[ToolProfile_<name>]` | any |
| `expmcp_profile_tools` | `[ToolProfile_<name>] Tools[]` | a tool the server registers (listed, not added) |
| `expmcp_allowlists` | `[Security] AllowedSiteAccesses[]`, `[Services] AllowedReadDomains[]`, `AllowedWriteServices[]`, `AllowedNativeFunctions[]` | any (listed, not added) |

A profile naming a tool the server does not register is shown as broken. The generated tools `exp_svc_*` are not
listed here: each is a remote service of expservices, counted by the kernel's registry of remote services.
