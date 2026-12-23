# Upgrading expmcp

- [Upgrading from 8.2.1 to 8.2.2](#upgrading-from-821-to-822)
- [Upgrading from 8.2.0 to 8.2.1](#upgrading-from-820-to-821)
- [Upgrading from 8.1.0 to 8.2.0](#upgrading-from-810-to-820)
- [Upgrading from 8.0.0 to 8.1.0](#upgrading-from-800-to-810)
- [Upgrading from 8.0.1 to 8.0.2](#upgrading-from-801-to-802)
- [Upgrading from 8.0.0 to 8.0.1](#upgrading-from-800-to-801)
- [Upgrading from 7.1.0 to 8.0.0](#upgrading-from-710-to-800)
- [Upgrading from 7.0.1 to 7.1.0](#upgrading-from-701-to-710)
- [Upgrading from 6.3.0 to 7.0.1](#upgrading-from-630-to-701)
- [Upgrading from 6.2.0 to 6.3.0](#upgrading-from-620-to-630)
- [Upgrading from 6.1.0 to 6.2.0](#upgrading-from-610-to-620)
- [Upgrading from 6.0.0 to 6.1.0](#upgrading-from-600-to-610)
- [Upgrading from 5.1.0 to 6.0.0](#upgrading-from-510-to-600)
- [Upgrading from 5.0.2 to 5.1.0](#upgrading-from-502-to-510)
- [Upgrading from 5.0.1 to 5.0.2](#upgrading-from-501-to-502)
- [Upgrading from 5.0.0 to 5.0.1](#upgrading-from-500-to-501)
- [Upgrading from 4.0.0 to 5.0.0](#upgrading-from-400-to-500)
- [Upgrading from 3.0.0 to 4.0.0](#upgrading-from-300-to-400)
- [Upgrading from 0.3.2 to 3.0.0](#upgrading-from-032-to-300)
- [Upgrading from 0.3.1 to 0.3.2](#upgrading-from-031-to-032)
- [Upgrading from ezmcp 0.2.0 to expmcp](#upgrading-from-ezmcp-020-to-expmcp)

## Upgrading from 8.2.1 to 8.2.2

Nothing to migrate: no schema change, no cronjob, no new dependency, and the extension's code is unchanged; only
the tests changed ([changelog/8.2.2.md](changelog/8.2.2.md)).

1. Install the new files.
2. Clear the INI cache so the server reports 8.2.2: `rm -f var/cache/ini/*.php` and
   `php bin/php/ezcache.php --clear-tag=ini`.

## Upgrading from 8.2.0 to 8.2.1

Nothing to migrate: no schema change, no cronjob, no new dependency. 8.2.1 joins the 8.0.1 to 8.0.4 line of
se7enxweb/expmcp into this one ([changelog/8.2.1.md](changelog/8.2.1.md)).

1. Install the new files.
2. Clear the caches: `rm -f var/cache/ini/*.php` and `php bin/php/ezcache.php --clear-all`; the stylesheet and
   script of Setup > MCP are now packed by ezjscore, so clear the packer and template-block caches as well.

## Upgrading from 8.1.0 to 8.2.0

A security release. No schema change, no cronjob, no new dependency.

1. Install the new files (they come with the CMS).
2. Clear the caches: `rm -f var/cache/ini/*.php` and `php bin/php/ezcache.php --clear-all`.

Two changes in behaviour:

- `exp_ini_resolve` accepts a bare INI file name only (`site.ini`, `ezfind.ini`). A name with a directory or `..`
  in it is refused. A client that passed a path (`override/site.ini`) passes the bare name instead; the tool still
  resolves the file from every settings directory.
- The HTTP listener refuses a request without any token (401). Before, with `[TransportSettings] HttpToken`
  empty, such a request was admitted as a read-only legacy caller. Use a per-agent token
  ([security.md](security.md#agent-tokens)); on a single-user workstation `[TransportSettings]
  AllowAnonymousHttp=true` restores the old behaviour. stdio and the web endpoint are not affected.

## Upgrading from 8.0.0 to 8.1.0

Nothing to migrate: no schema change, no cronjob, no INI secret, no new dependency.

1. Install the new files (they come with the CMS).
2. Clear the caches: `rm -f var/cache/ini/*.php` and `php bin/php/ezcache.php --clear-all`.

The two workflow instance tools appear in the profiles `content` and `all` where the extension expworkflow is
active. A server with another profile, or without expworkflow, registers nothing new. A custom profile that should
offer them lists `exp_workflow_instance` and `exp_workflow_instance_write` itself. To let the acting user (the write account over stdio) fire
transitions, give it a policy on the module `expworkflow`, function `transition`.

## Upgrading from 8.0.1 to 8.0.2

Nothing to do beyond installing the new files (`composer update se7enxweb/expmcp`) and clearing the INI cache: only the
version and the copyright line of `ezinfo.php` and `extension.xml` change.

## Upgrading from 8.0.0 to 8.0.1

The package is `se7enxweb/expmcp` (Packagist and the Exponential package registries,
[INSTALL.md](../INSTALL.md), step 2). An installation that took 8.0.0 as a checkout of the upstream repository
switches to the package: move `extension/expmcp` aside, `composer require se7enxweb/expmcp:^8.0`, then
regenerate the autoloads and clear the caches as in [INSTALL.md](../INSTALL.md) step 6. There is no schema change.

## Upgrading from 7.1.0 to 8.0.0

**PHP 8.2 is required.** An installation on PHP 8.1 stays on 7.1.0 (see
[troubleshooting](troubleshooting.md#800-does-not-run-on-php-81)).

Steps:

1. Check `php -v` is 8.2 or newer.
2. Install the new files and run `composer install` (the lock carries `mcp/sdk` 0.10.0).
3. Regenerate the extension autoloads: `php bin/php/ezpgenerateautoloads.php -e`.
4. Clear the caches: `rm -f var/cache/ini/*.php` and `php bin/php/ezcache.php --clear-all`.

What changes:

- **Sessions end once.** The SDK binds each web session to the principal of the token that opened it. Sessions opened
  before the upgrade carry no principal, so their next request answers `404` and the client initializes again and gets
  a bound session. Sessions opened under 8.0.0 end once more after a rollback and a second upgrade. Nothing needs to
  be repaired on the server.
- **Dependencies.** `mcp/sdk` 0.10.0; `symfony/uid` 8.2.0, `php-http/discovery` 1.21.0. Code of your own that imports
  `Mcp\Exception\*` needs `Mcp\Server\Exception\*`.
- **Built-in HTTP transport.** A session id presented by another caller is answered with `404` (`Session not found
  or has expired.`) instead of `403`, as for an unknown id. A client that tells the two apart sees only `404` now.
- Tools, policies, tokens, tables and INI settings do not change.

Rollback: restore the 7.1.0 files and the previous `composer.lock`, run `composer install`, then clear the caches as
above. Clients reconnect after the `404`.

## Upgrading from 7.0.1 to 7.1.0

Nothing to do; no setting, table or dependency changes.

What changes:

- **State after a root run.** `var/mcp` and its state files are handed to the owner and group of `var/` after a run as
  root. A `var/mcp` that a root run of an older release left behind is handed back on the next root run; files already
  inside stay root-owned until they are rewritten. To fix them at once, run once, by hand:
  `chown -R <owner>:<group> var/mcp`.
- **Extension point survey.** The new `settings/rad.ini.append.php` adds three registries to the survey of the kernel.
  Clear the caches (`rm -f var/cache/ini/*.php` and `php bin/php/ezcache.php --clear-all`) so the file is read.

## Upgrading from 6.3.0 to 7.0.1

**`mcp/sdk` 0.9.** expmcp requires `mcp/sdk` `~0.9.0`; this closes advisory GHSA-f4rf-6ghj-mhr6 of 0.8.x. Nothing
changes in tools, policies, tokens, tables or INI settings.

What changes:

- **Dependencies.** `composer update mcp/sdk --with-dependencies` (or `composer install` with a lock that has it)
  also moves `phpdocumentor/reflection-docblock` to 6, `phpdocumentor/type-resolver` to 2 and `psr/http-message` to
  2.0. Code of your own that implements a PSR-7 interface needs the 2.0 signatures.
- **Web endpoint.** A session table that cannot be read is answered with `503` (retry) instead of `404`; a POST of
  only responses is answered with `202` and no body.
- **From the SDK.** Concurrent requests of one session keep their own session changes; stdio serves both protocol
  eras; a request without a session on the handshake era is refused with its id; `structuredContent` is validated
  against a declared `outputSchema` (no expmcp tool declares one).
- **Optional: a request guard.** When a request guard is loaded in front of the site, expmcp reports refused tokens
  on the web endpoint to it (budget `mcp-auth`); see
  [security.md](security.md#a-request-guard-in-front-of-the-endpoint). Without one there is nothing to do.
- **Repository.** The project moved to `github.com/cjw-network/expmcp` (GitHub redirects the old address); the Composer package is `cjw-network/expmcp` instead of `ekked/expmcp`. A checkout points its remote there with `git remote set-url origin https://github.com/cjw-network/expmcp.git`.

Steps: update the dependencies, regenerate the autoloads (`php bin/php/ezpgenerateautoloads.php -e`), clear the
caches (`rm -f var/cache/ini/*.php && php bin/php/ezcache.php --clear-all`). Rolling back to 6.3.0 is safe with its
lock (`mcp/sdk` 0.8.1); nothing in the database changes.

## Upgrading from 6.2.0 to 6.3.0

**New: the MCP endpoint inside the web stack (module view `mcp/endpoint`).** It is off by default; nothing changes
for the stdio server or the listener.

What changes:

- **New table `expmcp_session`** for the endpoint's MCP sessions. Install it per database:
  `php bin/php/console ext:expmcp:schema -s <siteaccess> --install` (first with `--dry-run` to see the statements).
- **New block `[HttpEndpoint]`** in `expmcp.ini`, shipped with `Enabled=false`. To use the endpoint, set
  `Enabled=true` and list `AllowedHosts[]` (and `AllowedOrigins[]` for browsers) in the installation's own settings
  for that siteaccess; the siteaccess must be on `[Security] AllowedSiteAccesses[]`.
- **Per-agent tokens only, and the policy `mcp/use`.** The endpoint accepts `expmcp_...` bearer tokens, never the
  shared `HttpToken`; the token's user needs `mcp/use` as everywhere. The view itself is in `PolicyOmitList[]` and
  `AnonymousAccessList[]`; a siteaccess that resets `AnonymousAccessList[]` must list `mcp/endpoint` again.
- **Cronjob.** The cronjob part `mcp` now also deletes expired endpoint sessions; run it per database
  (`php runcronjobs.php -s <siteaccess> mcp`).

Steps: copy the files, regenerate the autoloads (`php bin/php/ezpgenerateautoloads.php -e`), clear the caches
(`rm -f var/cache/ini/*.php && php bin/php/ezcache.php --clear-all`), install the table, and switch the endpoint on
where it is wanted. Rolling back to 6.2.0 is safe: the table `expmcp_session` stays unused and can be dropped.

## Upgrading from 6.1.0 to 6.2.0

**New: token management in Setup > MCP > Tokens and on the command line.** Nothing changes for tokens that exist.

What changes:

- **New policy `mcp/tokens`** with the limitation Owner (`Self`: own tokens, `Any`: every account's) and the view
  Setup > MCP > Tokens. A role with `*/*` has it, with Owner `Any`. Without the policy the tab is not shown.
- **New commands** `ext:expmcp:token_create`, `ext:expmcp:token_list`, `ext:expmcp:token_revoke` and
  `ext:expmcp:token_rotate`. They need the table `expmcp_token` that already exists since 6.0.0.
- **New block `[ReauthGroup_mcp]`** in the extension's `site.ini.append.php` (and `mcp` in `[ReauthSettings] Groups[]`):
  on kernels with "Verify it's you", issuing, rotating and revoking ask for a fresh confirmation; elsewhere the page
  asks for the user's password.
- **New audit actions** `token.create`, `token.rotate`, `token.revoke` and `token.reauth_refused`.

Steps: copy the files, regenerate the autoloads (`php bin/php/ezpgenerateautoloads.php -e`), clear the caches
(`rm -f var/cache/ini/*.php && php bin/php/ezcache.php --clear-all`) and grant `mcp/tokens` to the roles that manage
tokens, with Owner `Self` unless they must act for other accounts. Rolling back to 6.1.0 is safe: no table changes, the tokens and audit rows stay; remove `mcp/tokens` from the roles,
as 6.1.0 does not know it.

## Upgrading from 6.0.0 to 6.1.0

**Breaking: writes are recorded before they run, and are refused when that is not possible.** Every call of a
write tool now writes a `started` entry to the new table `expmcp_audit` first. `[Audit] RequireAuditStore=true`
is the shipped default, so on an installation where the table does not exist **every write tool call is
refused** until it does. Reads are not affected, and the server still starts; it logs an error and
`ext:expmcp:status` shows `audit store missing: writes are refused`.

What changes:

- **New table `expmcp_audit`** (definition in `share/db_schema.dba` and `sql/<database>/`). **Create it before
  using writes**: `php bin/php/console ext:expmcp:schema -s <siteaccess> --install` (`--dry-run` first). The
  command adds only what is missing, so an installation that has `expmcp_token` gets just this table.
- **New block `[Audit]`**: `RequireAuditStore=true`, `MaxArgumentBytes=8192`, `MaxAuthFailedPerMinute=60`,
  `RetentionDays=365`. `RequireAuditStore=false` is the conscious opt-out: writes then run unrecorded, with an
  error in the log.
- **New policy `mcp/audit`** and the view Setup > MCP > Audit; assign it to auditors through a role (a role with
  `*/*` has it).
- **New command `ext:expmcp:audit`** to list, filter and prune the entries. Nothing prunes automatically.
- **Refused sign-ins** (revoked, expired, disabled user, missing `mcp/use`, wrong shared HTTP token) are
  recorded as `auth_failed`, at most `MaxAuthFailedPerMinute` per minute.
- The AUDIT log line and the kernel event `system.mcp.<action>` stay as they were.

Steps: copy the files, run `ext:expmcp:schema --install`, clear the caches (`rm -f var/cache/ini/*.php && php
bin/php/ezcache.php --clear-all`), grant `mcp/audit` to the people who review the trail, and reconnect the
server in every MCP client. Rolling back to 6.0.0 is safe: the old release ignores the table.

## Upgrading from 5.1.0 to 6.0.0

A major release, because callers now have an identity: **per-agent tokens** tie a caller to a user, and
only such a caller may write over HTTP. The shared `[TransportSettings] HttpToken` still works but is
deprecated and read-only. Existing stdio setups without a token behave as before.

What changes:

- **New table `expmcp_token`** (definition in `share/db_schema.dba` and `sql/<database>/`). Create it with
  `php bin/php/console ext:expmcp:schema -s <siteaccess> --install` (`--dry-run` first) before the first
  token is made; a server that runs without tokens does not need it.
- **New settings**: `[TokenSettings] DefaultLifetimeDays=90`, `MaxLifetimeDays=365`, `LastUsedInterval=60`,
  and `[Security] AllowHttpWrite=false`, now an active line in the shipped INI. A value you already set in
  `settings/override` still wins.
- **New policy `mcp/use`** with the limitation `Profile`. A token works only while its user holds it
  (assign it through a role; a role with `*/*` counts). Without it every token is refused.
- **HTTP**: a bearer token that starts with `expmcp_` is verified as an agent token. The shared
  `HttpToken` keeps reading; it now never writes, and the server logs that it is deprecated. A caller that
  wrote over HTTP with the shared token loses that: create a token for the user who should write, set
  `AllowHttpWrite=true` and send `Authorization: Bearer <token>`. `--allow-write` is still refused over
  HTTP.
- **stdio**: `--token-file=<path>` (mode 600) or `EXPMCP_TOKEN` makes the server act as the token's user
  for writes and for the user-dependent reads (`exp_search`, services). Without either nothing changes:
  writes use `[Security] WriteUserLogin`, reads `[Services] ServiceUserLogin`.
- **A token sent over HTTP is checked on every call**, so revoking it, a disabled user or a removed role
  takes effect at once.

Steps: copy the files, run `ext:expmcp:schema --install`, clear the caches (`rm -f var/cache/ini/*.php && php
bin/php/ezcache.php --clear-all`), grant `mcp/use` to the users that get tokens, issue the tokens, move
clients from `HttpToken` to their tokens, then empty `HttpToken` and reconnect the server in every MCP
client. Write tools over HTTP stay closed until `AllowHttpWrite=true`.

## Upgrading from 5.0.2 to 5.1.0

A feature release ([changelog](changelog/5.1.0.md)); no settings, policies or dependencies change.
`exp_content_meta_write` `set_section` takes the optional argument `section_scope` (`subtree`,
`inherited`, `object`). Without it nothing changes. `inherited` and `object` need an Exponential
kernel that assigns sections by scope (`eZSection::SCOPE_*`); on an older kernel the tool refuses
them and `subtree` still works. Copy the files, clear the caches (`rm -f var/cache/ini/*.php && php
bin/php/ezcache.php --clear-all`) and reconnect the server in every MCP client, so it reads the new
input schema.

## Upgrading from 5.0.1 to 5.0.2

A bug fix release ([changelog](changelog/5.0.2.md)); no settings, policies or dependencies change.
The console, the self-test and the settings and tools views of an administration list only the
allowlisted siteaccesses that read the same database as that administration. A tree that serves
several installations can keep all of them on the allowlist; each installation's siteaccesses are
then run from its own administration. The command line and the cronjob part keep the full
allowlist. Copy the files, clear the caches (`rm -f var/cache/ini/*.php && php bin/php/ezcache.php
--clear-all`) and reconnect the server in every MCP client.

## Upgrading from 5.0.0 to 5.0.1

A bug fix release ([changelog](changelog/5.0.1.md)); no settings, policies or dependencies change.
Clients that read `origins` of `exp_ini_resolve`: there is now one entry per element of the merged
array, each with the file that element comes from, and `reset_in` names the file of the last
`Setting[]` reset. The `note` about placement records no longer appears; a `note` now means the
files on disk and the INI cache disagree (clear the INI cache). Copy the files, clear the
caches (`rm -f var/cache/ini/*.php && php bin/php/ezcache.php --clear-all`) and reconnect the
server in every MCP client.

## Upgrading from 4.0.0 to 5.0.0

5.0.0 adds the index consistency check (`exp_index_check`, `exp_index_write`), the import by
remote id (`exp_content_write upsert` with batches), HTML and Markdown input for rich text, and
complete class management. The Composer dependencies are unchanged. The full list is in the
[changelog](changelog/5.0.0.md).

### What is new

| | Default | What to decide |
|---|---|---|
| Policy `mcp/index` | only the Administrator role (`*/*`) | Grant it to the write account if it may reindex or remove index documents. |
| `[ToolSettings] ContentWriteMaxItems` | `50` | The largest `upsert` batch; lower it for a slow installation. |
| `[ToolSettings] IndexSolrMaxRows` / `IndexReindexMax` | `5000` / `50` | Raise only if drift batches report `truncated` or reindex lists are refused. |
| `[ToolSettings] ContentWritePruneMax` | `50` | Objects `exp_content_write` `prune` moves to the trash per call; the rest is reported as `deferred`. |
| `[ToolSettings] ContentWritePruneKeepMax` | `5000` | The longest `keep_remote_ids` list `prune` accepts; raise it for a larger feed. |
| `[FileImport] AllowedDirectories[]` / `AllowedHosts[]` | empty (file sources off) | List only the import directories and the hosts an import needs, in `settings/override/` ([security.md](security.md)). `MaxBytes`, `TimeoutSeconds` and the MIME lists have safe defaults. |
| `[RichText] MaxInputBytes` | `1048576` | The largest HTML or Markdown value `exp_content_write` converts; raise it only for very long texts. |
| `[RichText] ImageParentNodeID` / `ImageClass` | empty / `image` | Set a media node to turn images in HTML/Markdown into embedded image objects. The write account then needs `content/create` of `ImageClass` there. |

### Breaking changes

| What | 4.0.0 | 5.0.0 | What to do |
|---|---|---|---|
| `tools/list` with ezfind active | `core` 29, `all` 54 native tools | `core` 30 (`exp_index_check`), `content`/`system`/`all` also `exp_index_write`; 56 native tools | A client with a tool cap may need another profile ([profiles.md](profiles.md)). |
| `exp_class_write` `required` | `action`, `class_identifier` | `action` | Nothing; calls that send `class_identifier` work as before. |
| `exp_content_write` `update` with an attribute given as `null` | written as an empty value | left untouched; `""` clears | Send `""` to clear a value. |
| `exp_content_write` `update` with `language` | ignored | validated (must be installed), written into that language, edit right checked for it | Pass the language you mean, or leave it out for the initial language. |
| `exp_content_write` remote ids and languages | passed on | refused when longer than 100 characters, containing whitespace or control characters, or naming an unknown language | Fix the input. |
| `exp_content_write` `ezboolean` values | any text through `fromString()` (`"true"` stored as 0) | true/false, yes/no, on/off, numbers; anything else refused | Nothing for `0`/`1`. |
| Admin module | three policy functions | four: `mcp/index` added | Grant as above. |
| Schemas of `exp_content_write`, `exp_content_meta_write`, `exp_class_write`, `exp_class_list` | | additional optional properties and actions | Nothing; additive. |
| Answers of `exp_content_write` `create`/`update`/`upsert` | | may carry `files` and `images` | A client that reads answers strictly allows the new keys. |
| `upsert` of an unchanged image or file | a new version on every run | `unchanged` (compared by sha1) when given as `{"source": ...}` | Nothing. |

### Steps

1. Replace the extension directory (or pull).
2. Regenerate the autoloads: `php bin/php/ezpgenerateautoloads.php -e` (the new tool and converter
   classes are not found otherwise).
3. Clear the INI cache and the caches that depend on it
   (`rm -f var/cache/ini/*.php && php bin/php/ezcache.php --clear-all`).
4. Decide on the policy `mcp/index` (table above).
5. Check: `php bin/php/console ext:expmcp:status -s <siteaccess>` and
   `php bin/php/console ext:expmcp:selftest -s <siteaccess>` (the server reports version `5.0.0`).
6. Restart running MCP servers: reconnect the server in every MCP client.

## Upgrading from 3.0.0 to 4.0.0

4.0.0 adds the anonymized dataset export and import ([dataset.md](dataset.md)) with five new tools,
and carries the fixes of a full review of 3.0.0 (security, search, tests). The Composer
dependencies are unchanged. The full list is in the [changelog](changelog/4.0.0.md).

### What is new, and off by default

| | Default | What to decide |
|---|---|---|
| `[Dataset] AllowExport` | `false` | Switch on only where datasets are exported. |
| `[Dataset] AllowImport` | `false` | Switch on only on a fresh target installation that is to be filled. |
| Policy `mcp/dataset_export` | only the Administrator role (`*/*`) | Grant it only to whoever may take data out of the installation. |
| `exp_dataset_export` | in `[Tools] Disabled[]` | Keep it there unless an AI client really needs to export; the admin view and the CLI do not need it. |
| `[Dataset] RuleFiles[]` | empty | List the rule files the admin view and the tools may use. |

Set the `[Dataset]` block in `settings/override/expmcp.ini.append.php` (a siteaccess-level file
does not take effect for it, see [configuration.md](configuration.md#dataset)).

### Breaking changes

| What | 3.0.0 | 4.0.0 | What to do |
|---|---|---|---|
| `tools/list` in the profiles `system` and `all` | 19 / 49 native tools | 24 / 54: `exp_dataset_inspect`, `exp_dataset_import`, `exp_section_write`, `exp_state_write`, and `exp_dataset_export` (off by default) | A client with a tool cap may need another profile ([profiles.md](profiles.md)). |
| `exp_content_write` `create` with a value the datatype rejects | a generic failure message | `performed: false`, `errors: [{attribute, reason}]`, nothing created | Read `errors`. |
| `exp_class_write`, `exp_role_write`, `exp_content_write` schemas | | additional optional properties (`create`/`export`, `fields`, `serialized`, `definition`, `class_id`; `role_id`, `policy_id`; `object_id`/`node_id` on create, `format`) | Nothing; additive. |
| `exp_role_write` `add_policy` limitations | stored as given | validated against the function's limitations (unknown identifiers and values refused); `Subtree` values given as node ids are stored as path strings | Pass node ids for `Subtree` and `Node`. |
| `exp_fetch` with `execute` on `ezfind`, `ezfindrag`, `ezfindpdfdeepsearch`, `ezfindai`, `cjw_search` | executed when declared read-only | refused | Use `exp_search` or `exp_solr_query`. |
| A tool that throws | text `Tool execution failed: ...` | `isError: true` with the JSON `{"error": ...}` | A client parsing the text reads `error`. |
| `exp_search` text | passed on | plain text normalised and capped at 10 words; a trailing `?` is no wildcard; new parameter `language` | See [tools.md](tools.md#exp_search). |
| `exp_log_tail` | `var/log` | `var/log` and the started siteaccess's own `log` directory; other siteaccesses' directories not read | Nothing. |
| `exp_user_get`, `exp_template_resolve`, generated services | | login and name masked under redaction unless looked up by login; non-`.tpl` paths refused; fail-closed read/write detection of services | See the changelog. |
| Admin module | two policy functions | three: `mcp/dataset_export` added, with a **Dataset export** tab | Grant as above. |
| Cronjob part `mcp` | | also expires dataset export runs older than `KeepPackagesHours` | Nothing. |
| `exp_class_write` `add_attribute` / `create` | any registered datatype | `ezuser`, `ezinisetting`, `ezpackage`, `ezsubtreesubscription` refused; serialized fields must be lists of texts | Use the class editor for those datatypes. |
| `exp_content_write` `create` with fixed ids | | a class with a denied datatype refused; the next free id also respects the table's counter | Nothing for ordinary content. |

### Steps

1. Replace the extension directory (or pull).
2. Regenerate the autoloads: `php bin/php/ezpgenerateautoloads.php -e` (the new `expMcpDataset*`
   classes and tools are not found otherwise).
3. Clear the INI cache and the caches that depend on it
   (`rm -f var/cache/ini/*.php && php bin/php/ezcache.php --clear-all`).
4. Decide on the `[Dataset]` switches and the policy `mcp/dataset_export` (table above).
5. Check: `php bin/php/console ext:expmcp:status -s <siteaccess>` and
   `php bin/php/console ext:expmcp:selftest -s <siteaccess>` (the server reports version `4.0.0`).
6. Restart running MCP servers: reconnect the server in every MCP client; each keeps its server
   process with the old code until it restarts.

## Upgrading from 0.3.2 to 3.0.0

3.0.0 moves expmcp from `php-mcp/server` 3.3.0, which is no longer
maintained, to [`mcp/sdk`](https://github.com/modelcontextprotocol/php-sdk)
0.8.1, the official PHP SDK of the Model Context Protocol. The version number
jumps to mark the change of the library underneath; the tools are the same.
Tool names, arguments, input schemas, profiles, redaction, the write gate,
the audit lines, `isError` for error answers, `confirmation_required`
answers and `[ToolSettings] ResponseMaxBytes` are unchanged. The full list
is in the [changelog](changelog/3.0.0.md).

### Composer

The root project (or, standalone, `extension/expmcp`) needs `mcp/sdk`
instead of `php-mcp/server`:

```bash
composer remove php-mcp/server
composer require mcp/sdk:~0.8.1
```

`php-mcp/schema`, ReactPHP (`react/*`), `evenement/evenement` and
`fig/http-message-util` go away with it; `mcp/sdk` brings `symfony/uid`,
`php-http/discovery` and `psr/event-dispatcher`, and keeps
`opis/json-schema` and `phpdocumentor/reflection-docblock`. The HTTP
transport needs a PSR-7/PSR-17 implementation; `guzzlehttp/psr7` (part of
`guzzlehttp/guzzle`) is found by itself, otherwise
`composer require guzzlehttp/psr7`. Composer chooses the `symfony/uid`
release by the PHP version it runs on (8.x needs PHP 8.4); install with the
PHP the server runs on.

### Protocol versions

| | 0.3.2 | 3.0.0 |
|---|---|---|
| Negotiated through `initialize` | `2024-11-05`, `2025-03-26` | `2024-11-05`, `2025-03-26`, `2025-06-18`, `2025-11-25` |
| Unknown version asked for | answered with `2025-03-26` | answered with `2025-11-25` |
| `2026-07-28` (no handshake, version per request) | -- | served over HTTP; not over stdio |

A client that asks for `2025-03-26` still gets `2025-03-26` and works as
before. The admin console, `ext:expmcp:call` and the
self-test ask for `2025-11-25`.

### Breaking changes

| What | 0.3.2 | 3.0.0 | What to do |
|---|---|---|---|
| Composer dependency | `php-mcp/server ~3.3.0` | `mcp/sdk ~0.8.1` (+ `guzzlehttp/psr7` for HTTP) | See above. |
| `tools/call` for an unknown tool | JSON-RPC error `-32601` (method not found) | `-32602` (invalid params), as the specification has it | Nothing for clients that treat any JSON-RPC error as a failed call. |
| `tools/list` | `annotations.title` only | `title` on the tool as well (same text) | Nothing; clients from protocol `2025-06-18` on show it. |
| `[TransportSettings] EnableJsonResponse`, `Stateless` | switched SSE answers and sessions | gone: answers are plain JSON, sessions are kept per `initialize` | Remove them; a server that finds them logs a notice. A proxy needs no `proxy_buffering off` any more. |
| HTTP `GET /mcp` (event stream) | opened a Server-Sent Events stream | `405 Method Not Allowed` | Nothing for MCP clients; they fall back to POST. |
| HTTP connections | ReactPHP event loop, keep-alive, concurrent | one request at a time, `Connection: close`, bodies up to 4 MiB, the whole request within 10 s | Nothing for a local client. Put a reverse proxy in front for many clients. |
| HTTP: request without session after `initialize`, or with an expired one | 400 / 404 from php-mcp | 400 (`A valid session id is REQUIRED ...`) / 404 (`Session not found or has expired.`) | The client initializes again. |
| HTTP session lifetime | `[ServerSettings] SessionTtlSeconds` (30 days) | `[TransportSettings] HttpSessionTtlSeconds` (3600) | Raise it if HTTP clients stay idle longer than an hour and do not initialize again. |
| HTTP port in use | `Failed to start StreamableHttp listener ...` | `Cannot listen on tcp://127.0.0.1:8080: ...` | Wording only. |
| Log | SDK lifecycle lines at `info` ("Server is up and listening on STDIN", "Client connected") | the SDK's routine lines (each message in full) at `debug`; expmcp's own lines unchanged | Set `[LogSettings] LogLevel=debug` to see the protocol traffic. |
| `ext:expmcp:status --json` | `sdk.server_version`, `sdk.schema_version`; `transport.json`, `transport.stateless` | `sdk.package` (`mcp/sdk`), `sdk.server_version` (the SDK version); the other three are gone | Adjust a script that reads them. |
| Generated service tools | handlers generated into `var/cache/expmcp-<uid>/handlers-<hash>.php` | no generated code; the catalogue cache (`catalogue-<hash>.json`) stays | Old `handlers-*.php` files can be deleted. |
| Classes | `expMcpDispatcher` | `expMcpPresenter`, `expMcpReferenceHandler`, `expMcpServiceToolHandler`, `expMcpSdkLogger`, `expMcpHttpGate`; `expMcpHttpTransport` is now the listener | Regenerate the autoloads (below). Code that called `expMcpDispatcher::present()` calls `expMcpPresenter::present()`, which now returns a `CallToolResult`. |

### Steps

1. Replace the extension directory (or pull), then the Composer change above.
2. Regenerate the autoloads: `php bin/php/ezpgenerateautoloads.php -e`.
3. Clear the INI cache and the caches that depend on it
   (`rm -f var/cache/ini/*.php && php bin/php/ezcache.php --clear-all`).
4. Remove `[TransportSettings] EnableJsonResponse` and `Stateless` where an
   override sets them.
5. Check: `php bin/php/console ext:expmcp:status -s <siteaccess>` shows
   `SDK  mcp/sdk 0.8.1`, and `php bin/php/console ext:expmcp:selftest -s
   <siteaccess>` passes.
6. Reconnect the server in running MCP clients; each keeps its server process
   with the old code until it restarts.

## Upgrading from 0.3.1 to 0.3.2

0.3.2 changes no setting name and no tool argument of a read tool, but a few
defaults and tool boundaries move. The full list is in the
[changelog](changelog/0.3.2.md).

### Breaking changes

| What | 0.3.1 | 0.3.2 | What to do |
|---|---|---|---|
| Old tool names `ez_*` | registered as aliases (`[Compatibility] LegacyToolNames=enabled`) | not registered (`LegacyToolNames=disabled` by default) | If a client, script or prompt still calls `ez_*` names, set `LegacyToolNames=enabled` in `settings/override/expmcp.ini.append.php` until it is moved over; better, replace `ez_` by `exp_`. |
| Restoring and purging the trash | `exp_trash` with `action` `restore`, `purge`, `purge_all` | `exp_trash_write` (write gate); `exp_trash` only lists | Call `exp_trash_write` with the same `action`, `object_id`, `parent_node_id`, `confirm`, `confirm_objects`. `restore` now also needs `content/create` for the object's class below the target node. |
| Cancelling a content job | `exp_content_job` with `action: "cancel"` | `exp_content_job_write` (write gate); `exp_content_job` only `list` and `status` | Call `exp_content_job_write` with `action: "cancel"` and `job_id`. |
| `limit` above `[ToolSettings] MaxLimit`, or `limit: 0` | cut to the maximum, or the default | rejected by the schema (`Invalid parameters`) | Send a `limit` between 1 and `MaxLimit` (the schema states `minimum`, `maximum` and `default`) and page with `offset`. |
| Error answers | sent as a successful call with `"error"` in the JSON | sent with `isError: true`; the text is the same JSON with its hints | A client that looked for `"error"` keeps working. One that treats `isError` as a broken call should read the text: it says what was refused and why. |
| Confirmation requests of write tools | `"performed": false` and the request under `"error"` | `"performed": false`, `"confirmation_required": true` and the request under `"message"`; no `error`, `isError: false` | A client or prompt that looked for `"error"` to notice a confirmation request reads `confirmation_required` instead. |
| `Origin` header over HTTP | passed when its host was on `AllowedHosts[]`, any port | refused with 403 unless the whole origin is on `[TransportSettings] AllowedOrigins[]` (empty by default) | Nothing for MCP clients outside a browser (they send no `Origin`). A browser application that calls the server needs its origin listed, e.g. `AllowedOrigins[]=http://localhost:3000`. |
| Tools whose optional part is missing | registered, answered "not available" | not registered; `exp_system_info` names them under `not_registered` | Nothing, unless a client expects `exp_access_check`, `exp_audit`, `exp_content_job*` or `exp_service*` on an installation without the part. |
| HTTP transport | started with `--transport=http` | needs `[TransportSettings] AllowHttp=true` | See below. |
| `exp_solr_query` without `fl` | every stored field (`*`), `[ToolSettings] DefaultLimit` rows (25) | a narrow field list, 10 rows | Pass `fl: ["*"]` (or the fields you need) and `limit` where the old answer was relied on. |
| Answer text | pretty-printed JSON | compact JSON, at most `[ToolSettings] ResponseMaxBytes` (100000) bytes | Parse the JSON instead of comparing text. A cut answer says so under `response_truncated`. |

### HTTP transport

An installation that serves MCP over HTTP sets, in
`settings/override/expmcp.ini.append.php` (the token preferably in
an extension or file kept outside the repository):

```ini
[TransportSettings]
AllowHttp=true
# Host names accepted in the Host header, without port.
# The defaults are localhost, 127.0.0.1 and [::1]; a reverse proxy that
# forwards its own host name needs that name here.
AllowedHosts[]
AllowedHosts[]=localhost
AllowedHosts[]=127.0.0.1
AllowedHosts[]=[::1]
# Only for a browser application that calls the server: its origin in
# full. Empty (the default) refuses every request with an Origin header.
#AllowedOrigins[]=http://localhost:3000
HttpToken=<a long random string>
```

With `HttpToken` set, every client sends `Authorization: Bearer <token>`;
without it the server starts, logs a warning and writes one to stderr. A
request with a foreign `Host`, or with an `Origin` not on `AllowedOrigins[]`,
is answered with 403, a missing or wrong token with 401 and
`WWW-Authenticate: Bearer`. Write tools stay stdio-only. (Since 6.0.0 the shared
`HttpToken` is deprecated and read-only, and writes over HTTP are open to agent
tokens; see [security.md](security.md#writes-over-http).)

### Rights the write account may need now

The write tools check what the kernel's views check. A write account that
worked with 0.3.1 may need:

- `setup/setup` for `exp_autoload_regen`;
- `setup/administrate` for `exp_user_write` `kill_sessions`, `user/preferences`
  for `unlock` (no longer `user/setting`);
- `content/create` below the target node for `exp_trash_write` `restore`;
- `edit` on the parent node for `exp_location_write` `set_priority`;
- the language in its policies' language limitations for creating and editing.

The write account must be enabled. `exp_location_write` and `exp_user_write`
never change the locations or groups of the write account itself.

### Steps

1. Replace the extension directory (or pull) and regenerate the autoloads:
   `php bin/php/ezpgenerateautoloads.php -e` — 0.3.2 adds the classes
   `expMcpToolTable`, `expMcpDispatcher` and `expMcpHttpTransport`.
2. Clear the INI cache and the caches that depend on it
   (`php bin/php/ezcache.php --clear-all`).
3. Make the setting changes above that apply.
4. Reconnect the server in running MCP clients; each keeps its server process
   with the old code until it restarts.
5. Verify:

   ```bash
   php bin/php/console ext:expmcp:status -s <siteaccess>
   php bin/php/console ext:expmcp:selftest -s <siteaccess>
   ```

## Upgrading from ezmcp 0.2.0 to expmcp

Up to 0.2.0 the extension was called **ezmcp**. It is now **expmcp**: the
product is Exponential, and every name the extension owns says so. Nothing
changes in what the server does, but every name an installation or an AI
client has stored changes:

| What | ezmcp 0.2.0 | expmcp |
|---|---|---|
| Extension directory and name | `extension/ezmcp`, `ezmcp` | `extension/expmcp`, `expmcp` |
| Composer package | `ekked/ezmcp` | `ekked/expmcp` |
| Server name (MCP `initialize`) | `exponential-ezmcp` | `exponential-expmcp` |
| Server entry point | `extension/ezmcp/bin/php/ezmcp_server.php` | `extension/expmcp/bin/php/server.php` |
| Console commands | `ext:ezmcp:ezmcp_server`, `ext:ezmcp:status`, ... | `ext:expmcp:server`, `ext:expmcp:status`, ... |
| Settings file | `ezmcp.ini` | `expmcp.ini` |
| Server log | `var/log/ezmcp.log` | `var/log/expmcp.log` |
| Tool names | `ez_system_info`, `ez_ini_resolve`, ... | `exp_system_info`, `exp_ini_resolve`, ... |
| PHP classes | `ezmcpBootstrap`, `ezmcpServerFactory`, `ezmcp*Tool`, ... | `expMcpBootstrap`, `expMcpServerFactory`, `expMcp*Tool`, ... |
| Extension info class | `ezmcpInfo` | `expmcpInfo` |

Unchanged: the admin module `mcp` (Setup > MCP), its views and policies, the
cronjob part `mcp`, the state directory `var/mcp/` (fixed, under the installation root), the translation
contexts `extension/mcp/*`, every setting's block and name, and every tool's
arguments and results.

### What keeps working without a change

`expmcp.ini` has a block `[Compatibility]` with two switches, and the
extension ships a stand-in for the old entry point. Together they let an
installation update first and move its names over afterwards.
`LegacySettings` is enabled by default. `LegacyToolNames` was enabled by
default up to 0.3.1 and is disabled since 0.3.2: enable it while clients still
call the old tool names.

#### Old tool names: `[Compatibility] LegacyToolNames=enabled`

Every tool is registered a second time under its old name, `ez_system_info`
next to `exp_system_info`. The old name takes the same arguments and gives
the same result, with two differences:

- its description starts with `Deprecated: the old name of exp_...`, so an
  agent that reads the tool list prefers the new name;
- a call through it returns the tool's result as the first content item,
  unchanged, followed by a second text item: `Deprecated tool name:
  ez_system_info was renamed to exp_system_info. Call exp_system_info
  instead.` The server log records every such call as a warning
  (`Deprecated tool name called`).

`exp_system_info` reports the switch as `legacy_tool_names`.
`php bin/php/console ext:expmcp:call --tool=ez_...` finds the tool under its old name
as well. The tool list of the admin module and `ext:expmcp:tools` show the
current names only; a server started with the switch on registers 13 extra
names read-only, 18 with `--allow-write`.

With `LegacyToolNames=disabled` only the `exp_*` names exist, and a call
through an old name is refused like any unknown tool.

#### Old settings files: `[Compatibility] LegacySettings=enabled`

Every value an `ezmcp.ini` file sets — `settings/override/ezmcp.ini.append.php`,
`settings/siteaccess/<siteaccess>/ezmcp.ini.append.php`, or the settings of an
active extension — is applied to `expmcp.ini`, as long as `expmcp.ini` does
not set that value itself anywhere outside the extension's own defaults.
So:

- an installation that has only `ezmcp.ini` overrides keeps its allowlist,
  write account and transport settings;
- as soon as an `expmcp.ini` file sets a value, that value wins;
- the defaults of the old extension (`extension/ezmcp/settings/`) are never
  applied — nobody chose them for this installation;
- `[Security]` (allowlist, write gate, write account) is taken from
  `ezmcp.ini` only as long as the installation has no `expmcp.ini` of its own
  at all. Once one exists, `[Security]` must be set there: a half-renamed
  setup never keeps an old `AllowWrite=true` or `WriteUserLogin` that nobody
  sees in `expmcp.ini`. Until it is set, the empty allowlist refuses every
  siteaccess.

Every value taken from an `ezmcp.ini` file is reported:

- the server log, once per start: `Deprecated: setting read from ezmcp.ini;
  rename the file to expmcp.ini.append.php`, with the setting and the file;
- `php bin/php/console ext:expmcp:status -s <siteaccess>`, under "Compatibility with
  ezmcp 0.2.0";
- the dashboard (Setup > MCP), as a warning listing every setting and file.

The administration's Settings view resolves `expmcp.ini` file by file; values
taken from `ezmcp.ini` are listed above the table as a warning.

With `LegacySettings=disabled` the `ezmcp.ini` files are ignored.

#### Old entry point: `legacy/ezmcp/bin/php/ezmcp_server.php`

An AI client registered with 0.2.0 starts
`extension/ezmcp/bin/php/ezmcp_server.php`. After the rename that path no
longer exists, and the client would report the server as failed. Put the
stand-in the extension ships in its place:

```bash
mkdir -p extension/ezmcp/bin/php
cp extension/expmcp/legacy/ezmcp/bin/php/ezmcp_server.php extension/ezmcp/bin/php/
```

`extension/ezmcp` then contains nothing but that file. Do not activate it as
an extension; it has no classes, settings or module, and it does not need any.
The stand-in replaces itself with `extension/expmcp/bin/php/server.php` —
same process, same standard input and output, same arguments — so a stdio
client cannot tell the difference. It writes one line to stderr, and the
server logs `Deprecated: started through the old entry point` on every start
through it. `php bin/php/console ext:ezmcp:ezmcp_server` keeps working the same way.

### Upgrade steps

1. **Replace the directory.** The two cannot be installed side by side: both carry the
   admin classes `expMcpAdmin`, `expMcpToolCatalog` and the module `mcp`,
   and the extension autoload array keeps only one file per class.
   So move the old copy out of the way:

   ```bash
   mv extension/ezmcp var/tmp/ezmcp-0.2.0            # keep it until the upgrade is verified
   composer require se7enxweb/expmcp:^8.0           # see INSTALL.md step 2
   # standalone variant only: cd extension/expmcp && composer install --no-dev && cd -
   ```

   (or copy the vendor directory over from the old copy). The `composer install`
   in the extension directory is for a standalone installation only: where
   the root `composer.json` already requires the SDK (`mcp/sdk` since 3.0.0; as in
   Exponential 6), the dependencies live once in the root `vendor/`, and the
   extension gets no `vendor/` of its own.

2. **Activate the new name** wherever the old one was activated:
   `ActiveExtensions[]=ezmcp` or `ActiveAccessExtensions[]=ezmcp` becomes
   `...=expmcp` in `settings/override/site.ini.append.php` or
   `settings/siteaccess/<siteaccess>/site.ini.append.php`.

3. **Keep old client registrations working** (optional): put the stand-in
   entry point in place as shown above.

4. **Regenerate the autoloads and clear the caches**:

   ```bash
   php bin/php/ezpgenerateautoloads.php -e
   php bin/php/ezcache.php --clear-tag=ini --allow-root-user
   php bin/php/ezcache.php --clear-tag=template --allow-root-user
   php bin/php/ezcache.php --clear-id=template-override,translation,content --allow-root-user
   ```

   Restart PHP-FPM (and any persistent PHP application server) so web
   requests see the new classes.

5. **Verify**:

   ```bash
   php bin/php/console ext:expmcp:status -s <siteaccess>
   php bin/php/console ext:expmcp:selftest -s <siteaccess>
   ```

   The status shows which settings still come from `ezmcp.ini`. The
   self-test checks the old tool names too.

### Moving over completely

At your own pace, then:

1. Rename every `ezmcp.ini.append.php` the status lists to
   `expmcp.ini.append.php` (contents unchanged). Clear the INI cache.
2. Re-register AI clients with the new entry point: in each MCP client,
   replace the old server entry by one that starts
   `php extension/expmcp/bin/php/server.php --siteaccess=<siteaccess>`, for
   example as JSON client configuration (where it lives depends on the
   client):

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

   Replace `ez_` by `exp_` in prompts, scripts and allowlists of tool names
   (including tool permissions or allowlists the client keeps under the old
   tool names).
3. Remove the stand-in `extension/ezmcp` and the old copy in `var/tmp`.
4. Rename `var/log/ezmcp.log*` if you want to keep the old log next to the
   new one, or leave it; the log view reads `var/log/expmcp.log` only.
5. Set in `settings/override/expmcp.ini.append.php`:

   ```ini
   [Compatibility]
   LegacyToolNames=disabled
   LegacySettings=disabled
   ```

   and run the self-test once more: it then checks that no old name is
   registered and that a call through one is refused.
