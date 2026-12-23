# Admin module (Setup > MCP)

The module `mcp` lets administrators inspect and try the MCP server from the
administration interface, without a terminal. It exists on every siteaccess
that activates expmcp (globally or as an access extension) and nowhere else.

Entry: **Setup > MCP** in the left menu (in admin4's grouped Setup menu under **AI**, `GroupLinks_ai[]=mcp`
in `settings/menu.ini.append.php`; the views are in the Setup navigation part, so their left menu is the kernel's
Setup menu with its width switch), or `/<admin siteaccess>/mcp/dashboard`.
Every view has tabs to the others.

| View | URL | Policy | Shows |
|---|---|---|---|
| Dashboard | `mcp/dashboard` | `mcp/dashboard` | The state of the server at a glance |
| Tools | `mcp/tools` | `mcp/dashboard` | Every tool with description and arguments |
| Console | `mcp/console` | `mcp/console` | Runs one read-only tool and shows its JSON |
| Log | `mcp/log` | `mcp/dashboard` | The end of the server log, filtered and paged |
| Audit | `mcp/audit` | `mcp/audit` | The write-ahead audit trail: every write call, refusal and refused sign-in, filtered and paged |
| Tokens | `mcp/tokens` | `mcp/tokens` | Lists, issues, rotates and revokes agent tokens |
| Settings | `mcp/settings` | `mcp/dashboard` | `expmcp.ini` as resolved per allowed siteaccess, with the file of every value |
| Self-test | `mcp/selftest` | `mcp/console` | Runs the protocol probe and keeps the result |
| Dataset export | `mcp/dataset` | `mcp/dataset_export` | Runs an anonymized dataset export from a configured rule file, shows its report, offers the package for download |

### View parameters

Every filter and preselection is a view parameter, `(name)/value` after the
view; the module never reads a query string. A form that filters (the log)
posts to its view, which redirects to the address with the view parameters,
so every filtered page can be bookmarked and shared. Actions that start a
process (running a tool in the console, the self-test, refreshing the
settings) stay a POST with the form token. An old address with a query
string, such as `/mcp/log?level=warning`, is redirected once (301) to
`/mcp/log/(level)/warning`. Every value is checked: names against the
allowlist or the list they come from, numbers as integers; an unknown value
falls back to the default.

