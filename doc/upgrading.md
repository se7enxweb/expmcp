# Upgrading from ezmcp 0.2.0 to expmcp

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
cronjob part `mcp`, the state directory `<var dir>/mcp/`, the translation
contexts `extension/mcp/*`, every setting's block and name, and every tool's
arguments and results.

## What keeps working without a change

`expmcp.ini` has a block `[Compatibility]` with two switches, both enabled by
default, and the extension ships a stand-in for the old entry point. Together
they let an installation update first and move its names over afterwards.

### Old tool names: `[Compatibility] LegacyToolNames=enabled`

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
`./console ext:expmcp:call --tool=ez_...` finds the tool under its old name
as well. The tool list of the admin module and `ext:expmcp:tools` show the
current names only; a server started with the switch on registers 13 extra
names read-only, 18 with `--allow-write`.

With `LegacyToolNames=disabled` only the `exp_*` names exist, and a call
through an old name is refused like any unknown tool.

### Old settings files: `[Compatibility] LegacySettings=enabled`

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
- `./console ext:expmcp:status -s <siteaccess>`, under "Compatibility with
  ezmcp 0.2.0";
- the dashboard (Setup > MCP), as a warning listing every setting and file.

The administration's Settings view resolves `expmcp.ini` file by file; values
taken from `ezmcp.ini` are listed above the table as a warning.

With `LegacySettings=disabled` the `ezmcp.ini` files are ignored.

### Old entry point: `legacy/ezmcp/bin/php/ezmcp_server.php`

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
through it. `./console ext:ezmcp:ezmcp_server` keeps working the same way.

## Upgrade steps

1. **Replace the directory.** The two cannot be installed side by side: both carry the
   admin classes `expMcpAdmin`, `expMcpToolCatalog` and the module `mcp`,
   and the extension autoload array keeps only one file per class.
   So move the old copy out of the way:

   ```bash
   mv extension/ezmcp var/tmp/ezmcp-0.2.0            # keep it until the upgrade is verified
   git clone https://github.com/ekked/ezmcp.git extension/expmcp
   cd extension/expmcp && composer install --no-dev && cd -
   ```

   (or copy the vendor directory over from the old copy).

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
   ./console ext:expmcp:status -s <siteaccess>
   ./console ext:expmcp:selftest -s <siteaccess>
   ```

   The status shows which settings still come from `ezmcp.ini`. The
   self-test checks the old tool names too.

## Moving over completely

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
