# Cronjobs

expmcp ships one cronjob part, `mcp`, for housekeeping. It is a part of its
own, so it runs only when you ask for it; nothing is added to the default
cronjob part.

```ini
# extension/expmcp/settings/cronjob.ini.append.php
[CronjobSettings]
ExtensionDirectories[]=expmcp

[CronjobPart-mcp]
Scripts[]=mcp_log_rotate.php
Scripts[]=mcp_prune.php
Scripts[]=mcp_selftest.php
```

| Script | Does | Settings |
|---|---|---|
| `mcp_log_rotate.php` | Rotates `var/log/expmcp.log` once it reaches `RotateSize`, keeping `RotateKeep` copies; creates a new empty log writable for every user | `[LogSettings] RotateSize`, `RotateKeep` |
| `mcp_prune.php` | Removes files a killed admin request left in `<var dir>/mcp/`, older than `PruneAge` | `[AdminSettings] PruneAge` |
| `mcp_selftest.php` | Runs the self-test (the protocol probe, read-only) and stores the result for the dashboard; a failure is printed as an error and written to the debug log | `[AdminSettings] CronSelfTestSiteAccess`, `SelfTestTimeout` |

## Running it

Run it with a siteaccess **where expmcp is active**, because the part is
defined in the extension's own settings:

```bash
php runcronjobs.php -s <siteaccess> mcp
```

```
Running cronjob part 'mcp'
Running extension/expmcp/cronjobs/mcp_log_rotate.php at: 10/11/2026 05:35 am
expmcp log var/log/expmcp.log (63.9 KB): not rotated, below RotateSize
Completing extension/expmcp/cronjobs/mcp_log_rotate.php at: 10/11/2026 05:35 am
Elapsed time: 00:00:00

Running extension/expmcp/cronjobs/mcp_prune.php at: 10/11/2026 05:35 am
expmcp state var/site/mcp: 0 stale file(s) removed, 5 kept
Completing extension/expmcp/cronjobs/mcp_prune.php at: 10/11/2026 05:35 am
Elapsed time: 00:00:00

Running extension/expmcp/cronjobs/mcp_selftest.php at: 10/11/2026 05:35 am
expmcp self-test on admin: passed, 42 ok, 0 failed, 0 skipped, 2.3 s
Completing extension/expmcp/cronjobs/mcp_selftest.php at: 10/11/2026 05:35 am
Elapsed time: 00:00:02
```

On an installation with the root `./console`, the part is also listed as
`cron:mcp`.

Which siteaccess the self-test checks: `[AdminSettings] CronSelfTestSiteAccess`
if set; otherwise the siteaccess `runcronjobs.php` runs with, when it is on
the allowlist; otherwise the first allowed one. With no allowed siteaccess
the self-test is skipped with a warning.

## Scheduling

Hourly is enough. Run it as the user that owns the installation (the web
server's user), so the log and the state files stay writable for both the
web server and the command line:

```cron
# m  h  dom mon dow  command
17   *  *   *   *    cd /path/to/exponential && nice -n 15 php runcronjobs.php -q -s <siteaccess> mcp
```

`-q` suppresses the progress lines; a failed self-test is still printed (as
an error), so cron mails it.

The same jobs can be run one at a time from the command line:
`ext:expmcp:log-rotate`, `ext:expmcp:prune` and `ext:expmcp:selftest` (see
[cli.md](cli.md)).
