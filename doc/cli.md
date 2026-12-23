# Command line

All commands run from the installation root. Each one is a script in
`extension/expmcp/bin/php/`. On an Exponential 6 installation with the
console script `bin/php/console`, they are also reachable as
`php bin/php/console ext:expmcp:<name>`:

```bash
php bin/php/console list | grep mcp
```

```
  cron:mcp                                   Rotate var/log/expmcp.log once it reaches [LogSettings] RotateSize, keeping RotateKeep copies; ...
ext:expmcp  — extension/expmcp/bin
  ext:expmcp:dataset_export          Export an anonymized dataset as a ZIP package (rule file; --dry-run only counts)
  ext:expmcp:dataset_import          Import a dataset package into this installation (dry run first, then --confirm-objects and --confirm-package)
  ext:expmcp:dataset_inspect         Inspect a dataset package (manifest, checksums, counts, report summary, leak re-scan, preflight)
  ext:expmcp:dataset_target_prepare  Set the languages of an empty target to those of a dataset package (dry run; --apply writes)
  ext:expmcp:audit         Show the MCP write audit (filters, --unfinished, --json) or prune it (--prune --older-than-days=<n>)
  ext:expmcp:call          Run one MCP tool on a siteaccess through the real stdio server and print the JSON result
  ext:expmcp:log           Show the end of the MCP server log, filtered by --level, --audit, --grep or --regex
  ext:expmcp:log-rotate    Rotate the MCP server log at [LogSettings] RotateSize (--force rotates now, --dry-run shows)
  ext:expmcp:prune         Remove stale self-test and state files of the MCP admin module (--dry-run shows them)
  ext:expmcp:selftest      Run the MCP self-test (protocol probe) for a siteaccess and record the result for the dashboard
  ext:expmcp:server        Start the MCP server for one siteaccess (stdio for a local AI client, or HTTP); see --help
  ext:expmcp:status        Show the MCP server status: SDK, siteaccesses, allowlist, write gate, transport, log, last self-test
  ext:expmcp:tools         List the MCP tools with their arguments (--name=<tool> for one, --schema or --json for the input schemas)
```

The console prints a banner line (`▶  running ext:expmcp:status  →  extension/expmcp/bin/php/status.php`)
before the script's own output.

The two forms are equivalent:

```bash
php bin/php/console ext:expmcp:status -s <siteaccess>
php extension/expmcp/bin/php/status.php -s <siteaccess>
```

Common rules:

- **`-s <siteaccess>` (or `--siteaccess=<siteaccess>`) matters.** The
  commands read `expmcp.ini` as that siteaccess resolves it, and `call`,
  `selftest` and the cronjob start the server for it. Use a siteaccess where
  expmcp is active and that is on the allowlist.
