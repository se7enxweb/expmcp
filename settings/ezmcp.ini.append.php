<?php /* #?ini charset="utf-8"?

[ServerSettings]
# Reported to the MCP client during the initialize handshake.
Name=exponential-ezmcp
Version=0.1.0

# Wie lange eine Sitzung gilt, in Sekunden. Vorgabe 30 Tage.
#
# Die Bibliothek (php-mcp/server 3.3.0) laesst eine Sitzung nach einer Stunde
# verfallen. Beim stdio-Transport ist das sinnlos -- ein Client, eine
# Prozesslebensdauer -- und es bringt den Server um: nach dem Verfall
# beantwortet er die naechste Notification ueber einen Fehlerpfad, der keine
# leere Kennung annimmt, und stirbt an einem TypeError. Nachgemessen am
# 2026-09-08 in var/log/ezmcp.log. Begruendung ausfuehrlich an
# ezmcpServerFactory::sessionTtl().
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
# installation, not of ezmcp. Fill the list where the installation is
# configured — settings/override/ezmcp.ini.append.php, or an environment
# extension. See README.md, step 5.
AllowedSiteAccesses[]

# eZ user that write tools act as. Write operations go through the regular
# eZUser/eZRole policy check under this account — ezmcp does not implement a
# permission model of its own.
WriteUserLogin=

[LogSettings]
# All logging goes to this file. Nothing may ever be written to stdout while
# the stdio transport is active.
LogFile=var/log/ezmcp.log
LogLevel=info

[ToolSettings]
# Hard ceiling on rows returned by any list-style tool, so a broad query
# cannot flood the agent's context window.
DefaultLimit=25
MaxLimit=200

[RedactionSettings]
# Jede Werkzeug-Antwort laeuft durch ezmcpRedactor (#756): Werte unter Namen,
# die nach Geheimnis aussehen, erscheinen nur als "[redacted: set, n chars]"
# bzw. "[redacted: empty]"; Zugang in URLs, Authorization-Kopfzeilen, Bearer-
# Token, password=/api_key=/token= in Freitext werden zu "[redacted]".
#
# Eingebaut sind die Endungen key, secret, password, passwd, pwd, pass, token,
# credential(s), authorization, passwordhash, salt, passphrase, cookie,
# sessid, dsn — verglichen
# kleingeschrieben und ohne Nicht-Alphanumerisches, also trifft "key" auch
# ApiKey, APIKey, api_key, X-Api-Key. Liste und Ausnahmen:
# ezmcpRedactor::SECRET_NAME_SUFFIXES / NON_SECRET_NAMES.
#
# Hier laesst sich die Liste nur VERLAENGERN, etwa fuer einen Namen, der ein
# Geheimnis traegt und auf nichts davon endet:
#   AdditionalSecretNames[]=Pepper
# Ausnehmen oder abschalten laesst sich nichts, weder hier noch per
# Werkzeug-Parameter. Wer einen Wert braucht, liest die INI auf der Platte.
AdditionalSecretNames[]

*/ ?>
