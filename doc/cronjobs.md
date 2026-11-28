# Cronjobs

expmcp ships one cronjob part, `mcp`, for housekeeping. It is a part of its
own, so it runs only when you ask for it; nothing is added to the default
cronjob part. **It is optional.** The server rotates its log itself on write,
as `eZLog` does, and removes its temporary files where they arise; the part
only adds a periodic self-test for the dashboard, a safety net for files a
killed process left behind, the expiry of dataset export runs and the
removal of expired web endpoint sessions. Once a day
is plenty.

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
| `mcp_log_rotate.php` | Rotates `var/log/expmcp.log` once it reaches `RotateSize`, keeping `RotateKeep` copies. The logger does the same on every write; this catches a log that grew while nothing was written through the server | `[LogSettings] RotateSize`, `RotateKeep` |
| `mcp_prune.php` | Removes files a killed process left in `var/mcp/` (fixed, under the installation root), older than `PruneAge` (the self-test and the state writes delete theirs themselves, also when the request dies). Then removes dataset export runs (`<VarDir>/expmcp/dataset/<run_id>/`) and their packages older than `KeepPackagesHours`, in the var directory of every siteaccess of the installation (`AvailableSiteAccessList[]` and the current one, each with its own `[Dataset]` settings); runs in progress and packages placed in `PackageDir` for an import are left alone ([dataset.md](dataset.md)). Last, deletes expired web endpoint sessions of every token from the table `expmcp_session` in the database of the siteaccess it runs with (skipped, with a note, while the table is not installed); run it once per database | `[AdminSettings] PruneAge`, `[Dataset] KeepPackagesHours`, `PackageDir` |
| `mcp_selftest.php` | Runs the self-test (the protocol probe, read-only) and stores the result for the dashboard; a failure is printed as an error and written to the debug log | `[AdminSettings] CronSelfTestSiteAccess`, `SelfTestTimeout` |

## Running it

Run it with a siteaccess **where expmcp is active**, because the part is
defined in the extension's own settings:

```bash
php runcronjobs.php -s <siteaccess> mcp
```

```
Using extension siteaccess exponential_admin for cronjob
Running cronjob part 'mcp'
Running extension/expmcp/cronjobs/mcp_log_rotate.php at: 12.10.2026 12:55
expmcp log var/log/expmcp.log (647.4 KB): not rotated, below RotateSize
Completing extension/expmcp/cronjobs/mcp_log_rotate.php at: 12.10.2026 12:55
Elapsed time: 00:00:00

Running extension/expmcp/cronjobs/mcp_prune.php at: 12.10.2026 12:55
expmcp state var/mcp: 0 stale file(s) removed, 7 kept
expmcp dataset var/<vardir>/expmcp/dataset: 0 expired export run(s) removed
expmcp sessions on exponential_admin: 0 expired session(s) removed
Completing extension/expmcp/cronjobs/mcp_prune.php at: 12.10.2026 12:55
Elapsed time: 00:00:00

Running extension/expmcp/cronjobs/mcp_selftest.php at: 12.10.2026 12:55
expmcp self-test on exponential_admin: passed, 84 ok, 0 failed, 16 skipped, 3.2 s
Completing extension/expmcp/cronjobs/mcp_selftest.php at: 12.10.2026 12:55
Elapsed time: 00:00:03
```

(The date format follows the locale of the siteaccess.)

On an installation with the console script `bin/php/console`, the part is
also listed there as `cron:mcp` (`php bin/php/console list | grep mcp`).

Which siteaccess the self-test checks: `[AdminSettings] CronSelfTestSiteAccess`
if set; otherwise the siteaccess `runcronjobs.php` runs with, when it is on
the allowlist; otherwise the first allowed one. With no allowed siteaccess
the self-test is skipped with a warning.

The dataset expiry works on the var directory of the siteaccess the part runs
with. Every siteaccess has its own; run the part once per siteaccess that
exports datasets (the export and the admin view also expire old runs on their
own whenever they are used).

## Scheduling

The part is **optional**: the server needs no cronjob, and the log rotates
itself on every write. Once a day is enough. Run it as the user that owns the
installation (the web server's user), so the log and the state files stay
writable for both the web server and the command line:

```cron
# m  h  dom mon dow  command
23   4  *   *   *    cd /path/to/exponential && nice -n 15 php runcronjobs.php -q -s <siteaccess> mcp
```

`-q` suppresses the progress lines; a failed self-test is still printed (as
an error), so cron mails it.

The same jobs can be run one at a time from the command line:
`ext:expmcp:log-rotate`, `ext:expmcp:prune` and `ext:expmcp:selftest` (see
[cli.md](cli.md)).
