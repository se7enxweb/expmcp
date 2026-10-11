<?php /* #?ini charset="utf-8"?

[ServerSettings]
# Reported to the MCP client during the initialize handshake.
Name=exponential-expmcp
Version=0.2.0

# Wie lange eine Sitzung gilt, in Sekunden. Vorgabe 30 Tage.
#
# Die Bibliothek (php-mcp/server 3.3.0) laesst eine Sitzung nach einer Stunde
# verfallen. Beim stdio-Transport ist das sinnlos -- ein Client, eine
# Prozesslebensdauer -- und es bringt den Server um: nach dem Verfall
# beantwortet er die naechste Notification ueber einen Fehlerpfad, der keine
# leere Kennung annimmt, und stirbt an einem TypeError. Nachgemessen am
# 2026-09-08 in var/log/expmcp.log. Begruendung ausfuehrlich an
# expMcpServerFactory::sessionTtl().
#
# Beim HTTP-Transport melden sich mehrere Clients an; dort ist ein kleinerer
# Wert richtig (die Vorgabe der Bibliothek waeren 3600).
SessionTtlSeconds=2592000

[TransportSettings]
# Default transport when --transport is not given: stdio | http
DefaultTransport=stdio

# Streamable HTTP transport. The MCP specification prohibits binding 0.0.0.0.
# For remote access, keep this on loopback and put a reverse proxy in front
# that terminates TLS and performs authentication. See README.md.
Host=127.0.0.1
Port=8080
Path=/mcp

# true  = plain JSON responses (simplest, proxy-friendly)
# false = Server-Sent Events (needs "proxy_buffering off" in nginx)
EnableJsonResponse=true

# true = no server-side session state; every request stands alone.
Stateless=false

[Security]
# Master switch for write-capable tools. BOTH this setting and the
# --allow-write command line flag must be set before any write tool is
# registered. A single accidentally committed INI is therefore not enough.
AllowWrite=false

# Siteaccesses this server may touch at all, including read-only. Empty list
# means "deny everything" — this is deliberately fail-closed.
#
# The extension default stays empty on purpose: the names are a property of the
# installation, not of expmcp. Fill the list where the installation is
# configured — settings/override/expmcp.ini.append.php, or an environment
# extension. See README.md, step 5.
AllowedSiteAccesses[]

# eZ user that write tools act as. Write operations go through the regular
# eZUser/eZRole policy check under this account — expmcp does not implement a
# permission model of its own.
WriteUserLogin=

[LogSettings]
# All logging goes to this file. Nothing may ever be written to stdout while
# the stdio transport is active.
LogFile=var/log/expmcp.log
LogLevel=info

# Rotation by the cronjob part "mcp" and ext:expmcp:log-rotate: expmcp.log
# becomes expmcp.log.1 once it reaches RotateSize bytes (0 disables it), and
# RotateKeep copies are kept.
RotateSize=10485760
RotateKeep=5

[ToolSettings]
# Hard ceiling on rows returned by any list-style tool, so a broad query
# cannot flood the agent's context window.
DefaultLimit=25
MaxLimit=200

[AdminSettings]
# The admin module "mcp" (Setup > MCP). Its console and self-test start the
# real server over stdio, exactly as an AI client does, and never with
# --allow-write.
#
# PHP command line binary used to start the server. "auto" takes the CLI
# binary next to the PHP that serves the request, then /usr/bin/php.
PhpBinary=auto
# Seconds one console run (start, handshake, one tools/call) may take.
ConsoleTimeout=30
# Seconds the self-test (tests/probe_stdio.php) may take.
SelfTestTimeout=120
# Priority the started processes run at (nice -n). 0 runs them unchanged.
Nice=15
# Log view: entries per page, and how much of the end of the log is read.
LogPageSize=50
LogReadBytes=4194304
# Settings view: seconds a resolved expmcp.ini stays cached when no INI file
# changed since.
SettingsCacheTTL=600
# Seconds after which files a killed request left in the state directory
# are removed (cronjob part "mcp", ext:expmcp:prune).
PruneAge=3600
# Siteaccess the periodic self-test (cronjob part "mcp") runs for. Empty: the
# siteaccess runcronjobs.php runs with when it is allowed, else the first
# allowed one.
CronSelfTestSiteAccess=

[Compatibility]
# Up to 0.2.0 the extension was called ezmcp, its tools ez_* and its settings
# file ezmcp.ini. These switches keep an installation and its AI clients
# working through the rename; doc/upgrading.md has the steps to move over.
#
# enabled = every tool is registered a second time under its old name
# (ez_system_info next to exp_system_info), marked deprecated in its
# description; a call through an old name returns the same result plus a note
# naming the new tool, and is logged. disabled = only the exp_* names exist.
LegacyToolNames=enabled
# enabled = settings found in ezmcp.ini files (settings/override, siteaccess
# directories, settings extensions) are applied where expmcp.ini does not set
# the value itself; the server log, ext:expmcp:status and the dashboard name
# every value taken this way. disabled = ezmcp.ini files are ignored.
LegacySettings=enabled

*/ ?>
