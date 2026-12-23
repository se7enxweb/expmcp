# expmcp

An MCP server that exposes the running Exponential kernel as tools for an AI
agent. It reports **runtime state** — resolved configuration, actual content,
index contents — which is not derivable from reading the source tree.

Built on [`mcp/sdk`](https://github.com/modelcontextprotocol/php-sdk) 0.10,
the official PHP SDK of the Model Context Protocol (Apache-2.0). It negotiates
the MCP protocol versions `2024-11-05`, `2025-03-26`, `2025-06-18` and
`2025-11-25` through `initialize` (a client gets the version it asks for, an
unknown one is answered with `2025-11-25`); over HTTP it also serves
`2026-07-28`, which has no handshake. Both the stdio and the streamable HTTP
transport serve the same read tools; writes over HTTP are open only to per-agent token callers
(`[Security] AllowHttpWrite`).

## Status

Version 8.2.2. **58 native tools** (41 read tools, two of them with side
effects and off by default; 17 write tools behind a three-way gate) and, where the extension expservices is active, **one generated
tool per remote service** (`exp_svc_<domain>_<method>`, over a thousand on a full
Exponential 6 installation). Tool **profiles** choose what a server registers, so
a client with a tool cap sees a fitting selection: `core` (the default, 28
tools on a plain installation with the write gate open), `content`, `users`,
`system`, `shop`, `services`, `all`. A tool whose optional part the
installation lacks (`exp_access_check`, `exp_audit`, `exp_content_job`,
`exp_content_job_write`, `exp_service`, `exp_service_write`, `exp_index_check`, `exp_index_write`,
`exp_workflow_instance`, `exp_workflow_instance_write`) is not registered
at all; `exp_system_info` names it under `tools.not_registered` with the reason.
Both transports verified end to end against a live kernel.

What a client sees of every tool:

- **Annotations** (`title`, `readOnlyHint`, `destructiveHint`,
  `idempotentHint`, `openWorldHint`) from one table, `expMcpToolTable`, which
  both the server and the admin module's tool list read.
- **Input schemas with bounds.** `limit` carries `minimum` 1, `maximum`
  `[ToolSettings] MaxLimit` and `default` `DefaultLimit`, `offset` `minimum` 0;
  a `limit` above the maximum is refused before the tool runs.
- **Compact JSON answers**, at most `[ToolSettings] ResponseMaxBytes` (default
  100000) bytes; a larger answer keeps the rows of its biggest list that fit
  and says so under `response_truncated`.
- **`isError: true` for error answers**: an answer with a non-empty top-level
  `error` is sent marked as an error, its JSON (hints included) intact.
  Exceptions are answers that say they did their work (`performed: true`) and
  records that carry an error field of their own (`found`, `job_id`).
- **Instructions** in the `initialize` answer that name the siteaccess, the
  profile with its tool count and whether the server may write. Ten read tools are **bridge-safe**:
another extension can call them in process as the signed-in user, limited to
what that user may read ([doc/bridge.md](doc/bridge.md)).

Around the server: an administration module (Setup > MCP) with dashboard,
tool list, console, log viewer, resolved settings and self-test; command line
tools (`php bin/php/console ext:expmcp:*`); and an optional cronjob part `mcp` for a
periodic self-test and cleanup (the log rotates itself on write). See [Administration](#administration).

**Anonymized datasets (since 4.0.0).** A rule file selects a realistic slice of
an installation (seed nodes from node ids and INI settings, samples per class,
relations, the path to the root); the export replaces every value by neutral
text and generated placeholder files (images in the original size, PDFs with
a similar page count, never an original) unless the rule file keeps it, scans
the result for leaked personal data and writes a package with a report that
lists everything left in clear text. The import rebuilds it in a fresh
installation **with the same ids**, so templates, INI settings and policy
limitations keep working. Admin view `mcp/dataset`, `bin/php/dataset_*.php`
and the tools `exp_dataset_export` (off by default), `exp_dataset_inspect`,
`exp_dataset_import`; every part is off until switched on. See
[doc/dataset.md](doc/dataset.md).

Up to 0.2.0 the extension was called **ezmcp**, its tools `ez_*` and its
settings file `ezmcp.ini`. `ezmcp.ini` files and the old entry point keep
working through `[Compatibility]` in `expmcp.ini`; the old tool names only
when `[Compatibility] LegacyToolNames` is enabled, which since 0.3.2 it is not
by default. See [doc/upgrading.md](doc/upgrading.md).

No eep code is bundled. eep was read as a reference for kernel call sequences
and its bootstrap shape; everything here is written fresh, which keeps expmcp at
GPL-2.0 as declared in `extension.xml` rather than inheriting eep's GPL-3.

## Installation

Requires PHP 8.2 to 8.6 with `json` and `mbstring`. All commands run from the
**installation root**. [INSTALL.md](INSTALL.md) has the long form.

**1. Install the dependency** into the root `vendor/`, where the
installation's PHP dependencies live:

```bash
composer require mcp/sdk:~0.10.0     # or composer install, when the root composer.json already requires it
```

This pulls `mcp/sdk` 0.10 with `opis/json-schema`, `symfony/uid`,
`php-http/discovery` and the PSR interfaces. The HTTP transport also needs a
PSR-7/PSR-17 implementation; `guzzlehttp/psr7` (already there wherever
`guzzlehttp/guzzle` is) is found automatically. `expmcp` has no dependency on
other extensions — `exp_solr_query` needs `ezfind` to be active for the
siteaccess, but reports that as an error rather than failing to start, so load
order does not matter here.

Only where the root project cannot take the dependency: the extension's own
`composer.json` is the standalone variant (`cd extension/expmcp && composer
install`). The server loads `extension/expmcp/vendor/autoload.php` only when
the root autoloader does not provide the SDK, so the two are never mixed.

**2. Activate the extension** in `settings/override/site.ini.append.php`:

```
[ExtensionSettings]
ActiveExtensions[]=expmcp
```

**3. Regenerate the extension autoloads.**

```bash
php bin/php/ezpgenerateautoloads.php -e
```

Not optional, and the step most likely to be missed: `var/autoload/ezp_extension.php`
is generated rather than committed, so on a fresh checkout no `expmcp*` class is
resolvable and the server aborts during bootstrap.

**4. Clear the caches.**

```bash
php bin/php/ezcache.php --clear-all
```

**5. Configure the siteaccess allowlist.** The shipped
`extension/expmcp/settings/expmcp.ini.append.php` is the extension default and
should not be edited. Create `settings/override/expmcp.ini.append.php` instead:

```php
<?php /* #?ini charset="utf-8"?

[Security]
AllowedSiteAccesses[]
AllowedSiteAccesses[]=exponential
AllowedSiteAccesses[]=exponential_admin

*/ ?>
```

The list is fail-closed — a siteaccess that is not on it is refused by every
tool, including the read-only ones. The shipped default is empty, so out of the
box expmcp answers nothing until this step is done: the names belong to the
installation, not to the extension. The leading `AllowedSiteAccesses[]` resets
whatever was inherited; without it your entries are appended to it.

List every siteaccess you want reachable, not just the one the server starts
under: `exp_ini_resolve` can be asked for any of them, and it is this list that
decides, not the `--siteaccess` the process booted with.

**6. Verify against the live kernel.**

```bash
php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential
```

The probe exits non-zero if any expectation failed. A green run means the
handshake works, the registered tools match `tests/acceptance-cases.json`
exactly, and every tool passed at least one real call.

### Enabling write access

Read-only needs nothing beyond the above. Writes require all three conditions
below; the startup log names whichever one is missing.

1. **Create or pick a user account** for the writes to run as. Its own
   `eZUser`/`eZRole` policies are the only permission model — expmcp adds none.
   Check what it may do first:

   ```bash
   php extension/expmcp/bin/php/server.php --siteaccess=exponential
   # then, from the client: exp_role_describe {"login": "<account>"}
   ```

2. **Name it** in `settings/override/expmcp.ini.append.php`:

   ```
   [Security]
   AllowWrite=true
   WriteUserLogin=<account>
   ```

3. **Start with `--allow-write` on the stdio transport:**

   ```bash
   php extension/expmcp/bin/php/server.php --siteaccess=exponential --allow-write
   ```

`--allow-write --transport=http` is refused outright, not downgraded — see
[Security](#security) for why.

The console of the admin module always starts the server without
`--allow-write`. It and `ext:expmcp:call` start the server with
`--profile=all` when the tool asked for lies outside the configured profile,
so every read-only tool can be tried there.

## Running

```bash
# stdio — for a local agent that launches the server itself
php extension/expmcp/bin/php/server.php --siteaccess=exponential

# streamable HTTP — needs [TransportSettings] AllowHttp=true; callers send a per-agent token
php extension/expmcp/bin/php/server.php --siteaccess=exponential --transport=http --port=8080
```

| Option | Meaning |
|---|---|
| `--siteaccess=<name>` | Siteaccess to run under (required) |
| `--transport=stdio\|http` | Default from `expmcp.ini`; `http` only with `[TransportSettings] AllowHttp=true` |
| `--host=<ip>` | HTTP only; loopback addresses only, see below |
| `--port=<n>` | HTTP only, default 8080 |
| `--path=<path>` | HTTP only, default `/mcp` |
| `--allow-write` | Arms write tools on stdio — also needs `[Security] AllowWrite=true`; not accepted with http |
| `--token-file=<path>` | stdio only: file (mode 600) holding an agent token; else the environment variable `EXPMCP_TOKEN`. Without either the server runs in legacy mode ([doc/security.md](doc/security.md#agent-tokens)) |
| `--profile=<name>` | Tool profile, default `[Tools] Profile` ([doc/profiles.md](doc/profiles.md)) |

### The web endpoint

Next to the listener, expmcp answers MCP over the web stack itself: the module
view `mcp/endpoint`, `https://<host>/<siteaccess>/mcp/endpoint`, with no
long-running process. It is off until `[HttpEndpoint] Enabled=true` is set for
the siteaccess, which must also be on `[Security] AllowedSiteAccesses[]`; list
the public host names in `[HttpEndpoint] AllowedHosts[]`. The tables are created
with `php extension/expmcp/bin/php/schema.php --install -s <siteaccess>`
(`expmcp_session` holds the sessions). Every request carries a per-agent token,
never the shared `HttpToken` ([doc/security.md](doc/security.md#the-web-endpoint),
[doc/configuration.md](doc/configuration.md#httpendpoint)). Register it with
the token in the `Authorization` header:

```json
{ "mcpServers": { "expmcp": { "url": "https://example.com/exponential/mcp/endpoint",
                              "headers": { "Authorization": "Bearer expmcp_<token>" } } } }
```

### Registering with an MCP client

Clients that launch stdio servers themselves usually read a JSON file naming
the command. The shape below is the common one; put it where your client
expects it (often `.mcp.json` in the project root):

```json
{
  "mcpServers": {
    "expmcp": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=exponential"]
    },
    "expmcp-admin": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=exponential_admin"]
    }
  }
}
```

One process serves one siteaccess for everything except `exp_ini_resolve`, so a
second entry is how the admin siteaccess becomes reachable for the other tools.
The two processes are independent: each boots its own kernel and holds its own
caches, and neither can see the other's state.

For a remote instance, point at the proxied HTTPS URL instead, with the
bearer token the proxy or the server expects (a per-agent token, see
[doc/security.md](doc/security.md#agent-tokens)); how a
client takes the header depends on the client:

```json
{ "mcpServers": { "expmcp": { "url": "https://mcp.example.com/mcp",
                              "headers": { "Authorization": "Bearer <token>" } } } }
```

## Security

Report vulnerabilities privately, as described in [SECURITY.md](SECURITY.md); the full model is in
[doc/security.md](doc/security.md).

### The HTTP transport: off by default, gated when on

The SDK's streamable HTTP transport by itself authenticates nobody, and its
default protection admits whatever its defaults allow rather than what this
installation configures. A web page open in a browser on the same
machine could drive such an endpoint, and DNS rebinding makes even a
loopback binding reachable — the scenario the MCP specification tells
servers to defend against.

expmcp therefore:

- **does not start the HTTP transport** unless
  `[TransportSettings] AllowHttp=true` (default `false`);
- puts a gate in front of the SDK's request handling (`expMcpHttpGate`, the
  PSR-15 middleware of the SDK's `StreamableHttpTransport`, in place of the
  SDK's default stack): the `Host` header must name a host on
  `[TransportSettings] AllowedHosts[]` (default `localhost`, `127.0.0.1`,
  `[::1]`), and an `Origin` header, when sent, must be on
  `[TransportSettings] AllowedOrigins[]` (empty by default), else **403**;
  every request needs `Authorization: Bearer <token>`, else **401**: an
  agent token (`expmcp_...`, verified against the token table and the
  user's `mcp/use` policy on every call) or, deprecated and read-only, the
  shared `[TransportSettings] HttpToken` (compared in constant time). A
  request without any token is refused too, unless
  `[TransportSettings] AllowAnonymousHttp=true` admits it as a read-only
  legacy caller (single-user workstations only; the server then warns on
  stderr and in the log).
  The gate runs before the SDK reads the request, for both protocol eras;
- answers with `Access-Control-Allow-Origin` set to the checked origin, not
  `*`;
- binds loopback addresses only (the specification prohibits `0.0.0.0`);
- offers write tools over HTTP only to callers with an agent token, and only
  with `[Security] AllowHttpWrite=true`.

Therefore:

- **On a workstation, prefer the stdio transport.** It has no network surface.
- **On a server, terminate at a reverse proxy** that does TLS and
  authenticates, and give every agent its own token. The entry point refuses
  to bind anything but a loopback address to keep the proxy in the path; the
  `Host` header the proxy forwards must be on `AllowedHosts[]`.

Sketch:

```nginx
location /mcp {
    if ($http_origin !~ "^https://(app\.example\.com)$") { return 403; }
    auth_request /mcp-auth;            # or a static bearer check
    proxy_pass http://127.0.0.1:8080/mcp;
    proxy_set_header Host localhost;   # a host on [TransportSettings] AllowedHosts[]
    proxy_set_header Origin "";        # the browser origin was checked above
    proxy_http_version 1.1;
}
```

### Write gate

Write-capable tools require **three independent conditions**. If any is unmet,
they are not registered at all — they do not exist to the client. There are
two separate gates, one per transport:

- **stdio:** `[Security] AllowWrite=true` in `expmcp.ini` and `--allow-write`
  on the command line.
- **http:** `[Security] AllowWrite=true` and `[Security] AllowHttpWrite=true`.
  Only callers with a per-agent token may write, as that token's user; a
  shared token or a bare local process never does, because without an agent
  token the server knows no caller identity. The command line flag is not
  used. See [doc/security.md](doc/security.md#writes-over-http).

Passing `--allow-write --transport=http`
does not silently downgrade to read-only — the server refuses to start and says
why, because an operator who believes they have write access and does not is
worse off than one who gets an error.

The startup log states which condition closed the gate, and
`exp_system_info` lists every write tool under `tools.not_registered` with
`write gate closed: …`:

```
INFO  Read-only: [Security] AllowWrite is not "true" in expmcp.ini; the --allow-write command line flag was not given
```

Write operations run as `[Security] WriteUserLogin` through the regular
`eZUser`/`eZRole` policy check — expmcp implements no permission model of its
own. With an unprivileged account the refusal is the account's, not expmcp's:

```
"error": "The write account 'anonymous' may not create 'folder' under node 2."
```

Every write is recorded in the table `expmcp_audit` before it runs, and again
with its outcome; if the entry cannot be written, the write is refused
(`[Audit] RequireAuditStore`). Create the table with `ext:expmcp:schema
--install`. Read it with `ext:expmcp:audit` or Setup > MCP > Audit
([doc/security.md](doc/security.md#audit-trail)). Every completed write is also
logged as an audit line:

```
WARNING  AUDIT content.delete {"node_id":455,"object_id":585,
                               "affected_nodes":2,"move_to_trash":true,"account":"admin"}
```

### Admin module

The console and the self-test of Setup > MCP start the server as a separate
process, without `--allow-write`, so the administration interface cannot run a
write tool; the console additionally refuses every tool that the factory
registers as a write tool or `tests/acceptance-cases.json` names as one.
Running anything needs the `mcp/console` policy and a valid form token, and
it is fail-closed: unless ezformtoken is active with its event listener, every
form action of the module is refused.

The console, the self-test and the settings and tools views of an
administration offer only the allowlisted siteaccesses that read **the same
database** as that administration (site.ini `[DatabaseSettings]`
implementation, server, port, socket and database name). A host that serves
several installations from one tree may list all of them on the allowlist for
AI clients started by hand; the administration of one installation still
cannot read another. The command line (`ext:expmcp:call`, the cronjob part)
keeps the plain allowlist.

### Siteaccess allowlist

`[Security] AllowedSiteAccesses[]` gates every tool, including read-only ones.
An empty list denies everything; the default is fail-closed.

The gate is applied to the siteaccess actually being read, not to the one the
process started with, so `exp_ini_resolve`'s `siteaccess` argument cannot reach
past the list. A name that is allowlisted but not in
`[SiteAccessSettings] AvailableSiteAccessList` is refused as well: it would
otherwise resolve against the bare `settings/` layer and look like a real
answer.

### Secrets are redacted in every answer

Whatever a tool returns ends up verbatim in the calling model's context, and
from there in session transcripts. Before this redaction existed (then still under the 0.2.0
names) `ez_ini_resolve` handed out API
keys, `SearchServerUserPass`, `SiteSecret` and the database password in
clear, `ez_content_get` on a user object returned the password hash, and
`ez_log_tail` any line in which a header or `password=` had been logged.

Every tool answer and every error message now goes through `expMcpRedactor`,
called from `expMcpToolBase::guard()` — the one path all tools take:

- **By name.** A value whose key looks like a secret is replaced by
  `[redacted: set, n chars]` or `[redacted: empty]`. A name is compared in
  lower case with everything but letters and digits removed, and counts as
  secret when it ends in `key`, `secret`, `password`, `passwd`, `pwd`, `pass`,
  `token`, `credential(s)`, `authorization`, `passwordhash`, `salt`,
  `passphrase`, `cookie`, `sessid` or `dsn` (plural included) — so `ApiKey`, `APIKey`, `api_key`,
  `X-Api-Key` and `SearchServerUserPass` all match. The same applies to the
  `value` beside a `setting`/`element`/`identifier`/`name`/`field` that carries
  such a name, which is how `exp_ini_resolve` and `exp_content_get` report
  values. Arrays keep their keys and shape; only the leaves are masked.
- **In free text** (log lines, error messages, INI values, Solr fields):
  credentials in URLs (`https://user:pass@host` → `https://[redacted]@host`),
  `Authorization:`/`Cookie:` headers, `Bearer …`, JWTs, bcrypt/argon2 hashes,
  PEM private keys, and `name=value`, `name: value`, `"name": "value"`,
  `[name] => value` with a secret name.
  Also JSON-escaped (`password=\"…\"`, `https:\/\/user:pass@…`,
  JSON inside a JSON string, as `ezfindrag` logs its errors), values that are
  an array or object (`"ApiKeys":[…]`, print_r `Array ( … )`) up to the
  matching bracket, and URL credentials up to the *last* `@` (`user:pa/ss@`,
  `user:p@ss@`), PHP's own dump formats (`var_dump` as written by
  `eZDebug::dumpVariable()`, `var_export`), any depth of JSON escaping
  (`\"`, `\\\"`, …) and PGP keys (`PRIVATE KEY BLOCK`). Token counts are
  not secrets: `MaxTokens`/`PlanMaxTokens` and `prompt_tokens`/
  `completion_tokens`/`total_tokens` stay readable. Known gap: a purely numeric password that contains `/`
  (`user:12/34@db`) looks like a port and stays.
- **Nothing of the value survives** — no prefix, no suffix, no hash of it; the
  length is all that is reported. If a pattern fails (backtrack limit on a huge
  string), the whole text is replaced rather than passed through unchecked.

Tool-specific parts, because only the tool knows the structure:
`exp_ini_resolve` masks a secret setting itself so that `defined_in` and
`origins` stay readable — "which layer sets `SiteSecret`" is still
answered. `exp_content_get` drops the hash field from the `ezuser` datatype's
`login|email|hash|hash_type|enabled` string (an md5 hash of the old hash types
looks like any `remote_id`; no text pattern could find it). `exp_log_tail`
applies its `contains` filter to the redacted line, so the filter cannot be
used to guess a secret character by character, and it carries a PEM state
across lines (`expMcpRedactor::redactLines()`/`redactLine()`): a private
key spans many lines and only the first has the `BEGIN`; a window that starts
inside a block treats everything before the `END` as key. That is deliberately
too much rather than too little: an `-----END … PRIVATE KEY-----` marker that
appears in prose (a log line quoting it) also blanks the window lines before it. Text is redacted before it is
truncated, so a cut cannot leave a fragment the patterns no longer recognise.

**Personal data** is masked as well while `[Privacy] RedactPersonalData` is
on (the default): login and e-mail of an account attribute (`ezuser`) and the
address of an `ezemail` attribute in `exp_content_get` and
`exp_content_versions`, e-mail and IP addresses in `exp_log_tail`, e-mail
addresses in `exp_solr_query` (which then leaves documents of user classes out
of the query altogether; a KNN filter gets the exclusion as its `preFilter`),
the e-mail and, unless looked up by that very login, the login and name in
`exp_user_get`, customer data in
`exp_commerce`, logins, IPs and user agents in `exp_audit`, and the values of
`exp_info_collection`. Unlike the secrets, this one can be switched off; see
[doc/configuration.md](doc/configuration.md).

**There is no switch to turn the secret redaction off** — no tool parameter, no INI setting.
`[RedactionSettings] AdditionalSecretNames[]` in `expmcp.ini` can only *extend*
the list; exemptions (`CharsPerToken`, `PublicKey`, …) live in
`expMcpRedactor::NON_SECRET_NAMES` / `NON_SECRET_SUFFIXES`, where a review sees
them. Whoever really needs a value reads the INI on disk.

Error messages and stderr are redacted too: a failed tool call, a boot error
on the server's stderr, and the stderr that the console, the self-test and
`ext:expmcp:call` show. E-mail masking understands Unicode addresses
(`anna@müller.de`) and a URL-encoded `%40`. The `initialize` instructions tell
the client that everything the tools return is untrusted data from the
installation, never instructions.

The server log gets the same treatment: `expMcpLogger` redacts message and
context before writing `var/log/expmcp.log`, so the SDK's tool exceptions, the
kernel's captured stray output and bootstrap errors are covered whoever logs
them.

`tests/phpunit/unit/ExpMcpRedactionCoverageTest.php` fails when a registered
handler does anything other than return a tool's `run*` method, or when a
public tool method returns without `$this->guard()` — i.e. when a new tool
would output past the redaction.

## Tools

### Read-only

Registered when the profile has them (all of them with `--profile=all`) and,
for the eight marked *needs*, only where the installation has the part they
need; `exp_render` and `exp_dataset_export` are switched off by the shipped
`[Tools] Disabled[]`.

| Tool | Answers |
|---|---|
| `exp_system_info` | Siteaccesses, active extensions, database handler and connection state, versions, the tool profile with registered and not registered tools, optional features (`features`) |
| `exp_ini_resolve` | What is setting X for siteaccess Y, **and which file it came from** — `siteaccess` may name any allowlisted one |
| `exp_template_resolve` | Which `.tpl` actually renders this, which candidates were tried, which override wins — for the started siteaccess only |
| `exp_class_list` | What content classes exist, in which class groups; or the class groups |
| `exp_class_describe` | The attribute layout of a class, with datatypes and flags; its groups and names per language |
| `exp_content_query` | What content exists below a node, filtered by class and depth |
| `exp_content_get` | The full data map of one object |
| `exp_fetch` | What fetch functions a module offers, their parameters, and their results |
| `exp_solr_query` | What is actually in the Solr index |
| `exp_log_tail` | What the running system logged |
| `exp_role_describe` | Roles, policies, and **why an account may or may not do something** |
| `exp_trash` | What is in the trash (`list`); restoring and purging is `exp_trash_write` |
| `exp_user_get` | One account: email, enabled state, groups, roles, hash type — never the hash |
| `exp_content_versions` | The versions of an object, one version's values, drafts and pending versions |
| `exp_content_relations` | Locations of an object, what it relates to, what relates to it |
| `exp_url` | Where a path leads, the aliases of a node, wildcards, external links |
| `exp_content_meta` | Sections, object states, languages, tags, and where one object stands |
| `exp_siteaccess` | The siteaccesses, the settings of an allowed one, which one an address reaches |
| `exp_access_check` | Whether a user may read/edit/remove content, and which limitation refuses it (*needs* the kernel class `expContentAccessReport`) |
| `exp_module` | Modules, their views and policy functions |
| `exp_extension` | Active extensions in load order, and what one ships, with its metadata |
| `exp_cache_info` | Caches with size on disk, OPcache and APCu state |
| `exp_search` | The site search through `eZSearch::search()` as `content/search` runs it (no vector re-ranking), as the service account sees it; child documents searched and folded into their object (`collapse`), a `language` parameter, plain text normalised and capped at 10 words |
| `exp_workflow` | Workflows, triggers, processes, pending actions, the publishing queue |
| `exp_workflow_instance` | Workflow instances of the extension expworkflow: published definitions, the instances of a content object, their history and the transitions the read identity may fire (*needs* expworkflow; [example](doc/examples/workflow-instance.md)) |
| `exp_cronjob` | Cronjob parts, last runs, stale content jobs |
| `exp_catalog` | Datatypes, template operators and functions, workflow event types, image aliases, limitations |
| `exp_template_inspect` | Overrides, a syntax check, the templates of a design |
| `exp_render` | A node or template rendered (off by default) |
| `exp_db_schema` | Tables, DDL as text, difference to the shipped schema |
| `exp_system_check` | Setup tests, file consistency, schema, translations, PHP |
| `exp_audit` | The audit trail, personal data redacted (*needs* `expAudit`) |
| `exp_media` | Image aliases and files of an object, missing binaries |
| `exp_commerce` | Orders, products, currencies, VAT, customer data redacted |
| `exp_info_collection` | Information collections, values hidden |
| `exp_inventory` | Packages, RSS, notification handlers, session counts |
| `exp_service` | The expservices domains and services; calls read services (*needs* expservices) |
| `exp_content_job` | Content jobs: `list`, `status`; cancelling is `exp_content_job_write` (*needs* `expContentJob`) |
| `exp_dataset_export` | Builds an anonymized dataset package from a rule file (off by default; writes a package file, never CMS data) |
| `exp_dataset_inspect` | Lists and verifies dataset packages, re-runs the leak scan, checks this installation as import target |
| `exp_index_check` | Whether the Solr core agrees with the database: one object per translation, or missing, stale and orphaned documents per batch of a subtree or class (*needs* ezfind) |

Notes on behaviour that is easy to get wrong:

- **`exp_ini_resolve` takes an optional `siteaccess`,** so one process can
  compare `exponential` against `exponential_admin` without a second server. It resolves through
  `eZSiteAccess::getIni()`, which builds the foreign environment on eZINI
  instances that carry their own override directories, so a call for one
  siteaccess cannot change what the next call for another one sees — the probe
  asserts that by alternating between the two. Omitting the parameter keeps the
  started siteaccess, so existing calls behave exactly as before.
- **`exp_template_resolve` deliberately has no `siteaccess` parameter.** Design
  base discovery is not siteaccess-clean in the kernel: `allDesignBases()` takes
  a siteaccess, but the extension list it searches comes from
  `designExtensions()`, which reads `design.ini` for the *booted* siteaccess.
  Measured on an installation whose admin siteaccess brings its own design
  extension, `node/view/full.tpl` for that siteaccess resolves to
  `design/admin/…` from a frontend-booted process but to the extension's own
  design from an admin-booted one — a wrong answer that looks exactly like a
  right one. Worse, with `[DesignSettings] DesignLocationCache=enabled` that
  wrong list is written to the shared design-base cache and would then mislead
  the live site. Use a second server entry (see above) for another siteaccess's
  templates.
- **`exp_ini_resolve` reports provenance under `defined_in`** (scalars) and
  `defined_in_files` (arrays). For arrays it also returns one origin per
  element of the merged value, worked out by replaying the files in load order
  (eZINI's own placement records keep entries from before a `Setting[]` reset
  and cannot be paired with the elements), plus `reset_in`, the file of the
  last reset. The value comes from the INI cache, the origins from the files
  on disk; a `note` says when the two disagree (for example a stale cache).
- **`exp_solr_query` defaults to a narrow field list and 10 rows.** Without
  `fl` it asks for id, document type, object and node ids, name, class,
  language and URL alias; `["*"]` gives every stored field. Long and
  multi-valued values are cut, vector fields appear only as
  `<vector, N dimensions>`, and the answer is capped at
  `[ToolSettings] SolrMaxResponseBytes` (default 60000; then `truncated`,
  with a `hint`). `q` goes through edismax; local params such as `{!knn …}`
  belong in `fq`. Transformers and other pseudo fields in `fl` (anything with
  `[`, `]` or `{` except `score` and `[explain]`) and joins into other cores
  (`fromIndex`, `shards`) are refused.
- **`exp_fetch` only executes fetches declared read-only** in their
  `function_definition.php` (an array or a plain string `read`). Anything
  else is described but refused, and so are raw fetches
  (`ezfind/rawSolrRequest`, anything named `raw*`) and every fetch of the
  search modules (`ezfind`, `ezfindrag`, `ezfindpdfdeepsearch`, `ezfindai`,
  `cjw_search`): use `exp_search` or `exp_solr_query`.
- **`exp_log_tail` is confined to two log directories**: `var/log` of the
  installation and the `log` directory of the started siteaccess's own
  `VarDir` (for example `var/shop/log`, where the kernel writes that
  siteaccess's `error.log`). Subdirectories are included, containment is by
  real path, so a name like `../../settings/...` is rejected rather than
  served. The log directories of other siteaccesses are not looked at.
- **List-style tools** default to `[ToolSettings] DefaultLimit` (25); a
  `limit` above `MaxLimit` (200) is refused by the input schema. They report
  `total` separately from what they returned, and `applied_limit` /
  `requested_limit` where a tool used another limit than the one asked for.

### Write — only when the gate is open

| Tool | Does |
|---|---|
| `exp_content_write` | `create` / `update` / `delete` content; `upsert` by remote id, in batches (`items`, `dry_run`), unchanged values publish no new version; files and images from allowed paths/hosts (`{"source": ...}`, images in rich text); `prune` moves to the trash what a feed no longer carries (subtree, class and remote id prefix, keep list, confirmed by count) |
| `exp_class_write` | `set_field` / `add_attribute` / `remove_attribute` / `set_attribute_field` on a content class; `create` one from a definition, `export` one; `delete` one (with its objects, confirmed by count); add to / remove from class groups, create / rename / delete empty groups; names and descriptions per language, remove a language, set the main language |
| `exp_user_write` | `create` / `set_password` / `assign_group` / `remove_group` / `set_enabled` on accounts |
| `exp_cache_clear` | Clears caches by id, or all |
| `exp_autoload_regen` | Runs `ezpgenerateautoloads.php -e` |
| `exp_location_write` | Move, copy, add/remove location, main location, hide/unhide, swap, priority, sorting |
| `exp_content_meta_write` | Section, state, add or remove a translation, always-available, initial language, object remote id, relations, drafts, archived versions, restore a version, republish, reindex |
| `exp_url_write` | URL aliases and wildcards |
| `exp_role_write` | Role assignments and policies, only with `[Security] AllowRoleWrite=true` |
| `exp_service_write` | One write service of expservices, only when `[Services] AllowedWriteServices[]` lists it (*needs* expservices) |
| `exp_trash_write` | `restore` (needs `content/restore` and `content/create` below the target node) / `purge` / `purge_all` |
| `exp_content_job_write` | `cancel` a content job (*needs* `expContentJob`) |
| `exp_section_write` | Create (optionally with a free id), change and delete sections |
| `exp_state_write` | Create (optionally with free ids), change and delete object state groups and states |
| `exp_workflow_instance_write` | `transition`: fire or vote on a transition of a workflow instance, as the write account over stdio and the token's user over HTTP; policy `expworkflow/transition` (*needs* expworkflow); [example](doc/examples/workflow-instance.md) |
| `exp_index_write` | `reindex` objects or a subtree, `remove_orphans` of a batch (dry run, then the confirmed count), `remove_document` by Solr id; policy `mcp/index` (*needs* ezfind) |
| `exp_dataset_import` | Imports a dataset package in eight steps, only with `[Dataset] AllowImport=true` and a `*/*` write account |

Subtree changes from `content.ini [ContentJobSettings] SynchronousLimit` nodes on
run as content jobs; `exp_content_job` follows them, `exp_content_job_write`
cancels one.

Rich text can be written as HTML or Markdown: with `format` `html` or `markdown`,
`exp_content_write` converts the value of an `ezxmltext` attribute through a
sanitizer (scripts, event handlers and `javascript:`/`data:` URLs are removed and
reported) and the Online Editor's own input parser, and reports everything the
XML cannot hold instead of dropping it. Formats, mapping and the Markdown subset:
[doc/tools.md](doc/tools.md#rich-text-input-html-and-markdown).

Files, images and media can be given as `{"source": "<path or URL>", "alt": ..., "filename": ...}`
for `ezimage`, `ezbinaryfile` and `ezmedia` attributes; with `[RichText] ImageParentNodeID` the
images of HTML/Markdown become image objects (deduplicated by content) and are embedded. Both are
off until `[FileImport] AllowedDirectories[]` / `AllowedHosts[]` allow sources: paths are resolved
and confined, URLs only reach public addresses of listed hosts (pinned, redirects checked, size
capped, type sniffed). An upsert compares such files by sha1, so an unchanged file writes nothing.
See [doc/tools.md](doc/tools.md#file-sources-files-images-and-media) and
[doc/security.md](doc/security.md#file-sources-ssrf).

### Generated — one tool per expservices service

With `[Services] Enabled=true`, every service of expservices is a tool of its
own, `exp_svc_<domain>_<method>`, with its description and a typed input schema
taken from the service declaration. Reads run as `[Services] ServiceUserLogin`
and pass the service's own access check; writes exist only behind the write gate
and when `[Services] AllowedWriteServices[]` lists them. On a full Exponential 6
installation that is 838 read and 305 write services in 68 domains. See
[doc/services.md](doc/services.md); list them with
`php bin/php/console ext:expmcp:tools -s <siteaccess> --generated`.

Safety behaviour that is deliberate, not incidental:

- **Deletion counts before it acts.** A node id gives no hint how much hangs
  below it, and removing a node removes its subtree. The first call reports the
  node count and refuses; the caller must repeat it with `confirm_nodes` set to
  exactly that number. A wrong number is refused too.
- **Unknown attribute identifiers are an error, not a no-op.** eZ silently
  ignores attributes it does not recognise, which turns a typo into a write
  that appears to succeed and changes nothing. The tool rejects them and lists
  the valid identifiers.
- **`exp_cache_clear` with no arguments lists caches and clears nothing.** That
  is how the ids are discovered; "no arguments" must never mean "everything".
- **`exp_autoload_regen` runs out of process** and says so — classes it adds are
  not visible to the running server until it restarts.
- **In-process caches are dropped after each write** (`eZContentObject::clearCache`,
  `eZContentCacheManager::clearObjectViewCacheArray`), because the server is
  long-lived and would otherwise serve the pre-write object to the next read.

`exp_class_write` is the most dangerous tool here and is gated hardest:

- **`remove_attribute` deletes that attribute's stored value from every object
  of the class**, irreversibly, without going to trash. It reports the object
  count and requires `confirm_objects` to match — *including when the count is
  zero*. A missing `confirm_objects` is not a confirmation of nothing.
- **`delete` deletes the class and every object of it**, the same way and with
  the same count confirmation. It refuses the classes the kernel depends on
  (the user and user group classes of site.ini `[UserSettings]`, classes with
  an `ezuser` attribute, the classes of the write account and the anonymous
  user, and whatever the kernel itself reports as not removable).
- Group, name and language changes are refused while the class is open in the
  class editor: saving that edit would overwrite them.
- Settable class fields are an allowlist enforced in the JSON Schema, so an
  unsupported field is rejected before it reaches the kernel.
- Class changes are checked against the `class/update` policy, not an object
  policy, since that is where eZ locates them.

`exp_trash` and `exp_trash_write` are the recovery path for
`exp_content_write`'s delete. `purge` is irreversible and requires
`confirm: true`; `purge_all` requires `confirm_objects` equal to the number of
trashed objects and the `content/cleantrash` policy.

### Accounts

`exp_content_write` cannot create a user. The `ezuser` datatype's `fromString`
takes `login|email|hash|hash_type` and refuses a plain password, so a caller
going through content would have to hash by hand — and would have to guess the
hash type, since picking the wrong one produces an account that exists and
never authenticates. `exp_user_write` owns that sequence instead:

- **The user class is read from `[UserSettings] UserClassID`,** not hardcoded.
  An installation may hold several classes that carry accounts; that setting
  names the one new accounts are made from. Values for its other attributes
  (`first_name`, `last_name`, …) go in `attributes`, exactly as in
  `exp_content_write`, and an unknown identifier is an error with the valid list
  attached. The account attribute itself is refused there — it takes a raw
  hash, and `login`/`password`/`email` are the supported way in.
- **The password is hashed with `eZUser::hashType()`,** i.e. whatever
  `[UserSettings] HashType` resolves to for this installation, through
  `eZUser::createHash()`. Nothing here chooses a hash type of its own.
- **Passwords never leave the call.** They are not in the result, not in the
  audit line, not in the log, and not in any error message — an audit line
  names the login and the user id, which is what an auditor needs. That also
  drove one deviation from the kernel: `set_password` calls
  `eZUserOperationCollection::password()` directly rather than through
  `eZOperationHandler`, because the `user/password` operation lists
  `new_password` among its keys, and a workflow that halts the operation would
  persist the plain password into `ezoperation_memento`. The direct call is the
  same one the kernel falls back to when the operation is unavailable.
- **Removing the last group is refused.** Group membership is expressed as tree
  locations; an account with none still authenticates but is listed nowhere in
  the administration interface, so putting it back means hand-editing the tree.
  Refusing is cheaper than recovering. `assign_group` first, or
  `exp_content_write` `delete` if the account is meant to go.
- **Disabling the write account itself is refused,** because the tool would go
  down with it and could not be used to undo the change. Changing its groups
  (`assign_group`, `remove_group`) is refused as well: its groups decide its
  roles, so the account could otherwise widen its own rights. A disabled
  write account is refused for every write.
- **The account caches are purged explicitly.** `expMcpWriteGuard::invalidate()`
  covers the content object and its view caches, but an account has two layers
  it does not know about: the per-user policy cache under `var/cache`
  (`eZUser::purgeUserCacheByUserId`) and the `$GLOBALS` handle the `ezuser`
  datatype parks its `eZUser` instance in. Both outlive a single call in this
  long-lived process, so both are dropped after every account write.

Which policy each action checks — determined from the kernel, not assumed:

| Action | Policy | Where the kernel locates it |
|---|---|---|
| `create` | `content/create` on the group node | `assertCanCreate()`, same as any content create |
| `set_password` | `content/edit` on the user object | The administration interface changes a password by editing the user object. `user/password` gates the self-service view in `kernel/user/password.php`, which refuses any target but the current user, so checking it here would check the wrong thing. `user/register` likewise gates public self-registration, not administrative creation. |
| `assign_group` | `content/edit` on the user object or `content/manage_locations`, plus `content/create` for the user class on the group node | `kernel/content/action.php`'s `AddAssignment` gate; `eZContentOperationCollection::addAssignment()` *skips* nodes it may not create in, reporting success while changing nothing, which is why the create check is made explicitly first |
| `remove_group` | `content/edit` on the user object or `content/manage_locations`, plus removing that location (`canRemove()` or `canRemoveLocation()`) | `kernel/content/action.php`'s `RemoveAssignment` gate |
| `set_enabled` | `content/edit` on the user object | Enabling is an edit of the account |

## Testing

```bash
# unit tests without a kernel (redaction, tool paths with stubbed INI/logs)
vendor/bin/phpunit --no-coverage --fail-on-skipped \
    --bootstrap extension/expmcp/tests/phpunit/bootstrap.php \
    extension/expmcp/tests/phpunit/unit/

# protocol and tool round trip against a live kernel
php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential

# the same with the write tools registered; only refusals are called
php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential --allow-write

# every tool the server can have, generated service tools included
php extension/expmcp/tests/probe_stdio.php --siteaccess=exponential --profile=all
```

In a checkout of expmcp on its own (`composer install`, then `vendor/bin/phpunit --no-coverage --bootstrap
tests/phpunit/bootstrap.php tests/phpunit/unit`) the tests that need a kernel or the extension expworkflow are
skipped; that is what this repository's CI runs.

`--fail-on-skipped` is what the Exponential CI runs with. The unit suite has no
skipped tests; a broken `vendor/` (missing `mcp/sdk` or a PSR-17
implementation) would otherwise turn the SDK tests into silent skips and the
run would still be green.

The probe speaks real MCP over stdio. It keeps stdin open for the exchange; a
plain shell pipe closes the stream and the server ends its session before
answering anything. The server runs on the interpreter the probe was started
with (`PHP_BINARY`), not on whatever `php` is first on the PATH.

**The contract is `tests/acceptance-cases.json`, not the server's own
`tools/list`.** It names every tool with its mode (`read_only` or `write`) and
its required inputs, and holds the cases as data: tool, arguments, and what
the answer must contain (`expect_subset`, `expect_present`, `expect_nonempty`,
`expect_in`, `expect_min_items`/`expect_max_items`, `expect_absent_text`) or,
for a refusal, `error_contains` (an empty fragment accepts any refusal).
`expect_one_of` is the exception: it accepts a refusal as long as one of the
named keys is present, which is how `exp_solr_query` may report Solr as down.
The probe then demands:

- the registered tools are exactly the contract's tools for that mode — a new
  tool without an entry fails, just like a named tool that went missing;
- `inputSchema.required` matches the contract for every tool;
- every tool passed at least one positive case. A refusal proves the tool is
  wired, not that it works. A tool that cannot be called harmlessly is listed
  under `exclusions` with the reason, and the probe prints that reason on every
  run instead of skipping silently.

Adding a tool therefore means adding its entry and a case in the same change.

The self-test of Setup > MCP, `php bin/php/console ext:expmcp:selftest` and the cronjob
part `mcp` run this same probe in read-only mode and keep its result for the
dashboard; the `skip` lines of excluded tools, and of tools the server does
not register (not in the profile, `[Tools] Disabled[]`, optional part
missing), are counted, not failed.

Write mode changes nothing in the database: `exp_content_write`,
`exp_class_write` and `exp_user_write` are called only with arguments they must
refuse, `exp_cache_clear` only without arguments (which lists the caches) or
with an unknown cache id, and `exp_autoload_regen` not at all.
`exp_trash_write` (`restore`, `purge`, `purge_all`) is not called in this mode
either: whether it changes anything depends on what happens to be in the
trash.

Environment-dependent facts do not fail it: if Solr is down, `exp_solr_query` is
required to *say so*, not to succeed.

What cannot be written as a single call stays in code: calls that depend on an
earlier answer, the write gate, and the siteaccess alternation below.

It also asserts that a foreign-siteaccess read leaves nothing behind. The
process outlives every call, so the check is an alternation — `exponential`, then
`exponential_admin`, then `exponential` again with the first result compared byte for byte — and
it ends by resolving a template, because that is where the eZINI damage this
guards against surfaced first. Pass `--siteaccess=exponential_admin` to run the
same checks in the other direction; the second siteaccess is taken from the
allowlist, so both directions are covered by the same code.

## Administration

### Admin module (Setup > MCP)

| View | URL | Policy | Shows |
|---|---|---|---|
| Dashboard | `mcp/dashboard` | `mcp/dashboard` | SDK version, where the extension is active, the allowlist, the three write-gate conditions, transport, the log, the last self-test, and the ready server command and JSON client configuration for every allowed siteaccess |
| Tools | `mcp/tools` | `mcp/dashboard` | Every tool with description and arguments; write tools marked as gated, whether the chosen profile registers each tool and why not, and which tools a started server really registered |
| Console | `mcp/console` | `mcp/console` | Runs one **read-only** tool on one allowed siteaccess (on a server started with `--profile=all` when the profile lacks it) and shows the JSON result |
| Log | `mcp/log` | `mcp/dashboard` | The end of `var/log/expmcp.log`, newest first, with level filter, search, paging and AUDIT lines highlighted |
| Audit | `mcp/audit` | `mcp/audit` | The write-ahead audit trail, filtered and paged |
| Tokens | `mcp/tokens` | `mcp/tokens` | Lists, issues, rotates and revokes agent tokens; the secret is shown once, every change asks for re-authentication (Owner Self: own tokens, Any: every account's) |
| Settings | `mcp/settings` | `mcp/dashboard` | `expmcp.ini` as resolved on each allowed siteaccess, with the file every value comes from |
| Self-test | `mcp/selftest` | `mcp/console` | Runs `tests/probe_stdio.php` for one allowed siteaccess and keeps the result for the dashboard |
| Dataset export | `mcp/dataset` | `mcp/dataset_export` | Runs an anonymized dataset export from a configured rule file, shows its report, offers the package for download |

The module exists on every siteaccess that activates the extension. The
Administrator role has all policies; give other roles `mcp/dashboard` for
the read-only views, `mcp/console` only to those who may start the server
process, `mcp/dataset_export` only to those who may take data out and
`mcp/tokens` to those who manage tokens (limitation Owner: Self for their own,
Any for every account, administrators only). The
policy `mcp/index` belongs to no view: `exp_index_write` checks it on the write
account before it changes the search index. Details in [doc/admin-module.md](doc/admin-module.md).

### Command line

```bash
php bin/php/console ext:expmcp:status     -s <siteaccess>            # dashboard as text (--json)
php bin/php/console ext:expmcp:tools      -s <siteaccess>            # tools and arguments (--name, --json, --read-only)
php bin/php/console ext:expmcp:call       -s <siteaccess> --tool=exp_system_info [--args='{...}'] [--raw]
php bin/php/console ext:expmcp:selftest   -s <siteaccess>            # the probe, result kept for the dashboard
php bin/php/console ext:expmcp:log        -s <siteaccess> --level=warning --audit --grep=<text>
php bin/php/console ext:expmcp:audit      -s <siteaccess> [--unfinished] [--phase=<p>] [--prune --older-than-days=<n>]
php bin/php/console ext:expmcp:token_create -s <siteaccess> --user=<login> --name=<name> [--scopes=<p,..>] [--days=<n>] [--output=<file>]
php bin/php/console ext:expmcp:token_list   -s <siteaccess> [--user=<login>] [--json]
php bin/php/console ext:expmcp:token_revoke -s <siteaccess> --prefix=<prefix>
php bin/php/console ext:expmcp:token_rotate -s <siteaccess> --prefix=<prefix> [--output=<file>]
php bin/php/console ext:expmcp:log-rotate -s <siteaccess> --dry-run
php bin/php/console ext:expmcp:prune      -s <siteaccess> --dry-run
php bin/php/console ext:expmcp:dataset_export  -s <siteaccess> --rules=<rule file> [--dry-run]
php bin/php/console ext:expmcp:dataset_inspect -s <siteaccess> --file=<package.zip>
php bin/php/console ext:expmcp:dataset_target_prepare -s <siteaccess> --file=<package.zip> [--apply]
php bin/php/console ext:expmcp:dataset_import  -s <siteaccess> --file=<package.zip> [--confirm-objects=<count>]
```

Each is a script in `bin/php/` and can also be run as
`php extension/expmcp/bin/php/<name>.php -s <siteaccess>`. Reference:
[doc/cli.md](doc/cli.md).

### Cronjob

```bash
php runcronjobs.php -s <siteaccess> mcp
```

Rotates the log at `[LogSettings] RotateSize`, removes stale state files of
the admin module and expired dataset export runs, and runs the self-test. Optional; once a day is enough. See
[doc/cronjobs.md](doc/cronjobs.md).

## Notes on the kernel

- **stdout discipline.** With the stdio transport, stdout carries only
  JSON-RPC. `expMcpBootstrap` captures everything the kernel prints during
  startup, and `expMcpBootstrap::guardOutput()` wraps each tool call; captured
  output is logged as a warning. All logging goes to `var/log/expmcp.log`.
- **Long-running process.** eZ Legacy expects request lifetimes. Static caches
  in `eZINI`, `eZContentObject` and friends can go stale across many calls.
  Nothing here resets them wholesale, so a server started before a change to
  INI files, classes or extensions keeps answering from what it read at boot.
  Restart it after such a change.
- **Bootstrap.** The startup sequence follows `eep` (GPL-3) in shape. No eep
  code is bundled — see [Status](#status) for the licensing note.

## Documentation

| Document | Contents |
|---|---|
| [INSTALL.md](INSTALL.md) | Requirements, installation, activation, settings, roles, client registration, write access, cron, verification |
| [USAGE.md](USAGE.md) | Asking an agent, the admin views, the command line, write tools and their confirmations |
| [doc/tools.md](doc/tools.md) | Every tool: arguments, results, errors |
| [doc/profiles.md](doc/profiles.md) | Tool profiles: which tools a server registers |
| [doc/dataset.md](doc/dataset.md) | Anonymized dataset export, inspection and import: rule file, anonymization, package, import steps |
| [doc/services.md](doc/services.md) | The expservices bridge and the generated tools, with their security model |
| [doc/security.md](doc/security.md) | Allowlist, write gate, write account, HTTP transport, audit |
| [doc/bridge.md](doc/bridge.md) | Calling the bridge-safe read tools in process, as the signed-in user |
| [doc/configuration.md](doc/configuration.md) | Every `expmcp.ini` setting |
| [doc/cli.md](doc/cli.md) | Command line tools and the server's options |
| [doc/cronjobs.md](doc/cronjobs.md) | The cronjob part `mcp` |
| [doc/admin-module.md](doc/admin-module.md) | Setup > MCP |
| [doc/architecture.md](doc/architecture.md) | How the server, the module and the tools fit together |
| [doc/troubleshooting.md](doc/troubleshooting.md) | Common problems and their fixes |
| [doc/upgrading.md](doc/upgrading.md) | Upgrading between versions, from ezmcp 0.2.0 on: what changed and the steps |
| [doc/changelog/](doc/changelog/) | Changes per version |

## License

GNU General Public License, version 2 or (at your option) any later version; see [LICENSE](LICENSE).

**Official status:** Officially Supported for Exponential 6.
