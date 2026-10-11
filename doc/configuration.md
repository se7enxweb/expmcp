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
./console ext:expmcp:call -s <siteaccess> --tool=exp_ini_resolve --args='{"file":"expmcp.ini","block":"Security"}'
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
| `Version` | `0.3.1` | Server version reported in the handshake |
| `SessionTtlSeconds` | `2592000` (30 days) | How long an MCP session lives. php-mcp/server expires one after an hour, and an expired session made the stdio server die on the next notification; with stdio there is one client per process, so the default never expires in practice. For the HTTP transport, where several clients sign in, use a smaller value (the library default is 3600) |
| `ListPageSize` | `1000` | Tools per `tools/list` answer. Clients that follow `nextCursor` get every tool either way; some stop after the first page, and the library default (50) is below what the profile `all` registers |

## [TransportSettings]

| Setting | Default | Meaning |
|---|---|---|
| `DefaultTransport` | `stdio` | Transport when `--transport` is not given: `stdio` or `http` |
| `Host` | `127.0.0.1` | HTTP: address to bind. Only `127.0.0.1`, `::1` and `localhost` are accepted |
| `Port` | `8080` | HTTP: port. Change it when another server already uses 8080 |
| `Path` | `/mcp` | HTTP: endpoint path |
| `EnableJsonResponse` | `true` | HTTP: `true` answers with plain JSON (simplest behind a proxy); `false` uses Server-Sent Events (needs `proxy_buffering off` in nginx) |
| `Stateless` | `false` | HTTP: `true` keeps no server-side session; every request stands alone |

`--host`, `--port` and `--path` on the command line override these.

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
`LogLevel` apply. Rotation is done by the cronjob part `mcp` and by
`ext:expmcp:log-rotate`, see [cronjobs.md](cronjobs.md).

## [ToolSettings]

| Setting | Default | Meaning |
|---|---|---|
| `DefaultLimit` | `25` | Rows a list-style tool returns when the caller gives no `limit` |
| `MaxLimit` | `200` | Upper bound for any `limit` a caller gives |

| `RenderMaxBytes` | `20000` | `exp_render`: bytes of rendered output returned at most |
| `ScanMaxFiles` | `20000` | `exp_cache_info` and `exp_system_check`: files counted or hashed per call at most; the answer says `truncated` when the limit was reached |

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
| `RedactPersonalData` | `true` | Replaces personal data (e-mail and IP addresses, user agents, names, postal addresses, phone numbers, password hashes, tokens) with `"[redacted]"` in the answers of `exp_audit`, `exp_commerce`, `exp_info_collection`, `exp_inventory` and every service tool. `false` passes it to the AI client as stored |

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
| `LegacyToolNames` | `enabled` | Registers every tool a second time under its old name (`ez_system_info` next to `exp_system_info`), described as deprecated. A call through an old name returns the same result plus a note naming the new tool, and is logged. `disabled`: only the `exp_*` names exist |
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
