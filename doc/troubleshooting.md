# Troubleshooting

Start with the status and the self-test; between them they name most
problems:

```bash
./console ext:expmcp:status -s <siteaccess>
./console ext:expmcp:selftest -s <siteaccess>
./console ext:expmcp:log -s <siteaccess> --level=warning --lines=20
```

The server writes start-up errors to stderr as one line beginning with
`expmcp:` and to `var/log/expmcp.log`. An AI client usually shows only "failed
to connect"; run the same command in a terminal to see the line.

## After the update from ezmcp 0.2.0

- **The client reports the server as failed.** It is registered with
  `extension/ezmcp/bin/php/ezmcp_server.php`, which no longer exists. Put the
  stand-in in place or re-register the client with
  `extension/expmcp/bin/php/server.php` ([upgrading.md](upgrading.md#old-entry-point-legacyezmcpbinphpezmcp_serverphp)).
- **Every siteaccess is refused.** The allowlist is in an `ezmcp.ini` file and
  `[Compatibility] LegacySettings` is disabled, or the file sets nothing an
  `expmcp.ini` file does not override. `ext:expmcp:status` lists the values
  taken from `ezmcp.ini`; rename the files to `expmcp.ini.append.php`.
- **The log view is empty.** The log is now `var/log/expmcp.log`; the old
  entries stay in `var/log/ezmcp.log`.
- **Answers end with "Deprecated tool name".** The client or a prompt still
  calls an `ez_*` name. Replace `ez_` by `exp_`.
- **Classes are missing or the wrong ones load.** `extension/ezmcp` and
  `extension/expmcp` are both complete copies; both carry `expMcpAdmin` and the
  module `mcp`. Keep only expmcp (the stand-in directory with nothing but
  `bin/php/ezmcp_server.php` is fine), then regenerate the autoloads.

## The SDK or vendor/autoload.php is missing

Symptoms: `ext:expmcp:status` shows `SDK  NOT INSTALLED (composer install in extension/expmcp)`;
the dashboard says "None found. Run composer install in extension/expmcp.";
the server stops with a class-not-found error for a `PhpMcp\...` class.

Fix:

```bash
cd extension/expmcp
composer install
```

Run it inside `extension/expmcp`, **not** in the installation root. The
extension's `vendor/` is not committed, so every fresh checkout needs this
step.

The server also needs the installation's own root `vendor/autoload.php`. If
that is missing it stops at once:

```
expmcp: vendor/autoload.php missing — run 'composer install'.
```

## No expmcp class can be found / the module "mcp" does not exist

Symptoms: `Class "expMcpAdmin" not found` from a CLI command; `mcp/dashboard`
answers with "module not found"; no MCP entry under Setup.

The extension autoload map and the INI cache are generated, not committed:

```bash
php bin/php/ezpgenerateautoloads.php -e
php bin/php/ezcache.php --clear-tag=ini
php bin/php/ezcache.php --clear-id=template,template-override,design_base
```

On a server with persistent PHP workers, restart the workers too.

The MCP server itself does not depend on the autoload map (it loads its
classes explicitly), so the server may work while the CLI commands and the
module do not.

## Siteaccess is not allowed

```
expmcp: Siteaccess 'site' is not permitted by [Security] AllowedSiteAccesses in expmcp.ini. Allowed: admin, editor
FAIL The siteaccess site is not on the allowlist of expmcp.ini.
```

Add it to `[Security] AllowedSiteAccesses[]` in your override (see
[configuration.md](configuration.md#security)). If the message says
`The allowlist is empty, which denies every siteaccess.`, your list starts
with the reset line but has no entries, or expmcp's settings are not read at
all on that siteaccess (next section).

If you added the siteaccess and it is still refused, check what that
siteaccess really resolves:

```bash
./console ext:expmcp:call -s <allowed siteaccess> --tool=exp_ini_resolve \
    --args='{"file":"expmcp.ini","block":"Security","setting":"AllowedSiteAccesses"}'
```

and clear the INI cache (`php bin/php/ezcache.php --clear-tag=ini`).

## The extension is not active on that siteaccess

expmcp can be active globally (`ActiveExtensions[]=expmcp`) or per
siteaccess (`ActiveAccessExtensions[]=expmcp`). When it is not active on the
siteaccess you start the server or a CLI command with:

- the extension's own `expmcp.ini` defaults are not read, only values from
  `settings/override` or other active extensions;
- the module `mcp` and its menu entry do not exist there;
- the cronjob part `mcp` is unknown there
  (`php runcronjobs.php -s <siteaccess> mcp` prints
  `Notice: No scripts found for execution.`);
- `ext:expmcp:*` commands still run (the extension autoload map is shared by
  all siteaccesses), but report the settings that siteaccess resolves, and
  `ext:expmcp:status` exits with 1 when that siteaccess is not allowed.

Per-siteaccess activation has to be added to **each** siteaccess's own
`settings/siteaccess/<name>/site.ini.append.php`. `ActiveAccessExtensions`
is not carried over from one siteaccess to another (for example through
`ExtensionSettingsSiteAccess`), so a second administration siteaccess needs
its own line.

The dashboard and `ext:expmcp:status` list where the extension is active and
how ("access extension", "Active everywhere").

## Write tools do not appear

Expected unless all three gate conditions hold. The log says which one is
missing at every start:

```
INFO      Read-only: the --allow-write command line flag was not given
INFO      Read-only: [Security] AllowWrite is not "true" in expmcp.ini
INFO      Read-only: the http transport cannot authenticate callers, so writes are confined to stdio
```

When the gate is open:

```
WARNING   Write tools enabled {"siteaccess":"<siteaccess>","account":"<login>"}
INFO      Listening {"transport":"stdio","siteaccess":"<siteaccess>","write":true}
```

Check, in order:

1. `AllowWrite=true` resolves on that siteaccess (`exp_ini_resolve`, or the
   Settings view). The value must be exactly `true`.
2. The client starts the server with `--allow-write` (check the arguments in
   the MCP client's server configuration).
3. The transport is stdio.

A write that is refused although the tools exist is a policy question:
`exp_role_describe` with `login` = the write account, `module` and
`function` shows what the account may do.

`--allow-write` with `--transport=http` does not start at all; that is
intended (see [security.md](security.md#the-write-gate)).

## The client disconnects or reports a protocol error (stdout discipline)

With stdio, a single byte on stdout that is not JSON-RPC breaks the
connection. expmcp captures kernel output, but check:

- `./console ext:expmcp:log -s <siteaccess> --grep="Stray output"` or
  `--grep="wrote to stdout"` — captured output is logged as a warning, with
  the text. It points at the code that printed.
- PHP's own start-up messages (a missing module, a deprecation from
  `php.ini`) are printed before any PHP code runs. Run
  `php -v` with the same binary: if it prints warnings, fix the PHP
  configuration. `display_startup_errors` writes to stdout.
- A wrapper script around `php` must not print anything either.

Run the probe; it reports a malformed answer as a failed handshake or check:

```bash
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess>
```

## HTTP: the port is in use

```
expmcp: Failed to start StreamableHttp listener on 127.0.0.1:8080: Failed to listen on "tcp://127.0.0.1:8080": Address already in use (EADDRINUSE)
```

Port 8080 is a common default of other servers (application servers, PHP
worker servers, proxies, development servers). Set another port:

```ini
[TransportSettings]
Port=8099
```

or pass `--port=<n>`. Find the owner of a port with `ss -ltnp | grep :8080`.

## HTTP: "Refusing to bind"

The server binds only `127.0.0.1`, `::1` or `localhost`. That is a security
decision, not a bug: put a reverse proxy in front (see
[security.md](security.md#the-http-transport-has-no-authentication-and-no-origin-check)).

## Results are stale after a change made elsewhere

The server is a long-running process. It reads `expmcp.ini` and other INI
files once, and the kernel keeps static caches of objects and classes. A
change made outside the server (an INI file, a class edited in the
administration interface, new PHP code) may not be visible to a server that
is already running.

Restart the server: reconnect it in the MCP client or restart the client
session. Writes made *through* expmcp clear the caches of the touched objects
themselves.

The same applies to the web side: on a server with persistent PHP workers,
the admin module's classes are the ones the workers loaded at start;
restart the workers after updating the extension.

## The log stays empty or is not written

The log is written by whichever system user starts the server. If
`var/log/expmcp.log` was created by one user (say, your shell user) and the
web server runs as another, servers started from the admin console cannot
write to it. They still work, but do not log; the dashboard shows "Not
writable for the web server".

Fix: run the CLI commands and the cronjob as the web server's user, or let
`./console ext:expmcp:log-rotate -s <siteaccess> --force` recreate the log
writable for every user.

## The console or self-test times out

Raise `[AdminSettings] ConsoleTimeout` or `SelfTestTimeout`. On a loaded
machine the server start (kernel boot) is the slow part; the processes run
at `[AdminSettings] Nice` priority, which makes them yield to everything
else.

If the PHP binary is wrong (FPM instead of the CLI), set
`[AdminSettings] PhpBinary` to the CLI binary; the dashboard and
`ext:expmcp:status` show which binary is used.

## exp_solr_query says Solr is not usable

```json
{ "error": "Solr did not return a usable response.", "server_uri": "...", "hint": "..." }
```

The Solr instance is down or not reachable at `solr.ini [SolrBase] SearchServerURI`.
`eZSolrBase is unavailable` means ezfind is not active on the siteaccess.
Both are reported as results and do not fail the self-test.

## Running the CLI as root

```
Running scripts as root may be dangerous.
If you think you know what you are doing, you can run this script with the
root account by appending the parameter --allow-root-user.
```

Prefer running as the installation's owner. If you must use root, append
`--allow-root-user`, and be aware that files it creates in `var/` belong to
root.
