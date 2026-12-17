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
| `Version` | `6.3.0` | Server version reported in the handshake |
| `SessionTtlSeconds` | `2592000` (30 days) | stdio: how long an idle MCP session lives. The SDK's default is an hour, after which every call of the session is refused ("Session not found or has expired."); with stdio there is one client per process that never initializes again, so the default never expires in practice. The HTTP transport uses `[TransportSettings] HttpSessionTtlSeconds` instead |
| `ListPageSize` | `1000` | Tools per `tools/list` answer. Clients that follow `nextCursor` get every tool either way; some stop after the first page, and the library default (50) is below what the profile `all` registers |

## [TransportSettings]

| Setting | Default | Meaning |
|---|---|---|
| `DefaultTransport` | `stdio` | Transport when `--transport` is not given: `stdio` or `http` |
| `AllowHttp` | `false` | The HTTP transport starts only when this is `true`; otherwise `--transport=http` stops with an error. The SDK's endpoint authenticates nobody by itself |
| `AllowedHosts[]` | `localhost`, `127.0.0.1`, `[::1]` | HTTP: host names (without port, IPv6 in brackets) accepted in the `Host` header. Any other host is refused with 403 (DNS rebinding). An empty list falls back to the default |
| `AllowedOrigins[]` | empty | HTTP: browser origins allowed to call the server, each in full with scheme, host and port (`http://localhost:3000`; a default port may be left out). A request with an `Origin` header not on the list is refused with 403, a CORS preflight (`OPTIONS`) as well; a listed origin gets its preflight answered without a token. Empty: every request with an `Origin` is refused. Requests without `Origin` (MCP clients outside a browser) are not affected |
| `HttpToken` | empty | **Deprecated, read-only.** HTTP: shared secret. Set, a request without a bearer token is refused with 401, and a request with this secret may use the read tools only, never a write tool. Empty: a request without any token is refused, unless `AllowAnonymousHttp=true`. Tokens that start with `expmcp_` are agent tokens and are never compared with this value. Use per-agent tokens instead ([security.md](security.md#agent-tokens)); if you must set it, put it in `settings/override` or a secrets extension, not in the extension's defaults |
| `AllowAnonymousHttp` | `false` | HTTP: `true` admits a request without any token (while `HttpToken` is empty) as a read-only legacy caller; every process on the machine can then call the read tools, so only for a single-user workstation. The server logs and prints a warning. Before 8.0.1 this was the behaviour without `HttpToken` |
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

## [HttpEndpoint]

The MCP endpoint inside the web stack (module view `mcp/endpoint`, reachable
as `/<siteaccess>/mcp/endpoint`), since 6.3.0. It needs no listener process.
Switch it on per siteaccess in the installation's own settings, not in the
extension's defaults. The siteaccess must also be on
`[Security] AllowedSiteAccesses[]`. Every request needs a per-agent token; the
shared `HttpToken` is never accepted ([security.md](security.md#the-web-endpoint)).

| Setting | Default | Meaning |
|---|---|---|
| `Enabled` | `false` | Off: the view answers 404, as it does on a siteaccess not on the allowlist |
| `AllowedHosts[]` | empty | Host names (without port) accepted in the `Host` header. Empty refuses every host, so list the public host names. Refusal: 403 |
| `AllowedOrigins[]` | empty | Browser origins (`scheme://host[:port]`) accepted. Empty refuses every request that sends an `Origin` header; programs send none |
| `SessionTtlSeconds` | `3600` | Idle lifetime of an MCP session, stored in the database and bound to its token |
| `MaxBodyBytes` | `4194304` | Largest request body; a larger one is answered with 413 |
| `Profile` | empty | Tool profile of the endpoint (`[ToolProfile_<name>]`); empty uses `[Tools] Profile` |

A global URL alias `mcp` to `mcp/endpoint` (Setup > URL translator) makes the
endpoint available as `/mcp`.

## [Security]

| Setting | Default | Meaning |
|---|---|---|
| `AllowWrite` | `false` | First of the three write-gate conditions. Must be exactly `true` |
| `AllowedSiteAccesses[]` | empty | Siteaccesses the server may run on at all, and that `exp_ini_resolve` may be asked about. Empty denies everything. Replace, do not append (see above) |
| `WriteUserLogin` | empty | Login of the account write tools act as; its roles and policies decide what a write may do |
| `AllowHttpWrite` | `false` | Second condition of the HTTP write gate (with `AllowWrite=true`). Even then only callers with a per-agent token write; a shared token or no token never does. The `--allow-write` flag is not used over HTTP. See [Writes over HTTP](security.md#writes-over-http) |
| `AllowRoleWrite` | `false` | `exp_role_write` refuses every action until this is `true`, even with the write gate open. It never changes the roles of the write account itself or of a group that account belongs to |

See [security.md](security.md) for the reasoning.

## [TokenSettings]

Per-agent tokens ([security.md](security.md#agent-tokens)). Nothing here is secret.

| Setting | Default | Meaning |
|---|---|---|
| `DefaultLifetimeDays` | `90` | Lifetime of a token created without an explicit one |
| `MaxLifetimeDays` | `365` | Longest lifetime a token may be created with; a longer request is refused |
| `LastUsedInterval` | `60` | A token's last use is written at most once per this many seconds |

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
| `IndexSolrMaxRows` | `5000` | `exp_index_check` and `exp_index_write`: Solr documents (or facet values) read at most per batch and kind; a batch with more says `truncated`, its counts are lower bounds. Commented out in the defaults |
| `IndexReindexMax` | `50` | `exp_index_write` `reindex`: objects reindexed at most in one call; a larger list is refused, a larger subtree becomes a content job where the kernel has a `reindex` job type and is refused otherwise. Commented out in the defaults |
| `ResponseMaxBytes` | `100000` | Every tool: bytes of one answer at most (`0`: no limit). Answers are compact JSON; a larger one keeps as many rows of its biggest list as fit and says so under `response_truncated` (`list`, `returned`, `of`, `hint`; for a page also `next_offset`, with the answer's own `returned` and `has_more` corrected). A net under the limits of the single tools |
| `ContentWriteMaxItems` | `50` | `exp_content_write` `upsert`: items per call at most. A larger `items` list is refused before anything is written (`max_items` in the answer); split the batch |
| `ContentWritePruneMax` | `50` | `exp_content_write` `prune`: objects moved to the trash per call at most. More candidates are reported as `deferred` and are taken by the next call (dry run and confirmation again). Commented out in the defaults |
| `ContentWritePruneKeepMax` | `5000` | `exp_content_write` `prune`: entries of `keep_remote_ids` at most; a longer list is refused (`keep_max` in the answer). Commented out in the defaults |

These keep a broad query from flooding the agent's context window.

## [FileImport]

File sources of `exp_content_write`: the value `{"source": "<path or URL>", ...}` of an `ezimage`,
`ezbinaryfile` or `ezmedia` attribute, and images in `html`/`markdown` text when
`[RichText] ImageParentNodeID` is set ([tools.md](tools.md#file-sources-files-images-and-media)).
**Off by default**: with both lists empty every source is refused. Why each rule exists:
[security.md](security.md#file-sources-ssrf).

| Setting | Default | Meaning |
|---|---|---|
| `AllowedDirectories[]` | empty | Local directories files may be read from, absolute or relative to the installation root. A path is compared after `realpath()` (links and `..` resolved), so a symlink pointing out is refused; regular files only. Directories that do not exist are ignored |
| `AllowedHosts[]` | empty | Hosts files may be downloaded from: `media.example.org` exactly, or `*.example.org` for every subdomain (not `example.org` itself). `http` and `https` only, ports 80 and 443, no user name or password in the URL. Every address the host resolves to must be public, and the connection is pinned to the checked address; at most 3 redirects, each checked like the first, never from `https` to `http` |
| `MaxBytes` | `20971520` (20 MB) | Largest file in bytes, enforced while the bytes arrive (a download stops there) and for local files before copying. Commented out in the defaults |
| `TimeoutSeconds` | `20` | Seconds one download may take. Commented out in the defaults |
| `AllowedImageMimeTypes[]` | `image/jpeg`, `image/png`, `image/gif`, `image/webp` | Types an `ezimage` attribute and a rich text image accept, sniffed from the content (`finfo`); never the file name or a `Content-Type` header. SVG is not on the list on purpose (it can carry script) |
| `AllowedFileMimeTypes[]` | `application/pdf`, `text/plain`, `text/csv`, `application/rtf`, `text/rtf`, `application/zip`, `application/epub+zip`, the Microsoft Office and OpenDocument text, spreadsheet and presentation types, and the four image types | Types an `ezbinaryfile` attribute accepts. HTML is never on the default list |
| `AllowedMediaMimeTypes[]` | `audio/mpeg`, `audio/ogg`, `audio/wav`, `audio/x-wav`, `audio/mp4`, `audio/x-m4a`, `video/mp4`, `video/webm`, `video/ogg`, `video/quicktime` | Types an `ezmedia` attribute accepts |

A list given in an override replaces the default list of that target (it is not added to it).
Temporary files go to `<VarDir>/cache/expmcp/file-import/` of the siteaccess and are removed after
every item.

## [RichText]

| Setting | Default | Meaning |
|---|---|---|
| `MaxInputBytes` | 1048576 | Largest `html`/`markdown` text `exp_content_write` converts for one attribute; a larger one is refused with an error before it is parsed |
| `ImageParentNodeID` | empty (off) | Images in `html`/`markdown` input whose source `[FileImport]` allows become image objects below this node and are embedded; the same file is stored once (remote id `expmcp-img-<sha1>`) and reused. Empty: an image that is no `ezobject://ID`/`eznode://ID` becomes a link to its URL, with a warning. The write account needs `content/create` of `ImageClass` there |
| `ImageClass` | `image` | Class of those objects: its first `ezimage` attribute takes the file and alt text, its `name` attribute (or its first `ezstring`) the alt text or the file name |

## [Tools]

Which tools a server registers. See [profiles.md](profiles.md).

| Setting | Default | Meaning |
|---|---|---|
| `Profile` | `core` | The profile, one of the `[ToolProfile_<name>]` blocks. The server's `--profile=<name>` option overrides it. An unknown name stops the server |
| `Enabled[]` | empty | Tool names or shell patterns added to any profile |
| `Disabled[]` | `exp_render`, `exp_dataset_export` | Tool names or shell patterns never registered; wins over the profile and `Enabled[]`. `exp_render` is listed until an operator decides it may run (it fills the view cache and runs template code); `exp_dataset_export` until an AI client really needs to export a dataset ([dataset.md](dataset.md)) |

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

## [Dataset]

Export, anonymization and import of a dataset: the tools `exp_dataset_export`,
`exp_dataset_inspect` and `exp_dataset_import`, the admin view `mcp/dataset` and
`bin/php/dataset_*.php`. See [dataset.md](dataset.md). **Set this block in
`settings/override/expmcp.ini.append.php`** (or the global settings of an environment extension); in
4.0.0 a siteaccess-level `expmcp.ini.append.php` does not take effect for it.

| Setting | Default | Meaning |
|---|---|---|
| `AllowExport` | `false` | Master switch of the export, for every entry point. The admin view and the tool also need the policy `mcp/dataset_export`; the tool must also be removed from `[Tools] Disabled[]`. A package with leak findings is never built by the admin view or the tool; the only override is `dataset_export.php --allow-findings` on the shell |
| `AllowImport` | `false` | Master switch of the import. The tool also needs the write gate and, for step 5, `[Security] AllowRoleWrite=true`; tool and CLI need an importing account with `*/*` |
| `RuleFiles[]` | empty | Rule files the admin view and the tools may use, as paths relative to the installation root (or absolute); named by the entry or its file name. Nothing else can be chosen there. The CLI export takes any path |
| `PackageDir` | empty: `<VarDir>/expmcp/dataset/packages` | Where packages are written, and the only place `exp_dataset_inspect`/`exp_dataset_import` read them from. Relative paths start at the installation root. The export writes deny files (`.htaccess`, `index.html`) into it and into the run directory |
| `KeepPackagesHours` | `24` | Export runs and their packages older than this are removed (on the next export, on every visit of the admin view, by the cronjob part `mcp` and `dataset_export.php`, the last two in the var directory of every siteaccess). `0` keeps them. Packages placed in `PackageDir` by hand are not touched |
| `WebSliceSeconds` | `20` | How long one request of the admin view works before it shows the progress and a Continue button |
| `ToolSliceSeconds` | `25` | How long one call of `exp_dataset_export` or `exp_dataset_import` works before it answers with a `run_id` to continue with |
| `ToolMaxObjects` | `500` | Above this many objects the import dry run of the tool recommends `bin/php/dataset_import.php` |

The rule file itself is not an `expmcp.ini` setting; its sections and keys are in
[dataset.md](dataset.md#rule-file-reference). The export's limits and anonymization defaults live
there too: `[Dataset] MaxBytes` (500M), `Seed` (empty: a per-run secret), `ShiftDates` (random),
`[Anonymize] UrlAliases`/`Wildcards` (off), `MaxImagePixels` (4 megapixels), `KeepTypes[]`,
`LeakAllow[]`, and per table `Key[]` and `MaxRows` (10000).

## [Privacy]

| Setting | Default | Meaning |
|---|---|---|
| `RedactPersonalData` | `true` | Replaces personal data with `"[redacted]"` (e-mail addresses `"[redacted email]"`, IP addresses in logs `"[redacted ip]"`) before an answer leaves the server. `false` passes it to the AI client as stored. What it covers is listed below |

What `RedactPersonalData=true` masks:

- `exp_audit`, `exp_commerce`, `exp_info_collection`, `exp_inventory` and every service tool: e-mail and IP addresses, user agents, names and postal addresses of customers, phone numbers, password hashes, session ids and tokens;
- `exp_user_get`: the e-mail of the account, and its login and name unless the account was looked up by exactly that login;
- `exp_content_get` and `exp_content_versions` (`get`): the login and e-mail of a user account attribute (`ezuser`) and the value of an `ezemail` attribute. The password hash of an account attribute is masked whatever the setting; in bridge mode the whole account value is withheld;
- `exp_solr_query`: documents of user classes are left out of every query (a filter on `meta_class_identifier_ms`, so their fields cannot be probed through `q`, `fq`, `sort` or `num_found` either; local params other than one exact KNN filter, functions and every form of score are refused, see `doc/security.md`); a document that still carries an `attr_user_account_*` field keeps only its `meta_*`/`main_node_meta_*` fields and `id`, `content_type_s`, `timestamp`, `_version_`, `score`; e-mail addresses in all other documents are masked;
- `exp_log_tail`: e-mail and IP addresses in the lines (before the `contains` filter, so it cannot probe for them);
- error messages of failed tool calls, and the stderr of the server (boot errors) as the console, the self-test and `ext:expmcp:call` show it: secrets always, e-mail and IP addresses while this setting is on (and when `expmcp.ini` cannot be read).

E-mail masking understands Unicode: addresses with letters of any script, internationalised domains (`anna@müller.de`), punycode top-level parts and a URL-encoded `%40` are masked like plain ASCII ones.

Secrets (credentials in URLs, bearer tokens, private keys, `password=`/`api_key=` values) are redacted from every answer independently of this setting.

## [RedactionSettings]

| Setting | Default | Meaning |
|---|---|---|
| `AdditionalSecretNames[]` | empty | Names that carry a secret and end in none of the built-in endings (`key`, `secret`, `password`, `token`, `credential(s)`, `authorization`, `salt`, `passphrase`, `cookie`, `dsn`, ...), for example `Pepper`. Names are compared lower-cased and without non-alphanumeric characters, as the built-in endings are. Values under such a name appear only as `[redacted: set, n chars]` or `[redacted: empty]` |

The list can only be **extended**: nothing can be exempted or switched off,
neither here nor by a tool parameter. Whoever needs a value reads the INI on
disk. Start the array with an empty `AdditionalSecretNames[]` line to reset
what an earlier layer set.

## [Audit]

The write-ahead audit table `expmcp_audit` ([security.md](security.md#audit-trail)).

| Setting | Default | Meaning |
|---|---|---|
| `RequireAuditStore` | `true` | A write whose `started` entry cannot be written (table missing, database error) is refused and not run. `false`: it runs unrecorded, with an error in the log. Create the table first: `ext:expmcp:schema --install` |
| `MaxArgumentBytes` | `8192` | Stored arguments and outcomes longer than this (bytes of JSON) are cut to `{"truncated":true,"bytes":n,"head":"..."}` |
| `MaxAuthFailedPerMinute` | `60` | At most this many refused sign-ins are recorded per minute; the rest are dropped with one warning |
| `RetentionDays` | `365` | The value `ext:expmcp:audit --prune` suggests when no `--older-than-days` is given. Nothing prunes automatically |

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
tool list a started server reported) as JSON files in `var/mcp/` (fixed, under the installation root).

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
