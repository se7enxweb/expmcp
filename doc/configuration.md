# Configuration (expmcp.ini)

Every setting of `expmcp.ini`, its default and its effect. The defaults live
in `extension/expmcp/settings/expmcp.ini.append.php`; do not edit that file.

## Where to put your settings

Put your values in one of these, as `expmcp.ini.append.php`:

- `settings/override/` — global, wins over everything else;
- `settings/siteaccess/<siteaccess>/` — for one siteaccess;
- `extension/<your settings extension>/settings/` — a settings extension
  that is active and loaded after expmcp.

The kernel merges the layers in this order: kernel defaults, extension
settings (in `ActiveExtensions` order), siteaccess settings, then
`settings/override`. So **`settings/override` wins over any extension's
settings**, and a value set there cannot be changed from an extension.

To see what a siteaccess really uses and which file every value comes from:

```bash
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_ini_resolve --args='{"file":"expmcp.ini","block":"Security"}'
```

or open Setup > MCP > Settings in the administration interface.

Arrays (`AllowedSiteAccesses[]`) are appended to by every layer. Start your
list with an empty `AllowedSiteAccesses[]` line to reset it.

After changing an INI file, clear the INI cache
(`php bin/php/ezcache.php --clear-tag=ini`) and restart running MCP servers:
a server reads `expmcp.ini` once, at start.

## [ServerSettings]

| Setting | Default | Meaning |
|---|---|---|
| `Name` | `exponential-expmcp` | Server name reported in the MCP `initialize` handshake |
| `Version` | `3.0.0` | Server version reported in the handshake |
| `SessionTtlSeconds` | `2592000` (30 days) | stdio: how long an idle MCP session lives. The SDK's default is an hour, after which every call of the session is refused ("Session not found or has expired."); with stdio there is one client per process that never initializes again, so the default never expires in practice. The HTTP transport uses `[TransportSettings] HttpSessionTtlSeconds` instead |
| `ListPageSize` | `1000` | Tools per `tools/list` answer. Clients that follow `nextCursor` get every tool either way; some stop after the first page, and the library default (50) is below what the profile `all` registers |

## [TransportSettings]

| Setting | Default | Meaning |
|---|---|---|
| `DefaultTransport` | `stdio` | Transport when `--transport` is not given: `stdio` or `http` |
| `AllowHttp` | `false` | The HTTP transport starts only when this is `true`; otherwise `--transport=http` stops with an error. The SDK's endpoint authenticates nobody by itself |
| `AllowedHosts[]` | `localhost`, `127.0.0.1`, `[::1]` | HTTP: host names (without port, IPv6 in brackets) accepted in the `Host` header. Any other host is refused with 403 (DNS rebinding). An empty list falls back to the default |
| `AllowedOrigins[]` | empty | HTTP: browser origins allowed to call the server, each in full with scheme, host and port (`http://localhost:3000`; a default port may be left out). A request with an `Origin` header not on the list is refused with 403, a CORS preflight (`OPTIONS`) as well; a listed origin gets its preflight answered without a token. Empty: every request with an `Origin` is refused. Requests without `Origin` (MCP clients outside a browser) are not affected |
| `HttpToken` | empty | HTTP: shared secret. Set, every request needs `Authorization: Bearer <token>` (401 with `WWW-Authenticate: Bearer` otherwise). Empty: no token is asked for, and the server logs and prints a warning. Put it in `settings/override` or a secrets extension, not in the extension's defaults |
| `Host` | `127.0.0.1` | HTTP: address to bind. Only `127.0.0.1`, `::1` and `localhost` are accepted |
| `Port` | `8080` | HTTP: port. Change it when another server already uses 8080 |
| `Path` | `/mcp` | HTTP: endpoint path |
| `HttpSessionTtlSeconds` | `3600` | HTTP: how long an idle session lives, in seconds (at least 60). Every client that initializes leaves a session in the server's memory; an expired one is answered with 404 `Session not found or has expired.`, and the client initializes again |

`EnableJsonResponse` and `Stateless` of expmcp 0.3.x are gone: the SDK answers
in plain JSON and keeps a session per `initialize` (a client on protocol
`2026-07-28` needs none). A server that still finds them logs a notice.

`--host`, `--port` and `--path` on the command line override these. The
answer to an allowed request names the checked origin in
`Access-Control-Allow-Origin` instead of `*`. Writes are never available
over HTTP, whatever these settings say; see [security.md](security.md).

## [Security]

| Setting | Default | Meaning |
|---|---|---|
| `AllowWrite` | `false` | First of the three write-gate conditions. Must be exactly `true` |
| `AllowedSiteAccesses[]` | empty | Siteaccesses the server may run on at all, and that `exp_ini_resolve` may be asked about. Empty denies everything. Replace, do not append (see above) |
| `WriteUserLogin` | empty | Login of the account write tools act as; its roles and policies decide what a write may do |
| `AllowRoleWrite` | `false` | `exp_role_write` refuses every action until this is `true`, even with the write gate open. It never changes the roles of the write account itself or of a group that account belongs to |

See [security.md](security.md) for the reasoning.