- `php bin/php/console help ext:expmcp:<name>` or `--help` shows every option.
- These are ordinary kernel CLI scripts: run as **root** they stop and ask
  for `--allow-root-user` (`-r`). Prefer running them as the user that owns
  the installation (the web server's user), so files they create in `var/`
  stay writable for the web server.
- Exit code 0 means PASS, 1 means FAIL; the last line says which. The four
  dataset scripts have their own codes, listed with each.
- **Long options take a value only in the `=` form** (`--rules=demo.ini`,
  not `--rules demo.ini`): the kernel's option parser does not read the
  next argument for a long option and stops with "requires an argument".

The MCP server itself (`bin/php/server.php`) is not a kernel CLI script and
does not use `-s`; see [Starting the server](#starting-the-server).

## ext:expmcp:status

The dashboard as text: SDK, where the extension is active, the allowlist,
the write gate, transport, log and the last self-test, and the ready
server command for each allowed siteaccess (`--json` also carries the JSON
client configuration).

```bash
php bin/php/console ext:expmcp:status -s <siteaccess>
php bin/php/console ext:expmcp:status -s <siteaccess> --json
```

```
MCP server (exponential-expmcp 8.2.0), siteaccess exponential_admin

Server software
  SDK                    mcp/sdk 0.10.0
  Autoloader             vendor/autoload.php
  Entry point            extension/expmcp/bin/php/server.php
  PHP binary             /usr/bin/php
  Tools                  37 read-only, 12 write (gated)
  Generated tools        0 read, 0 write ([Services] Enabled is off; none registered)
  Profile                core (ini), 28 tools

Transport
  Default                stdio
  HTTP                   127.0.0.1:8080/mcp, plain JSON, with sessions

Compatibility with ezmcp 0.2.0
  Old tool names ez_*    not registered
  From ezmcp.ini         nothing

Siteaccesses
  exponential            active everywhere, allowed
  exponential_admin      active everywhere, allowed
  Allowlist              exponential, exponential_admin

Write gate (all three must hold)
  1 AllowWrite=true      not met (AllowWrite=false)
  2 --allow-write        given per process
  3 stdio transport      met
  Write account          none

Log
  File                   var/log/expmcp.log, 638.6 KB
  Entries                6732 info, 19 warnings, 39 errors, 0 AUDIT

Last self-test
  Result                 PASSED, 84 ok, 0 failed, 16 skipped, 3.1 s
  When                   2026-10-12 12:49:17, siteaccess exponential, cli

Connect an MCP client
  expmcp-exponential: php /path/to/exponential/extension/expmcp/bin/php/server.php --siteaccess=exponential
  expmcp-exponential_admin: php /path/to/exponential/extension/expmcp/bin/php/server.php --siteaccess=exponential_admin

PASS the server can run for siteaccess exponential_admin
```

(Example output, shortened to two siteaccesses. "Tools" counts every native
tool the code has, "Profile" what the configured profile registers here with
the write gate counted as open; see [profiles.md](profiles.md).)

Exit code 1 when the SDK is not installed or no siteaccess is allowed.

## ext:expmcp:schema

Creates the tables of expmcp (`expmcp_token`) in the database of one siteaccess. It is repeatable: tables that exist
are left alone.

```bash
php bin/php/console ext:expmcp:schema -s <siteaccess> --check
php bin/php/console ext:expmcp:schema -s <siteaccess> --install --dry-run
php bin/php/console ext:expmcp:schema -s <siteaccess> --install
```

| Option | Effect |
|---|---|
| `-s <siteaccess>` | Required. The command prints the siteaccess and the database it works on, and states that no other siteaccess was looked at. |
| `--check` | Only reports missing tables (the default). Exit code 1 when one is missing. |
| `--install` | Creates the missing tables. |
| `--dry-run` | With `--install`: prints the statements and changes nothing. |
| `--write-files` | Rewrites `share/db_schema.dba` and `sql/<engine>/schema.sql` from the schema class. Needs no `-s` and does not connect to any database. |

Run it once per installation database; every siteaccess that shares the database shares the tables.

## Token commands

Four commands manage the access tokens of one siteaccess's database, the same tokens as Setup > MCP > Tokens. They
need the tables of `ext:expmcp:schema`. Each one requires `-s <siteaccess>`, prints `Siteaccess <name>, database <db>`
first and ends with `PASS` (exit code 0) or `FAIL` (exit code 1). Shell access is the authority: there is no
re-authentication, and the audit records transport `cli`, actor 0 and the operating system user.

```bash
php bin/php/console ext:expmcp:token_create -s <siteaccess> --user=<login> --name=<name> --scopes=core --days=90 --output=<file>
php bin/php/console ext:expmcp:token_list -s <siteaccess> --user=<login> --json
php bin/php/console ext:expmcp:token_revoke -s <siteaccess> --prefix=<prefix>
php bin/php/console ext:expmcp:token_rotate -s <siteaccess> --prefix=<prefix> --output=<file>
```

| Command | Effect |
|---|---|
| `token_create` | Issues a token for `--user=` named `--name=`; `--scopes=` (comma separated profiles, default every profile the user may use), `--days=` (default `[TokenSettings] DefaultLifetimeDays`). |
| `token_list` | Lists prefix, status, user, name, scopes, created, expires and last use; `--user=` filters, `--json` prints JSON. Never a secret. |
| `token_revoke` | Revokes the token with `--prefix=`. An unknown prefix ends with `FAIL` and exit code 1. |
| `token_rotate` | Issues a successor of the token with `--prefix=` (same user, name and scopes) and revokes the old one. An unknown prefix ends with `FAIL` and exit code 1. |

Without `--output=` the token (`token_create`, `token_rotate`) appears once on its own line and cannot be shown
again. With `--output=<file>` it is written to a new file with mode 0600 and only the prefix is printed; an existing
file is never overwritten. That file is what the stdio server reads with `--token-file=<file>`.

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
`not registered: not in profile core`, `not registered: [Tools] Disabled[]=exp_render`,
`not registered: needs the extension expservices, which this installation does not have`
(a tool whose optional part is missing is never registered),
`not in [Services] AllowedWriteServices[]`, `[Services] Enabled is not true`.
Write tools are counted as registered when their profile has them, as if the
write gate were open.

```bash
php bin/php/console ext:expmcp:tools -s <siteaccess> --read-only
php bin/php/console ext:expmcp:tools -s <siteaccess> --name=exp_class_list --schema
php bin/php/console ext:expmcp:tools -s <siteaccess> --json > tools.json
php bin/php/console ext:expmcp:tools -s <siteaccess> --profiles
php bin/php/console ext:expmcp:tools -s <siteaccess> --profile=content --active
php bin/php/console ext:expmcp:tools -s <siteaccess> --profile=all | wc -l
```

```
exp_ini_resolve  [read-only]  registered: profile core
  Resolves an Exponential INI setting for a siteaccess and reports which file each value came from, in load o...
    file *                 string
    block                  string
    setting                string
    siteaccess             string
```

The label is `[read-only]`, `[write, gated]`, or `[side effects]` for a read tool that is not read-only in the MCP sense (`exp_render` fills caches). `*` marks a required argument. The last line counts the tools listed, for
example `49 tool(s), 28 registered by profile core (ini); * = required argument. Run one with ext:expmcp:call (write tools need --allow-write).`

The schemas are the ones the server sends: `limit` carries `minimum` 1,
`maximum` `[ToolSettings] MaxLimit` and `default` `DefaultLimit`, `offset`
`minimum` 0, and a few string arguments an `enum`. With `--name` the
allowed values are printed after the description (`(one of: ...)`).

## ext:expmcp:audit

Shows the write-ahead audit trail (table `expmcp_audit`) of one siteaccess's database: every write tool call
records a `started` entry before it runs and a `done` or `failed` entry afterwards; refused calls and refused
sign-ins get one entry each. Newest first.

```bash
php bin/php/console ext:expmcp:audit -s <siteaccess> --unfinished
php bin/php/console ext:expmcp:audit -s <siteaccess> --phase=auth_failed --since=2026-11-01
php bin/php/console ext:expmcp:audit -s <siteaccess> --prune --older-than-days=365 --dry-run
```

| Option | Effect |
|---|---|
| `-s <siteaccess>` | Required. The command prints the siteaccess and the database it works on. |
| `--limit=<n>` | Maximum number of entries, default 50 |
| `--phase=<p>` | `started`, `done`, `failed`, `refused` or `auth_failed` |
| `--user=<login or id>` | Entries of one user |
| `--tool=<name>` | Entries of one tool |
| `--since=<Y-m-d>` | Entries from that day on |
| `--unfinished` | Started writes older than 60 seconds without an outcome entry: the process died mid-write |
| `--json` | Siteaccess, database and entries as JSON |
| `--prune --older-than-days=<n>` | Removes entries older than `n` days. Without a number it fails and prints `[Audit] RetentionDays` as the suggested value. |
| `--dry-run` | With `--prune`: reports how many entries would be removed, removes none |

Nothing prunes automatically. Exit code 1 when the table cannot be read (a database error is not shown as an empty list).

## ext:expmcp:call

Runs one tool through the real server over stdio, exactly as an AI client
would, and prints the JSON result.

| Option | Meaning |
|---|---|
| `--tool=<name>` | The tool, e.g. `exp_system_info`. An old name (`ez_system_info`) is accepted only while `[Compatibility] LegacyToolNames` is enabled (default: disabled); the deprecation note then follows the JSON on a line of its own |
| `--args='<json>'` | Arguments as a JSON object, default `{}` |
| `--raw` | Print the whole JSON-RPC response instead of the decoded result |
| `--allow-write` | Start the server with `--allow-write` (write tools; needs `[Security] AllowWrite=true`) |
| `--timeout=<s>` | Seconds the call may take, default `[AdminSettings] ConsoleTimeout` |
| `--profile=<name>` | Tool profile the server starts with. Default: `[Tools] Profile` when that profile has the tool, else `all`, so every tool can be called |

```bash
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_system_info
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_ini_resolve \
    --args='{"file":"site.ini","block":"SiteSettings","setting":"SiteName"}'
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_class_list --args='{"limit":2}'
php bin/php/console ext:expmcp:call -s <siteaccess> --tool=exp_class_describe --args='{"identifier":"no_such_class"}' --raw
```

```
{
    "file": "site.ini",
    "siteaccess": "exponential_admin",
    "block": "SiteSettings",
    "setting": "SiteName",
    "value": "Exponential Admin",
    "is_array": false,
    "defined_in": "extension/site_exponential/settings/siteaccess/exponential_admin/site.ini.append.php"
}
PASS exp_ini_resolve on exponential_admin: 13 ms call, 568 ms start to stop, 22 tools registered
```

The final line reports the time of the call and of the whole server start,
and how many tools the started server registered (22 for the profile `core`
on a read-only server; 28 when the write gate is open). When the configured
profile does not have the tool, the server is started with `--profile=all`
and the line says so (`32 tools registered, --profile=all`). The JSON result
is printed on stdout and this line on stderr, so `> result.json` captures
only the result. The server itself answers with compact JSON; `call` prints
it indented.

`PASS` (exit code 0) means the tool answered without an error. A tool that
answers with a top-level `error` key is sent with `isError: true` (see
[tools.md](tools.md#conventions-shared-by-all-tools)); `call` prints the JSON
and then `FAIL`, with exit code 1:

```
{
    "error": "No content class with identifier 'no_such_class'.",
    "hint": "Use exp_class_list to see what exists."
}
FAIL exp_class_describe on exponential_admin: 7 ms call, 475 ms start to stop, 22 tools registered
```

With `--raw` the same call shows the protocol answer:

```
{
    "jsonrpc": "2.0",
    "id": 3,
    "result": {
        "content": [
            {
                "type": "text",
                "text": "{\"error\":\"No content class with identifier 'no_such_class'.\",\"hint\":\"Use exp_class_list to see what exists.\"}"
            }
        ],
        "isError": true
    }
}
```

Arguments that do not fit the input schema are refused by the server
before the tool runs, for example a `limit` above `[ToolSettings] MaxLimit`:

```
Invalid parameters for tool 'exp_class_list': Property '/limit': Number must be less than or equal to 200.
FAIL exp_class_list on exponential_admin: 4 ms call, 486 ms start to stop, 22 tools registered
```

Refusals happen before the server starts, for a write tool without
`--allow-write`, a tool switched off by `[Tools] Disabled[]`, a tool whose
optional part the installation lacks, an unknown or (with `LegacyToolNames`
disabled) old tool name, and a siteaccess that is not allowed:

```
FAIL exp_cache_clear is a write tool. Pass --allow-write (and set [Security] AllowWrite=true) to run it.
FAIL exp_render is switched off by [Tools] Disabled[]=exp_render in expmcp.ini, so no server registers it. Remove that entry (settings/override/expmcp.ini.append.php) to call it.
FAIL exp_access_check is not registered: it needs the kernel class expContentAccessReport, which this installation does not have.
FAIL there is no tool 'ez_system_info'. Known: exp_system_info, exp_ini_resolve, ...
FAIL The siteaccess site is not on the allowlist of expmcp.ini.
```

With `--allow-write` the call **can change content**. It acts as
`[Security] WriteUserLogin` and is logged as an AUDIT line.

## ext:expmcp:selftest

Runs the protocol probe (`tests/probe_stdio.php`) for the siteaccess and
stores the result where the dashboard shows it.

```bash
php bin/php/console ext:expmcp:selftest -s <siteaccess>
php bin/php/console ext:expmcp:selftest -s <siteaccess> --summary
```

```
PASS self-test on exponential_admin: 84 ok, 0 failed, 16 skipped, 3.3 s
```

The skipped checks are tools of the contract the configured profile does not
register, or whose optional part is missing; each `skip` line names the reason.

Without `--summary` every check is printed (see
[the probe](#testsprobe_stdiophp)). The server is started read-only.

## ext:expmcp:log

The end of the server log, oldest of the shown entries first.

| Option | Meaning |
|---|---|
| `--lines=<n>` | Number of entries, default 50 |
| `--level=<level>` | Lowest level: `debug`, `info`, `notice`, `warning`, `error`, `critical`, `alert`, `emergency` (default `debug`, everything) |
| `--audit` | Only AUDIT lines (completed writes) |
| `--grep=<text>` | Only entries containing this text (case-insensitive) |
| `--regex=<pattern>` | Only entries matching this PCRE pattern, given with delimiters, e.g. `"/exp_(class\|ini)_/i"` |
| `--json` | Entries as JSON |

```bash
php bin/php/console ext:expmcp:log -s <siteaccess> --lines=3 --level=warning
php bin/php/console ext:expmcp:log -s <siteaccess> --audit
php bin/php/console ext:expmcp:log -s <siteaccess> --grep="Read-only"
php bin/php/console ext:expmcp:log -s <siteaccess> --regex='/^Read-only: the --allow-write/' --lines=1
```

An invalid pattern stops with
`FAIL --regex is not a valid PCRE pattern (give it with delimiters, e.g. "/text/i").`

```
[2026-10-12 12:49:10] WARNING   HTTP request refused {"status":403,"reason":"Origin not allowed.","host":"127.0.0.1:18765","origin":"https://evil.example"}
...
3 of 6856 entries shown, var/log/expmcp.log, 638.6 KB
```

The last line summarises what was shown.

## ext:expmcp:log-rotate

Rotates the log once it reaches `[LogSettings] RotateSize`: `expmcp.log`
becomes `expmcp.log.1`, older copies move up, copies beyond `RotateKeep` are
removed, and a new empty log writable for every user is created.

| Option | Meaning |
|---|---|
| `--force` | Rotate now, whatever the size |
| `--dry-run` | Only say what would be done |

```bash
php bin/php/console ext:expmcp:log-rotate -s <siteaccess> --dry-run
```

```
var/log/expmcp.log: 638.6 KB, RotateSize 10.0 MB, RotateKeep 5
PASS not rotated: below RotateSize
```

## ext:expmcp:prune

Removes files the admin module left in its state directory
(`var/mcp/`, fixed, under the installation root) when a request was killed half-way, older than
`[AdminSettings] PruneAge`. Stored results (last self-test, resolved
settings, tool lists) are kept.

| Option | Meaning |
|---|---|
| `--age=<seconds>` | Minimum age, default `PruneAge` |
| `--dry-run` | Only list what would be removed |

```bash
php bin/php/console ext:expmcp:prune -s <siteaccess> --dry-run
```

```
PASS 0 file(s) to remove, 7 kept, in var/mcp (age >= 3600 s)
```

## Dataset scripts

The command line side of the dataset export and import ([dataset.md](dataset.md)). They run on the
engine directly and need neither the MCP SDK nor a running server. **`-s <siteaccess>` is required**
for all four: it decides which database, var directory and settings are read or written, and a
missing `-s` would otherwise fall back silently to the default siteaccess.

### ext:expmcp:dataset_export

Exports an anonymized dataset as a ZIP package, in one process to the end. Needs `[Dataset]
AllowExport=true` in `expmcp.ini` of the siteaccess, and the siteaccess must be on `[Security]
AllowedSiteAccesses`. Reads the installation only; writes the run directory
(`<VarDir>/expmcp/dataset/<run_id>`) and the package (`[Dataset] PackageDir`, or `--out`). It first
removes expired runs and packages in the var directory of every siteaccess of the installation.

| Option | Meaning |
|---|---|
| `--rules=<name or path>` | A rule file: an entry of `[Dataset] RuleFiles[]` (or its file name), or any readable path (relative to the working directory, then to the installation root). Required for a new run |
| `--out=<file.zip>` | Move the finished package there (its directory must exist; an existing file is not overwritten). Outside the `KeepPackagesHours` housekeeping |
| `--dry-run` | Select and count only; no package |
| `--allow-findings` | Build the package even when the leak scan finds personal data. The only override of the scan (the admin view and the MCP tool have none); a single false positive is better dismissed in the rule file with `[Anonymize] LeakAllow[]`, `LeakAllowLocation[]` or `LeakAllowEmailDomain[]` |
| `--resume=<run_id>` | Continue an interrupted run; the rule file is taken from the run |
| `--user=<login>` | The account the run is recorded for in the audit line; it must hold `mcp/dataset_export`. Default: `shell` |

```bash
php bin/php/console ext:expmcp:dataset_export -s <siteaccess> --rules=demo.ini.append.php --dry-run
php extension/expmcp/bin/php/dataset_export.php -s <siteaccess> --rules=demo.ini.append.php --out=/tmp/demo.zip
```

It prints the progress per slice, then the result (`OK`, `DRY-RUN`, `ABORTED`, `FAILED`), the
selected counts with the size estimate, the report summary with every clear-text attribute, leak
finding (masked) and warning, the path of `report.md`, and the package with size and sha256.

Exit codes: 0 package built or dry run done, 1 aborted or failed, 2 refused (no `-s`, export off,
rule file missing or invalid, `--out` unusable), 3 `--user` unknown or without the policy.

### ext:expmcp:dataset_inspect

The answer of `exp_dataset_inspect`, as JSON. Reads only: the package is extracted to a scratch
directory below the var directory and removed again. The siteaccess must be on `[Security]
AllowedSiteAccesses[]`, as for the tool.

| Option | Meaning |
|---|---|
| `--file=<zip>` | A name inside `[Dataset] PackageDir` or a path to a ZIP. Without it the packages in `PackageDir` are listed |
| `--mode=preserve\|remap` | The import mode the preflight checks for (default `preserve`; the preflight of an inspect does not read the manifest's recommendation) |
| `--no-preflight` | Only verify and describe the package |

```bash
php bin/php/console ext:expmcp:dataset_inspect -s <target siteaccess> --file=demo-0123456789abcdef.zip
```

Exit codes: 0 the package is valid (or the list was printed), 1 invalid or refused, 2 setup refused
(no `-s`, the siteaccess not on the allowlist, an unreadable `--file`).

### ext:expmcp:dataset_target_prepare

Gives an **empty** target the language ids of a package, so it can be imported in preserve mode
(language ids are bits in `language_mask`). Refuses when any object other than the kernel's own
exists, when the siteaccess is not on `[Security] AllowedSiteAccesses[]`, when `[Dataset]
AllowImport` is not true, and when a package locale is not of the form `xxx-XX`. Without `--apply`
it only prints the plan; with it, everything is written in one transaction (a database error rolls
it back).

| Option | Meaning |
|---|---|
| `--file=<package.zip>` | The package whose languages the target gets. Required |
| `--apply` | Write the plan |

```bash
php bin/php/console ext:expmcp:dataset_target_prepare -s <target siteaccess> --file=/path/demo.zip
php bin/php/console ext:expmcp:dataset_target_prepare -s <target siteaccess> --file=/path/demo.zip --apply
```

Afterwards clear the caches and set `[RegionalSettings]` of the target siteaccess to the package's
languages; the script prints the lines. Exit codes: 0 applied, nothing to do or (without `--apply`)
a plan printed; 1 refused; 2 wrong usage.

### ext:expmcp:dataset_import

Imports a package, every step in this one process (no time slices), so it suits sets too large for
`exp_dataset_import`. Needs the siteaccess of `-s` on `[Security] AllowedSiteAccesses[]`,
`[Dataset] AllowImport=true`, `[Security] AllowRoleWrite=true` when step 5 runs (checked for
`--resume` too, with the steps stored in the run), and an importing account (`--user`, else
`[Security] WriteUserLogin`) with the policy `*/*`. Without `--confirm-objects` a new run is a dry
run: preflight and planned counts per step, the records it would update ("Existing records: …"),
nothing written; its last line is the complete command for the real run.

| Option | Meaning |
|---|---|
| `--file=<package.zip>` | The package, a path. Required for a new run |
| `--confirm-objects=<count>` | The object count of the dry run; makes it a real run |
| `--confirm-package=<sha256>` | The package sha256 of the dry run; required with `--confirm-objects` |
| `--dry-run` | Force a dry run |
| `--mode=preserve\|remap` | Default: the mode the package recommends (the rule file's `[Dataset] Mode`, recorded in the manifest), `preserve` if it records none. The output names the mode and where it came from (`request`, `manifest`, `default`) |
| `--steps=<list>` | Run only these steps, e.g. `1-4,6` (1 meta, 2 classes, 3 tree, 4 relations, 5 roles, 6 test users, 7 tables, 8 finish) |
| `--skip-existing` | Leave records that exist already unchanged (the default in remap mode) |
| `--update-existing` | Update records that exist already (the default in preserve mode) |
| `--rules=<rule file>` | A rule file of `[Dataset] RuleFiles[]` (path or file name) for the `[Import]` options; default the one the package was made with, when listed |
| `--resume=<run_id>` | Continue a stopped run (also one the tool started); the other options are taken from the run |
| `--user=<login>` | Import as this account (needs `*/*`) |

```bash
php bin/php/console ext:expmcp:dataset_import -s <target siteaccess> --file=/path/demo.zip
php bin/php/console ext:expmcp:dataset_import -s <target siteaccess> --file=/path/demo.zip --confirm-objects=69 \
    --confirm-package=<sha256 of the dry run>
```

It prints the counts per step, the preflight result with the id of every error and warning, the warnings of the run, the
index hints and the path of `result.json`; in remap mode also the size of the id mapping (all of it in `mapping.json`), the unmapped ids and the INI override
proposal (never written). Exit codes: 0 the dry run is ready or the import is done, 1 refused or
failed (import off, account without `*/*`, preflight errors), 2 wrong usage.

## Starting the server

```bash
php extension/expmcp/bin/php/server.php --help
```

```
expmcp — MCP server for Exponential

  php extension/expmcp/bin/php/server.php --siteaccess=<name> [options]

  --siteaccess=<name>       Siteaccess to run under (required, must be on
                            [Security] AllowedSiteAccesses in expmcp.ini)
  --transport=stdio|http    Transport, default [TransportSettings] DefaultTransport;
                            http needs [TransportSettings] AllowHttp=true
  --host=<ip>               HTTP only, loopback addresses only,
                            default [TransportSettings] Host
  --port=<n>                HTTP only, default [TransportSettings] Port (8080 when unset)
  --path=<path>             HTTP only, default [TransportSettings] Path (/mcp when unset)
  --allow-write             Arm write tools (also needs [Security] AllowWrite=true
                            and the stdio transport)
  --profile=<name>          Tool profile ([ToolProfile_<name>] of expmcp.ini),
                            default [Tools] Profile
  --help                    This text
```

It can also be started as `php bin/php/console ext:expmcp:server --siteaccess=<name>`;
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

The HTTP transport is off by default. It starts only with
`[TransportSettings] AllowHttp=true`; otherwise the server stops with exit
code 1 and `expmcp: The HTTP transport is off. Set [TransportSettings] AllowHttp=true in expmcp.ini to start it, ...`
on stderr.
Give each client an agent token ([security.md](security.md#agent-tokens)); the shared
`[TransportSettings] HttpToken` is deprecated and read-only, and without any
token the server warns on stderr and in the log that every local process can
call the read tools. It runs
until stopped:

```bash
php extension/expmcp/bin/php/server.php --siteaccess=<siteaccess> --transport=http --port=8099
```

```bash
curl -s -X POST http://127.0.0.1:8099/mcp \
  -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' \
  -H 'Authorization: Bearer <token>' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"curl","version":"1"}}}'
```

```
{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":"2025-11-25","capabilities":{"tools":{}},"serverInfo":{"name":"exponential-expmcp","version":"8.2.1"},"instructions":"..."}}
```

The `instructions` name the siteaccess, the profile with its tool count and
whether the server may write, for example `This server runs for the
siteaccess exponential_admin with the tool profile "core" (22 tools). It is
read-only: no tool changes anything (...). exp_system_info lists the tools
left out and why.`

The server answers with the protocol version asked for (`2024-11-05`,
`2025-03-26`, `2025-06-18` or `2025-11-25`; an unknown one with
`2025-11-25`). The response carries an `Mcp-Session-Id` header that later
requests must send back, together with `Mcp-Protocol-Version`. A client on
protocol `2026-07-28` skips `initialize` and sends the version in each
request instead. Every request passes a gate first:

| Request | Answer |
|---|---|
| `Host` header names a host outside `[TransportSettings] AllowedHosts[]` (default `localhost`, `127.0.0.1`, `[::1]`) | 403 `Host not allowed.` |
| `Origin` header sent that is not on `[TransportSettings] AllowedOrigins[]` (empty by default) | 403 `Origin not allowed.` |
| no or an invalid `Authorization: Bearer <token>` (see security.md) | 401 `A valid bearer token is required.`; 403 for a valid token whose user lacks `mcp/use` |
| any path but `[TransportSettings] Path`, after the checks above | 404 |

A refused request is answered with a JSON-RPC error body and logged as a
warning (`HTTP request refused`). A request that passes gets
`Access-Control-Allow-Origin` set to the origin it sent (not `*`). Read
[security.md](security.md) before exposing the endpoint; write tools are
available over HTTP only to agent tokens with `AllowHttpWrite=true`.

The server serves one request at a time and closes each connection after
the answer; SIGINT or SIGTERM stop it after the current request.

Exit codes: 0 after a clean shutdown, 1 for a refused start (siteaccess
not allowed, HTTP without `AllowHttp=true`, `--allow-write` with HTTP,
non-loopback host, port in use,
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
LegacyToolNames` says), that every tool carries annotations (no write tool
annotated read-only, none open-world), that an error answer arrives with
`isError: true` and its JSON intact and every answer is compact JSON, and the
write gate. Every tool
needs at least one passing positive case, unless the contract excludes it
with a reason, or the server does not register it (not in the profile,
`[Tools] Disabled[]`, optional part missing); the probe then prints a `skip`
line with that reason. It exits non-zero when any check failed, so it fits CI.

```bash
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess>
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess> --allow-write   # write tools registered, only refusals called
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess> --profile=all   # every tool the installation can register
```

```
expmcp probe (siteaccess: exponential_admin, mode: read_only)

-- protocol --
  ok    initialize returns a result
  ok    server identifies itself
  ok    tools capability advertised

-- inventory (extension/expmcp/tests/acceptance-cases.json) --
  info  tools/list: 22 tools in 1 page(s), 30 ms
  ok    every contract tool is registered
  skip  exp_access_check is not registered: needs the kernel class expContentAccessReport, which this installation does not have
  skip  exp_render is not registered: [Tools] Disabled[]=exp_render
  skip  exp_workflow is not registered: not in profile core
  ...
  ok    no tool is registered that the contract does not name
  ok    every tool carries a description
  ok    every tool carries annotations (title, readOnlyHint, openWorldHint)
  ok    no write tool is annotated read-only, none open-world
  ok    required inputs match the contract
  ...
-- old tool names (disabled) --
  ok    no old ez_ name is registered
  ok    a call through an old name is refused

-- cases --
  ok    exp_system_info: system info reports the booted siteaccess
  ok    exp_system_info: system info reports the write gate closed
  ok    exp_ini_resolve: ini resolves a scalar with provenance
  ...
  ok    exp_solr_query: solr refuses transformers in fl
  ok    exp_solr_query: solr refuses a join into another core
  ...
  ok    every tool passed a positive case

-- generated service tools --
  ok    no generated tool without the bridge
  skip  generated tools: expservices is not active

-- error answers --
  ok    a refusal as data is sent with isError: true and its JSON intact
  ok    a successful answer is sent with isError: false
  ok    answers are compact JSON

-- chained --
  ok    exp_user_get resolves a user id

-- siteaccess alternation --
  ok    exp_ini_resolve answers for exponential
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
