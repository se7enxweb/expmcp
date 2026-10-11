# Installing expmcp

Commands run from the **installation root** unless a step says otherwise.
Siteaccess names in angle brackets (`<siteaccess>`) are placeholders; where
an example uses a concrete name such as `admin`, it stands for your
administration siteaccess.

## 1. Requirements

- Exponential 6 (legacy kernel) with a working command line
  (`php bin/php/ezcache.php` runs).
- **PHP 8.1 or later**, command line binary. The server runs as a PHP CLI
  process, separately from the web server.
- Composer, to install the extension's own dependencies.
- The installation's root `vendor/autoload.php` (present in every Composer
  based Exponential installation).
- Optional: `ezfind` with a running Solr for `exp_solr_query`;
  `ezformtoken` for the admin console and self-test (both refuse to run
  without it).

## 2. Put the extension in place

The extension lives in `extension/expmcp/`, for example as a Git checkout:

```bash
git clone https://github.com/ekked/ezmcp.git extension/expmcp
```

## 3. Install the dependencies (inside the extension)

```bash
cd extension/expmcp
composer install
cd ../..
```

This installs `php-mcp/server` 3.3 with ReactPHP and `opis/json-schema` into
`extension/expmcp/vendor/` (not committed). Run Composer **inside
`extension/expmcp`, not in the installation root**: the extension brings its
own `composer.json` and lock file, and the root project's dependencies stay
untouched. The server loads the root autoloader first and then the
extension's.

## 4. Activate the extension

Choose one of the two.

**Globally**, for every siteaccess, in `settings/override/site.ini.append.php`:

```ini
[ExtensionSettings]
ActiveExtensions[]=expmcp
```

**Per siteaccess**, usually only the administration siteaccess(es), in
`settings/siteaccess/<siteaccess>/site.ini.append.php`:

```ini
[ExtensionSettings]
ActiveAccessExtensions[]=expmcp
```

Per-siteaccess activation is the narrower choice: the admin module, its menu
entry and the cronjob part then exist only there. Every siteaccess needs
**its own** line; `ActiveAccessExtensions` is not inherited from another
siteaccess (`[SiteAccessSettings] ExtensionSettingsSiteAccess`, for example,
does not carry it).

expmcp depends on no other extension, so its position in the list does not
matter.

## 5. Configure

The extension's `settings/expmcp.ini.append.php` holds the defaults; do not
edit it. Create your own `expmcp.ini.append.php` in one of:

- `settings/override/` — global and highest priority;
- `settings/siteaccess/<siteaccess>/` — one siteaccess;
- a settings extension of your own (`extension/<yours>/settings/`).

`settings/override` wins over every extension's settings, so a value set
there cannot be changed from a settings extension. To see which file a value
comes from after the fact, use the Settings view of the admin module or
`exp_ini_resolve` (see [doc/configuration.md](doc/configuration.md)).

The one setting you must set is the **siteaccess allowlist**:

```php
<?php /* #?ini charset="utf-8"?

[Security]
AllowedSiteAccesses[]
AllowedSiteAccesses[]=<siteaccess>

*/ ?>
```

- It is **fail-closed**: a siteaccess that is not listed is refused by every
  tool, including the read-only ones, and an empty list refuses everything.