## [LogSettings]

| Setting | Default | Meaning |
|---|---|---|
| `LogFile` | `var/log/expmcp.log` | Log file, relative to the installation root or absolute |
| `LogLevel` | `info` | Lowest level written: `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency` |
| `RotateSize` | `10485760` | Rotate once the log reaches this many bytes (10 MB). `0` disables rotation |
| `RotateKeep` | `5` | Rotated copies kept (`expmcp.log.1` ... `expmcp.log.5`) |

The log is written before `expmcp.ini` can be read during the kernel boot, so
boot messages always go to `var/log/expmcp.log`; from then on `LogFile` and
`LogLevel` apply. The logger rotates the file itself before a write once it
has reached `RotateSize`, as `eZLog` does; the cronjob part `mcp` and
`ext:expmcp:log-rotate` do the same on demand, see [cronjobs.md](cronjobs.md).

## [ToolSettings]

| Setting | Default | Meaning |
|---|---|---|
| `DefaultLimit` | `25` | Rows a list-style tool returns when the caller gives no `limit` |
| `MaxLimit` | `200` | Upper bound for any `limit` a caller gives. The input schemas carry it as `maximum` (and `DefaultLimit` as `default`), so a client that validates against the schema refuses a larger `limit` before calling; a tool that clamps a value says so with `applied_limit` and `requested_limit` |
| `RenderMaxBytes` | `20000` | `exp_render`: bytes of rendered output returned at most |
| `ScanMaxFiles` | `20000` | `exp_cache_info` and `exp_system_check`: files counted or hashed per call at most; the answer says `truncated` when the limit was reached |
| `SolrMaxResponseBytes` | `60000` | `exp_solr_query`: bytes of returned documents kept at most; the answer then says `truncated` and how many documents were left out (`omitted`). Commented out in the defaults, the value applies anyway. `0`: no cap of this tool's own, as with `ResponseMaxBytes`; the `ResponseMaxBytes` net still applies |
| `ResponseMaxBytes` | `100000` | Every tool: bytes of one answer at most (`0`: no limit). Answers are compact JSON; a larger one keeps as many rows of its biggest list as fit and says so under `response_truncated` (`list`, `returned`, `of`, `hint`; for a page also `next_offset`, with the answer's own `returned` and `has_more` corrected). A net under the limits of the single tools |

These keep a broad query from flooding the agent's context window.

## [Tools]

Which tools a server registers. See [profiles.md](profiles.md).

| Setting | Default | Meaning |
|---|---|---|
| `Profile` | `core` | The profile, one of the `[ToolProfile_<name>]` blocks. The server's `--profile=<name>` option overrides it. An unknown name stops the server |
| `Enabled[]` | empty | Tool names or shell patterns added to any profile |
| `Disabled[]` | `exp_render` | Tool names or shell patterns never registered; wins over the profile and `Enabled[]`. `exp_render` is listed until an operator decides it may run (it fills the view cache and runs template code) |

## [ToolProfile_&lt;name&gt;]

| Setting | Meaning |
|---|---|
| `Description` | Shown by `ext:expmcp:tools --profiles` and the admin tools view |
| `Tools[]` | Tool names in the profile |
| `Patterns[]` | Shell patterns (`exp_svc_node_*`, `*`) |

Shipped: `core`, `content`, `users`, `system`, `shop`, `services`, `all`.
Write tools in a profile are registered only behind the write gate:
`core` lists `exp_trash` and `exp_trash_write`, `content` additionally
`exp_content_job` and `exp_content_job_write`. A tool whose optional part
of the installation is missing (`exp_content_job*` without content jobs,
`exp_service*` without expservices, `exp_access_check`, `exp_audit`) is not
registered in any profile; `exp_system_info` names it under
`not_registered` with the reason.

## [Services]

The bridge to expservices: `exp_service`, `exp_service_write` and the generated `exp_svc_*` tools.
See [services.md](services.md).

| Setting | Default | Meaning |
|---|---|---|
| `Enabled` | `false` | Master switch of the bridge. Off: `exp_service` says so, no generated tool is registered |
| `ServiceUserLogin` | empty | The account read services, `exp_service` and `exp_search` run as. It needs `ezjscore/call`; each service checks its own access for it. Empty: the anonymous user |
| `AllowedReadDomains[]` | `*` | Domains whose read services are reachable (shell patterns) |
| `AllowedWriteServices[]` | empty | Write services that may run, as `<domain>::<method>` (patterns allowed) or tool name. Empty denies all |
| `AllowedNativeFunctions[]` | empty | Native ezjscore server functions `exp_service` may call, as `<class>::<function>` |

## [Privacy]

| Setting | Default | Meaning |
|---|---|---|
| `RedactPersonalData` | `true` | Replaces personal data with `"[redacted]"` (e-mail addresses `"[redacted email]"`, IP addresses in logs `"[redacted ip]"`) before an answer leaves the server. `false` passes it to the AI client as stored. What it covers is listed below |

What `RedactPersonalData=true` masks:

- `exp_audit`, `exp_commerce`, `exp_info_collection`, `exp_inventory` and every service tool: e-mail and IP addresses, user agents, names and postal addresses of customers, phone numbers, password hashes, session ids and tokens;
- `exp_user_get`: the e-mail of the account;
- `exp_content_get` and `exp_content_versions` (`get`): the login and e-mail of a user account attribute (`ezuser`) and the value of an `ezemail` attribute. The password hash of an account attribute is masked whatever the setting; in bridge mode the whole account value is withheld;
- `exp_solr_query`: documents of user classes are left out of every query (a filter on `meta_class_identifier_ms`, so their fields cannot be probed through `q`, `fq`, `sort` or `num_found` either; local params other than one exact KNN filter, functions and every form of score are refused, see `doc/security.md`); a document that still carries an `attr_user_account_*` field keeps only its `meta_*`/`main_node_meta_*` fields and `id`, `content_type_s`, `timestamp`, `_version_`, `score`; e-mail addresses in all other documents are masked;
- `exp_log_tail`: e-mail and IP addresses in the lines (before the `contains` filter, so it cannot probe for them).

Secrets (credentials in URLs, bearer tokens, private keys, `password=`/`api_key=` values) are redacted from every answer independently of this setting.

## [AdminSettings]

Used by the admin module (Setup > MCP), the CLI commands and the cronjob.

| Setting | Default | Meaning |
|---|---|---|
| `PhpBinary` | `auto` | PHP command line binary that starts the server. `auto` tries `PHP_BINDIR/php` (the CLI next to the PHP serving the request), the running CLI binary, `/usr/bin/php`, `/usr/local/bin/php` |
| `ConsoleTimeout` | `30` | Seconds one console or `ext:expmcp:call` run (start, handshake, call) may take |
| `SelfTestTimeout` | `120` | Seconds the self-test may take |
| `Nice` | `15` | `nice -n` priority of started processes. `0` starts them unchanged |
| `LogPageSize` | `50` | Log view: entries per page |
| `LogReadBytes` | `4194304` | Log view and `ext:expmcp:log`: bytes read from the end of the log (4 MB) |
| `SettingsCacheTTL` | `600` | Seconds a resolved `expmcp.ini` is kept for the settings view, unless an INI file involved changed |
| `PruneAge` | `3600` | Seconds after which files left in the state directory by a killed request are removed |
| `CronSelfTestSiteAccess` | empty | Siteaccess the periodic self-test runs for. Empty: the cronjob's own siteaccess when it is allowed, otherwise the first allowed one |

The admin module keeps its state (last self-test, resolved settings, the
tool list a started server reported) as JSON files in `<var dir>/mcp/`.

## [Compatibility]

Up to 0.2.0 the extension was called ezmcp. These switches keep an
installation and its AI clients working through the rename; the steps to move
over, and what each switch does in detail, are in [upgrading.md](upgrading.md).

| Setting | Default | Effect |
|---|---|---|
| `LegacyToolNames` | `disabled` | `enabled` registers every tool of 0.2.0 a second time under its old name (`ez_system_info` next to `exp_system_info`), described as deprecated. A call through an old name returns the same result plus a note naming the new tool, and is logged. Tools added since 0.2.0 (`exp_trash_write` among them) never had an old name. `disabled` (the default since 0.3.2): only the `exp_*` names exist; enable it while clients still call the old names |
| `LegacySettings` | `enabled` | Applies every value an `ezmcp.ini` file sets (`settings/override`, a siteaccess, a settings extension) where `expmcp.ini` sets nothing itself outside the extension's defaults. Reported in the server log, by `ext:expmcp:status` and on the dashboard. `disabled`: `ezmcp.ini` files are ignored |

## Other settings files the extension ships

These need no change; they are listed so you know what activating the
extension does.

| File | Effect |
|---|---|
| `module.ini.append.php` | Registers the module `mcp` (`ExtensionRepositories[]=expmcp`, `ModuleList[]=mcp`) |
| `menu.ini.append.php` | Adds "MCP" to the Setup left menu (`[Leftmenu_setup]`), shown with the policy `mcp/dashboard` |
| `design.ini.append.php` | `DesignExtensions[]=expmcp`, for `design/admin/templates/mcp/` |
| `site.ini.append.php` | `TranslationExtensions[]=expmcp`, for the module's translations |
| `cronjob.ini.append.php` | The cronjob part `mcp` (nothing is added to the default part) |

All of them only take effect on siteaccesses where expmcp is active.

## Example: a production override

`settings/override/expmcp.ini.append.php`:

```php
<?php /* #?ini charset="utf-8"?

[Security]
AllowedSiteAccesses[]
AllowedSiteAccesses[]=<admin siteaccess>
AllowWrite=false

[TransportSettings]
Port=8099

*/ ?>
```

And for a development machine that should allow writes from a local agent
(still needs `--allow-write` on the command line):

```php
<?php /* #?ini charset="utf-8"?

[Security]
AllowedSiteAccesses[]
AllowedSiteAccesses[]=<admin siteaccess>
AllowWrite=true
WriteUserLogin=<dedicated account>

*/ ?>
```
