# Installing expmcp

Commands run from the **installation root** unless a step says otherwise.
Siteaccess names in angle brackets (`<siteaccess>`) are placeholders; where
an example uses a concrete name such as `exponential_admin`, it stands for
your administration siteaccess.

## 1. Requirements

- Exponential 6 (legacy kernel) with a working command line
  (`php bin/php/ezcache.php` runs).
- **PHP 8.2 to 8.5**, command line binary, with `json` and `mbstring`. The
  server runs as a PHP CLI process, separately from the web server.
- Composer, and the installation's root `vendor/autoload.php` (present in
  every Composer based Exponential installation).
- Optional: `ezfind` with a running Solr for `exp_solr_query`;
  `ezformtoken`, active with its event listener, for the admin console, the
  self-test and the settings view's refresh (every form action there is
  refused without it); `zip` (and `gd` for placeholder images) for the
  dataset export and import ([doc/dataset.md](doc/dataset.md)).

## 2. Install the extension with your license key

expmcp is a paid extension. It is not on Packagist: the Exponential package
registries deliver it to buyers, at
[packages.exponential.earth](https://packages.exponential.earth) and
[packages.se7enx.com](https://packages.se7enx.com) (either one; the examples
use packages.exponential.earth). The license key comes with the purchase: the
return page after the payment shows it once, the receipt mail carries it, and the
store's account page ("Your apps") lists the license; the key starts with `exp_`.

Bought in the App Store tab of your administration, press **Install** there: the
App Store adds the registry to `composer.json` and gives Composer the key for that
run only (Setup > Secrets, `appstore_license_se7enxweb_expmcp`). By hand, in the
installation root:

```bash
# once per installation: the registry as a Composer repository
composer config repositories.exponential-packages composer https://packages.exponential.earth

# the license key, as http-basic with the user name "token" (kept in auth.json,
# which never belongs in version control)
composer config --auth http-basic.packages.exponential.earth token exp_your_license_key

composer require se7enxweb/expmcp:^8.0
```

Composer places the package in `extension/expmcp/` (its type is
`exponential-extension`, installed by `se7enxweb/exponential-legacy-installer`
2.2.6 or later, which every Composer based Exponential installation has) and
installs its dependencies, `mcp/sdk` 0.10 among them, into the root
`vendor/`. To keep the key out of `auth.json`, give it for one run instead:

```bash
COMPOSER_AUTH='{"http-basic":{"packages.exponential.earth":{"username":"token","password":"exp_your_license_key"}}}' \
    composer require se7enxweb/expmcp:^8.0
```

Without a key the registry answers `401` and Composer reports that it cannot
find the package; a key that does not cover expmcp, or one that is revoked or
expired, is refused with `403`. Updates come the same way
(`composer update se7enxweb/expmcp`) for as long as the license is valid.

## 3. The dependencies

The `composer require` of step 2 installs them: `mcp/sdk` 0.10 (the official
PHP SDK of the Model Context Protocol) with `opis/json-schema`, `symfony/uid`,
`php-http/discovery` and the PSR interfaces, and `guzzlehttp/psr7`, the
PSR-7/PSR-17 implementation of the HTTP transport, all in the root `vendor/`.
The server loads the root `vendor/autoload.php` and finds the SDK there.
Upgrading from expmcp 0.3.x, which used `php-mcp/server`: see
[doc/upgrading.md](doc/upgrading.md).

**Standalone variant.** An installation whose root project cannot take the
dependencies runs `composer install` inside `extension/expmcp` instead; they
land in `extension/expmcp/vendor/` (not committed). The server loads that
autoloader only when the root one does not provide the SDK, so the two copies
are never mixed. Use one place, not both. The same `vendor/` runs the unit
tests of the extension (`vendor/bin/phpunit` in `extension/expmcp`).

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

The admin module `mcp` has three policy functions:

| Function | Allows |
|---|---|
| `mcp/dashboard` | Dashboard, tools, log and settings views (read only); shows the Setup > MCP menu entry |
| `mcp/console` | Console and self-test, which start the server as a process |
| `mcp/dataset_export` | The dataset export view and the download of its packages (also asked of the account behind `exp_dataset_export`) |

The Administrator role (`*/*`) has all three. For other roles, add a policy in
Setup > Roles and policies > the role > Edit > New policy, module `mcp`,
function `dashboard` (or `console`). Give `mcp/console` only to people who
may start processes on the server, and `mcp/dataset_export` only to people
who may take (anonymized) data out of the installation. The dataset export
and import stay off until `[Dataset] AllowExport` / `AllowImport` are set
([doc/dataset.md](doc/dataset.md)).

## 8. Verify

As the user that owns the installation (the web server's user):

```bash
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess>
```

The probe checks the server against `tests/acceptance-cases.json` and ends with
`probe passed` and exit code 0, or with `probe failed (<n>)` and exit code 1
and a `FAIL` line for every check that failed. Then:

```bash
php bin/php/console ext:expmcp:status -s <siteaccess>
php bin/php/console ext:expmcp:selftest -s <siteaccess> --summary
```

```
PASS self-test on <siteaccess>: 84 ok, 0 failed, 16 skipped, 3.3 s
```

The skipped checks are tools the configured profile does not register, or
whose optional part the installation lacks; the full output names each.
(On an installation without the console script `bin/php/console`, run
`php extension/expmcp/bin/php/status.php -s <siteaccess>` and so on.)

In the administration interface, open **Setup > MCP**.

## 9. Register the server with an MCP client

Register one server per siteaccess. The client starts the server itself and
talks to it over stdio; the command it has to run, from the installation
root, is:

```bash
php extension/expmcp/bin/php/server.php --siteaccess=<siteaccess>
```

Most MCP clients take this as a JSON configuration:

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

Where this configuration lives (a project file, a user-wide settings file or
a dialog) depends on the MCP client.

- The relative path works only when the client starts the server in the
  installation root. Otherwise use the absolute path to
  `bin/php/server.php`; `ext:expmcp:status` and the dashboard print the full
  command and configuration with it.
- Afterwards the client should list the server as connected, with its tools.

The server registers the tool profile `[Tools] Profile` (default `core`,
28 tools with the write gate open, 22 without). For another selection add
`--profile=<name>` to the arguments; see [doc/profiles.md](doc/profiles.md).
The `initialize` answer tells the client the siteaccess, the profile and
whether the server may write.

### HTTP transport

stdio needs no further setting. The HTTP transport is **off** unless
`[TransportSettings] AllowHttp=true`; without it the server refuses to start.
Turned on, it listens on a loopback address only and checks every request:

- the `Host` header, and the `Origin` header when one is sent, must name a
  host on `[TransportSettings] AllowedHosts[]` (default `localhost`,
  `127.0.0.1`, `[::1]`), otherwise 403;
- with `[TransportSettings] HttpToken` set, the request must carry
  `Authorization: Bearer <token>`, otherwise 401. Without a token the server
  starts with a warning: every local process can call the tools.
- `Access-Control-Allow-Origin` names the checked origin, never `*`.

```php
<?php /* #?ini charset="utf-8"?

[TransportSettings]
AllowHttp=true
HttpToken=<a long random secret>

*/ ?>
```

Keep `HttpToken` out of shared settings files (a secrets extension or
`settings/override`). Start the server with `--transport=http`; write tools
are never available over HTTP. For a remote installation, put a reverse
proxy in front that terminates TLS and authenticates (see
[doc/security.md](doc/security.md)); the proxy reaches the server on
loopback, so the `Host` header it forwards must be on `AllowedHosts[]`.
Configure the client with the URL and the header it must send on every
request:

```text
URL:    https://mcp.example.com/mcp
Header: Authorization: Bearer <token>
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
   php extension/expmcp/bin/php/server.php --siteaccess=<siteaccess> --allow-write
   ```

   Register it as a second server in the MCP client (for example
   `expmcp-<siteaccess>-write`), with `--allow-write` as an additional
   argument.

If any of the three is missing, the write tools are simply not registered,
and the log says which condition closed the gate. `--allow-write` with the
HTTP transport is refused.

Keep a read-only registration as your everyday server and use the write one
deliberately.

## 11. Schedule the housekeeping

The cronjob part `mcp` rotates the log, removes stale state files and expired
dataset export runs, and runs the self-test. Optional, and once a day is enough. As the installation's owner:

```cron
23 4 * * *  cd /path/to/exponential && nice -n 15 php runcronjobs.php -q -s <siteaccess> mcp
```

Use a siteaccess where expmcp is active. Details in
[doc/cronjobs.md](doc/cronjobs.md).

## Updating

After `composer update se7enxweb/expmcp` (or an update from the App Store):

```bash
composer install            # in the root; standalone variant: inside extension/expmcp
php bin/php/ezpgenerateautoloads.php -e
php bin/php/ezcache.php --clear-tag=ini
php bin/php/ezcache.php --clear-id=template,template-override,design_base
php extension/expmcp/tests/probe_stdio.php --siteaccess=<siteaccess>
```

Then reconnect the server in running MCP clients (or restart the client
session), because each keeps its server process, with the old code, until it restarts. Read the
changelog in [doc/changelog/](doc/changelog/).

## Uninstalling

Remove the `ActiveExtensions[]=expmcp` / `ActiveAccessExtensions[]=expmcp`
lines and your `expmcp.ini.append.php`, unregister the server from your
MCP clients' configuration, remove the cron line, regenerate the
autoloads and clear the caches as in step 6. expmcp creates no database
tables; it leaves `var/log/expmcp.log*` and `<var dir>/mcp/`, which can be
deleted.