| View | Parameter | Values |
|---|---|---|
| Tools | `(profile)` | A `[ToolProfile_<name>]`; otherwise `[Tools] Profile` |
| Console | `(tool)` | A read-only tool the console offers; otherwise `exp_system_info` |
| Console | `(siteaccess)` | An allowed siteaccess; otherwise the current one or the first allowed |
| Log | `(level)`, `(audit)`, `(search)`, `(offset)` | See [Log](#log) |
| Audit | `(phase)`, `(user)`, `(tool)`, `(transport)`, `(since)`, `(until)`, `(unfinished)`, `(offset)` | See [Audit](#audit) |
| Self-test | `(siteaccess)` | An allowed siteaccess, preselected in the form |
| Dataset export | `(run)` | A run id (16 hex digits); otherwise the newest run |
| Dataset export | `(download)` | A run id whose package is to be downloaded |

## Permissions

The module defines six policy functions:

- **`mcp/dashboard`** — every view that only reads: dashboard, tools, log,
  settings. The Setup menu entry is shown with this policy.
- **`mcp/console`** — the console and the self-test, which start the server
  as a process on the host.
- **`mcp/dataset_export`** — the dataset export view and the download of its
  packages. The tab is shown only with this policy. It is also what
  `exp_dataset_export` asks of its account. Give it only to people who may
  take data out of the installation.
- **`mcp/audit`** — the audit view. The entries show the arguments clients sent
  to write tools (redacted, but still content), so give it to auditors only.
  The tab and the left-menu link appear only with it.
- **`mcp/index`** — no view. `exp_index_write` asks it of the write account
  before it reindexes objects or removes documents from the Solr index. Give it
  to the account of a server that may repair the search index.
- **`mcp/tokens`** — the Tokens view: list, issue, rotate and revoke agent
  tokens. The tab is shown only with this policy. Its limitation **Owner**
  decides whose tokens:

  | Owner | Value | Allows |
  |---|---|---|
  | Self | 1 | Only tokens of the user's own account; the create form fixes the user login to it |
  | Any | 2 | Tokens of every account. For administrators only |

  Without the limitation the policy acts as Any.

A role with all modules (`*/*`, as the default Administrator role) has all six.
To give an editor group read access only, add a policy *Module: mcp,
Function: dashboard* to its role (Roles and policies > the role > New
policy). Give `mcp/console` only to people who may start processes on the
server.

## Dashboard

Sections:

- **Overview** — the counts that matter: tools, allowed siteaccesses, the
  state of the write gate, the last self-test.
- **Server software** — the `mcp/sdk` version and
  the autoloader they come from, the entry point, the PHP binary the module
  starts it with (`[AdminSettings] PhpBinary`).
- **Transport** — default transport, HTTP host, port and path.
- **Siteaccesses** — the siteaccesses where expmcp is active (globally or as
  an access extension) or that are on the allowlist, with both facts per
  row. Siteaccesses that are neither are left out.
- **Write gate** — the stdio gate (`AllowWrite`, `--allow-write`) and the http gate (`AllowWrite`, `AllowHttpWrite`, token callers only)
  and the write account. `--allow-write` is shown as "given per process":
  it is a property of each started server, not of the installation.
- **Log** — size, counts per level, AUDIT count and the last entries; a
  warning when the log is not writable for the web server's user.
- **Last self-test** — result, time, siteaccess and who ran it (admin, cli
  or cron).
- **Connect an MCP client** — for every allowed siteaccess the server
  command (stdio) and a ready JSON client configuration, each with a copy
  button. Where the configuration goes depends on the MCP client.
- **What to ask** — sample questions for an agent, with links to the
  console and the tool list.

Detection of per-siteaccess activation reads the line
`ActiveAccessExtensions[]=expmcp` in `settings/siteaccess/<name>/site.ini.append.php`
(honouring a reset line), so it does not have to load every siteaccess.

## Tools

Every tool with its description and argument table (name, type, required,
description), read from `expMcpToolTable`, the table the server registers
from, so it is always in step with the code. Write tools are listed and marked as gated. When the
console or the self-test has started a server for a siteaccess, the view
also shows which tools that server really registered, and when.

The **profiles** table lists every `[ToolProfile_<name>]` with how many read and
write tools it registers; choose one (`mcp/tools/(profile)/<name>`) to see, for
every native tool, whether that profile registers it and why not
(`not in profile core`, `[Tools] Disabled[]=exp_render`, or a missing part
of the installation such as `needs content jobs (expContentJob), which this
installation does not have`). The **generated
service tools** (one per expservices service) follow, grouped by domain, with
their state for the chosen profile; with `[Services] Enabled` off the view says
that none is registered. The dashboard shows the configured profile, the
number of tools it registers, the read identity of the services, and whether
personal data is redacted and role writes are allowed.

## Console

Runs one **read-only** tool on one allowed siteaccess through the real
server and shows the JSON it returned. Generated read tools are offered when
`[Services] Enabled` is on. The console starts its server with
`--profile=all`, so a read tool outside the configured profile runs there
too. That is intended: the console is a diagnostic for holders of
`mcp/console`, and the server is still read-only and limited to the
allowlisted siteaccess. It offers only what such a server registers: a tool
in `[Tools] Disabled[]` or one whose optional part is missing is not in the
list. A read tool with side effects is left out as well: `exp_render` fills
caches and carries no read-only hint, so the console does not offer it even
where the profile has it. A tool that must stay out of the console belongs in
`Disabled[]`, not merely outside the profile.

1. Pick the tool and the siteaccess. The form starts with example
   arguments, so a first run shows something.
2. Enter the arguments either in the form (one field per argument, typed by
   the schema; empty fields are left out, so the tool's default applies) or
   as a JSON object.
3. Press the run button.

The result shows the request, the decoded result (pretty printed, with a
copy button), its size, the time of the call and of the whole server run,
the server name and version, how many tools it registered, anything the
server wrote to stderr, and the command that was run. Only the first text
item of the answer is decoded as the result; further items (such as the
deprecation note of an old `ez_*` name) are shown apart as notes. An error
answer (`isError`) is shown with its hints.

A tool and a siteaccess can be preselected in the URL:

```
/mcp/console/(tool)/exp_ini_resolve/(siteaccess)/<siteaccess>
```

How it runs: the console starts `bin/php/server.php --siteaccess=<name>`
as a separate process (at `nice` priority, with `[AdminSettings] ConsoleTimeout`),
does the handshake, `tools/list` and one `tools/call` over stdio, and closes
it. It never starts the server with `--allow-write`, so write tools are not
registered in it; a write tool name posted by hand is refused before
anything starts. Running needs a POST with the form token of `ezformtoken`,
and the console acts on a POST only when ezformtoken really checks it: the
extension is in `ActiveExtensions[]`, its listener
`request/input@ezxFormToken::input` is registered in `site.ini [Event]
Listeners[]` and it is not switched off. That the class can be loaded is not
enough (the autoload map knows it also when the extension is inactive).
Otherwise the console runs nothing and says so: *The form token extension
(ezformtoken) is not active, so nothing is run.* The self-test and the
refresh button of the settings view follow the same rule.

## Log

The end of `var/log/expmcp.log` (the last `[AdminSettings] LogReadBytes`
bytes), newest first, `LogPageSize` entries per page.

The filter form posts to the view, which redirects to the address with the
filters as view parameters:

| Filter | View parameter | Values |
|---|---|---|
| Lowest level | `(level)` | `debug` (default, everything, left out of the URL), `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency` |
| AUDIT only | `(audit)/1` | Only completed writes |
| Search | `(search)` | Case-insensitive text, at most 200 characters; control characters and backslashes become spaces. A slash is allowed; a part between slashes that looks like a view parameter name, `(name)`, is not |
| Page | `(offset)` | Entry offset, a whole number |

Example: `/mcp/log/(level)/warning/(search)/Read-only`. The old form
`/mcp/log?level=warning&q=Read-only` (with `audit` and `offset`) is
redirected to it.

AUDIT lines are highlighted. A line without a timestamp belongs to the
entry before it.

## Audit

The write-ahead audit trail of the current siteaccess's database
([security.md](security.md#audit-trail)), newest first, 50 entries per page,
with the user's login next to the id where the user still exists. Without the
table the view says so and names `ext:expmcp:schema --install`.

The filter form posts to the view, which redirects to the address with the
filters as view parameters:

| Filter | View parameter | Values |
|---|---|---|
| Phase | `(phase)` | `started`, `done`, `failed`, `refused`, `auth_failed` |
| User | `(user)` | A user id |
| Tool | `(tool)` | A tool name |
| Transport | `(transport)` | `stdio` or `http`; a call without a principal is recorded as `stdio` |
| From, until | `(since)`, `(until)` | A Unix time or a date `Y-m-d` (UTC) |
| Unfinished | `(unfinished)/1` | Started writes older than 60 seconds without an outcome entry |
| Page | `(offset)` | Entry offset, a whole number |

Example: `/mcp/audit/(phase)/auth_failed/(since)/2026-11-01`. The view only
reads; pruning is `ext:expmcp:audit --prune` on the command line.

## Tokens

`mcp/tokens` manages agent tokens: a token lets an MCP client act as one user
of the installation, with that user's rights and, optionally, a narrower set
of tool profiles. Policy `mcp/tokens` (see [Permissions](#permissions)); with
Owner Self the page lists and accepts only the user's own tokens, with Any
every account's.

**List.** Name, user, prefix, tool profiles ("all allowed" when none were
chosen), created, expires, last used and status (active, expired, revoked).
The token itself is never stored in readable form and never listed again;
only its prefix identifies it.

**Issue.** The form asks for a name, the user login (fixed to the own account
with Owner Self), the lifetime in days (empty: `[TokenSettings]
DefaultLifetimeDays`; at most `MaxLifetimeDays`) and the tool profiles. With
no profile checked the token may use every tool the user's `mcp/use` policies
allow; a checked profile must be allowed by them too. The user must exist, be
enabled and hold `mcp/use`.

**Shown once.** After issuing (or rotating) the page shows the new token one
time, with a copy button. The response carries `Cache-Control: no-store`, the
token goes into that page only, never into the session, a log or the audit.
Reloading does not issue a second token: the create and rotate forms carry a
nonce that is accepted once.

**Rotate and revoke.** Both start from the list (*Rotate…*, *Revoke…*) and
lead to a confirmation step that names the token, its owner and expiry.
Revoking stops the token at once and cannot be undone. Rotating revokes the
current token and issues a successor, shown once like a new token. Both
are offered only while the token is active.

**Re-authentication.** Every change (issue, rotate, revoke) asks the acting
user to confirm who they are, in one of two modes:

| Mode | When | What the user does |
|---|---|---|
| Kernel | The kernel offers "Verify it's you", `[ReauthSettings]` is enabled, the group `[ReauthGroup_mcp]` is enabled and the user belongs to one of its user groups (or it names none) | The kernel asks before the button takes effect; the change goes through only while the confirmation is fresh |
| Password | Otherwise | The form shows a password field; the user's own password is checked on every change |

expmcp ships `[ReauthGroup_mcp]` in its `site.ini.append.php`, with rules for
the create, rotate and revoke buttons of `mcp/tokens`.

**Form token.** Changes need `ezformtoken`. Without it the page says so and
changes nothing.

**Audit.** Every action writes a record to the audit trail
([Audit](#audit)), done or refused, with the acting user and the token's
prefix, never the token:

| Action | Written when |
|---|---|
| `token.create` | A token was issued, or issuing was refused |
| `token.rotate` | A token was rotated, or rotating was refused |
| `token.revoke` | A token was revoked, or revoking was refused |
| `token.reauth_refused` | The re-authentication failed (wrong password, or no fresh confirmation); nothing was changed |

## Settings

`expmcp.ini` as the server sees it on each allowed siteaccess: every block,
every value and the file it was defined in. The values come from the
server's own `exp_ini_resolve` tool, started for that siteaccess, so they are
the merged settings of *that* siteaccess (kernel, extensions, siteaccess and
override directories), not of the siteaccess the page runs on.

A result is cached for `[AdminSettings] SettingsCacheTTL` seconds and
dropped as soon as an INI file that took part changes. The refresh button
resolves again at once.

## Self-test

Runs `tests/probe_stdio.php` for one allowed siteaccess: handshake,
the registered tools and every case of the tool contract
`tests/acceptance-cases.json`, the siteaccess alternation and the closed
write gate. Shows every check, the counts (passed, failed, skipped) and the
time, and stores the result for the dashboard. A siteaccess can be
preselected: `/mcp/selftest/(siteaccess)/<siteaccess>`; the test still runs
only on the button (a POST with the form token).
Time limit: `[AdminSettings] SelfTestTimeout`. The same test runs from the
command line (`ext:expmcp:selftest`) and from the cronjob part `mcp`.

## Dataset export

`mcp/dataset` runs the anonymized dataset export ([dataset.md](dataset.md)) for installations
without a shell and without an MCP client. It needs the policy `mcp/dataset_export` (checked by the
view itself as well as by the kernel) and `[Dataset] AllowExport=true` for every request; with the
export off it says so and shows no runs.

- **Rule file**: a select of `[Dataset] RuleFiles[]`. There is no upload and no free path.
- **Dry run** selects and counts only; **Start** builds the package. Both are POSTs with the form
  token, and nothing runs without `ezformtoken` active. There is no way to override the leak scan
  here: a package with findings is not built. Dismiss a false positive in the rule file
  (`[Anonymize] LeakAllow[]`, `LeakAllowLocation[]`, `LeakAllowEmailDomain[]`); the global override
  is `dataset_export.php --allow-findings` on the shell.
- A run advances by `[Dataset] WebSliceSeconds` per request; the page then shows the phase and the
  progress and a **Continue** button. Nothing re-posts by itself. A reload shows the run without
  advancing it (post/redirect/get to `mcp/dataset/(run)/<run_id>`).
- **Report** of the run: counts, the attributes exported in clear text (with the number of objects
  and the reason), the leak findings (masked), the cut relations, the rejected values and the
  warnings. No content value is shown; the report holds none.
- **Recent runs**: the last ten, with result, size estimate and package.
- **Download**: `mcp/dataset/(download)/<run_id>` streams the package of a finished run; each
  download is an `AUDIT dataset.export.download` line.
- **Expiry**: runs and packages older than `[Dataset] KeepPackagesHours` are removed on every visit,
  by the next export and by the cronjob part `mcp` (which covers every siteaccess's var directory).
- **Errors**: a failed run shows the exception class and a fixed text; the detail is only in the
  run's `error.log`, never on the page.

Runs live in `<VarDir>/expmcp/dataset/<run_id>/` of the siteaccess the admin runs on, packages in
`[Dataset] PackageDir`. The view uses the export engine directly; it needs no MCP SDK and starts no
process.

## Look and translations

Templates are in `design/admin/templates/mcp/`, which every administration
design falls back to (`DesignExtensions[]=expmcp`). They are built from the
administration's shared components (`components.css`: `.a4-page`, `.a4-card`,
`.a4-table`, `.a4-btn`, `.a4-tabs`, `.a4-figures`, `.a4-facts`, `.a4-notice`,
`.a4-filterbar`, `.a4-field`, `.a4-chips`, `.a4-pre`, `.a4-fold`, `.a4-empty`)
and take the `--a4-*` tokens, so they follow admin4's light and dark mode; the
classic `admin` design has the same `components.css`. What the components cannot
do is in `design/admin/stylesheets/expmcp.css` (`.a4-mcp-*`, tokens only), the
copy buttons are `design/admin/javascript/expmcp.js`; both are loaded through
`design.ini` `[StylesheetSettings] BackendCSSFileList[]` and `[JavaScriptSettings]
BackendJavaScriptList[]`, so the ezjscore packer bundles them. The templates carry
no `<style>`, no `style=""` and no inline script (CSP without `unsafe-inline`);
`tests/phpunit/unit/ExpMcpAdminDesignRulesTest.php` checks it.

Translations: `translations/ger-DE/translation.ts` and
`translations/eng-US/translation.ts` (contexts `extension/mcp`,
`extension/mcp/<view>`, `extension/mcp/tokens` for the Tokens view), enabled by `TranslationExtensions[]=expmcp`. The
module follows the interface language.

## After activating or updating

The module, its templates and its menu entry are only found after:

```bash
php bin/php/ezpgenerateautoloads.php -e
php bin/php/ezcache.php --clear-tag=ini
php bin/php/ezcache.php --clear-id=template,template-override,design_base
```

and, on a persistent PHP worker server, a restart of the workers, which
keep the classes they loaded at start.

## State

The module keeps small JSON files in `var/mcp/` (fixed, under the installation root):
`selftest-last.json`, `settings-<siteaccess>.json`, `tools-<siteaccess>.json`.
The cronjob part `mcp` and `ext:expmcp:prune` remove stale temporary files
there; the stored results are kept. Dataset export runs are kept separately,
in `<VarDir>/expmcp/dataset/`, see [Dataset export](#dataset-export).

## What is written where

The server log is written by the system user that starts the server. When
the console or self-test runs from the web server, that is the web server's
user; from a shell, it is yours. If `var/log/expmcp.log` was created by a
user the web server cannot write as, servers started from the admin run
without logging, and the dashboard says so. `ext:expmcp:log-rotate` and the
cronjob recreate the log writable for every user.