- The leading empty `AllowedSiteAccesses[]` **resets** the array. Without it
  your entries are appended to whatever an earlier settings layer set (the
  extension's own default is empty, so nothing is allowed until you list it).
- List only siteaccesses where expmcp is active.

If another server already listens on port 8080 and you plan to use the HTTP
transport, set `[TransportSettings] Port` too. Every setting is described in
[doc/configuration.md](doc/configuration.md).

Writes stay off. Enable them only after reading
[Enabling write access](#10-optional-enable-write-access).

## 6. Autoloads and caches

```bash
php bin/php/ezpgenerateautoloads.php -e
php bin/php/ezcache.php --clear-tag=ini
php bin/php/ezcache.php --clear-id=template,template-override,design_base
```

The extension autoload map (`var/autoload/ezp_extension.php`) is generated,
not committed: without it the CLI commands and the admin module cannot find
their classes. The INI, template-override and design caches must be cleared
so the module, its menu entry and its templates are found.

If your PHP runs as persistent workers (an application server that keeps
classes loaded between requests), restart the workers, and reload PHP-FPM if
it caches settings.

## 7. Give the module to the right roles

The admin module `mcp` has two policy functions:

| Function | Allows |
|---|---|
| `mcp/dashboard` | Dashboard, tools, log and settings views (read only); shows the Setup > MCP menu entry |
| `mcp/console` | Console and self-test, which start the server as a process |

The Administrator role (`*/*`) has both. For other roles, add a policy in
Setup > Roles and policies > the role > Edit > New policy, module `mcp`,
function `dashboard` (or `console`). Give `mcp/console` only to people who
may start processes on the server.

## 8. Verify

As the user that owns the installation (the web server's user):

```bash
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess>
```

The probe checks the server against `tests/acceptance-cases.json` and ends with
`probe passed` and exit code 0, or with `probe failed (<n>)` and exit code 1
and a `FAIL` line for every check that failed. Then:

```bash
./console ext:expmcp:status -s <siteaccess>
./console ext:expmcp:selftest -s <siteaccess> --summary
```

```
PASS self-test on <siteaccess>: 42 ok, 0 failed, 0 skipped, 2.9 s
```

(On an installation without the root `./console`, run
`php extension/expmcp/bin/php/status.php -s <siteaccess>` and so on.)

In the administration interface, open **Setup > MCP**.

## 9. Register the server with Claude Code

Register one server per siteaccess. From the installation root:

```bash
claude mcp add --scope local expmcp -- php extension/expmcp/bin/php/server.php --siteaccess=<siteaccess>
```

- `--scope local` keeps the registration private to you and this project
  directory; `--scope project` writes it to `.mcp.json` for everyone who
  opens the project; `--scope user` makes it available in all your projects
  (then use an absolute path to `bin/php/server.php`).
- The relative path works because Claude Code starts the server in the
  project directory. If you start Claude Code elsewhere, use the absolute
  path; `ext:expmcp:status` and the dashboard print the full command with it.
- Check with `claude mcp list` (the server should show as connected) and
  `claude mcp get expmcp`; remove with `claude mcp remove expmcp`.
- Inside a session, `/mcp` shows the server and its tools and reconnects it.

The equivalent `.mcp.json` in the project root:

```json
{
  "mcpServers": {
    "expmcp": {
      "command": "php",
      "args": ["extension/expmcp/bin/php/server.php", "--siteaccess=<siteaccess>"]
    }
  }
}
```

Any other MCP client that can start a stdio server is configured the same
way: command `php`, arguments `extension/expmcp/bin/php/server.php`
and `--siteaccess=<siteaccess>`, working directory the installation root.

For a remote installation behind an authenticating reverse proxy (see
[doc/security.md](doc/security.md)):

```bash
claude mcp add --transport http expmcp-remote https://mcp.example.com/mcp --header "Authorization: Bearer <token>"
```

## 10. Optional: enable write access

Read [doc/security.md](doc/security.md) first. Writes need **all three**:

1. An account for the writes, with exactly the rights the agent should have.
   expmcp has no permission model of its own; that account's roles and
   policies decide. Check what it may do with the read-only server:
   `exp_role_describe {"login": "<account>"}`.
2. In your `expmcp.ini.append.php`:

   ```ini
   [Security]
   AllowWrite=true
   WriteUserLogin=<account>
   ```

3. The server started with `--allow-write`, on the stdio transport:

   ```bash
   claude mcp add --scope local expmcp-write -- php extension/expmcp/bin/php/server.php --siteaccess=<siteaccess> --allow-write
   ```

If any of the three is missing, the write tools are simply not registered,
and the log says which condition closed the gate. `--allow-write` with the
HTTP transport is refused.

Keep a read-only registration as your everyday server and use the write one
deliberately.

## 11. Schedule the housekeeping

The cronjob part `mcp` rotates the log, removes stale state files and runs
the self-test. Hourly, as the installation's owner:

```cron
17 * * * *  cd /path/to/exponential && nice -n 15 php runcronjobs.php -q -s <siteaccess> mcp
```

Use a siteaccess where expmcp is active. Details in
[doc/cronjobs.md](doc/cronjobs.md).

## Updating

After pulling a new version:

```bash
cd extension/expmcp && composer install && cd ../..
php bin/php/ezpgenerateautoloads.php -e
php bin/php/ezcache.php --clear-tag=ini
php bin/php/ezcache.php --clear-id=template,template-override,design_base
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess>
```

Then reconnect running MCP clients (`/mcp` in Claude Code), because each
keeps its server process, with the old code, until it restarts. Read the
changelog in [doc/changelog/](doc/changelog/).

## Uninstalling

Remove the `ActiveExtensions[]=expmcp` / `ActiveAccessExtensions[]=expmcp`
lines and your `expmcp.ini.append.php`, unregister the server from your
clients (`claude mcp remove <name>`), remove the cron line, regenerate the
autoloads and clear the caches as in step 6. expmcp creates no database
tables; it leaves `var/log/expmcp.log*` and `<var dir>/mcp/`, which can be
deleted.
