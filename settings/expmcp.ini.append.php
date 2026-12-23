<?php /* #?ini charset="utf-8"?

[ServerSettings]
# Reported to the MCP client during the initialize handshake.
Name=exponential-expmcp
Version=8.2.2

# How long an idle session of the stdio transport lives, in seconds.
# Default 30 days.
#
# The SDK's own default is one hour. With the stdio transport that makes no
# sense -- one client for the lifetime of the process, which never
# initializes again -- and after an idle hour every call would be refused
# with "Session not found or has expired." See
# expMcpServerFactory::sessionTtl(). The HTTP transport has its own value,
# [TransportSettings] HttpSessionTtlSeconds.
SessionTtlSeconds=2592000

# How many tools one tools/list answer carries. Clients that follow the
# nextCursor of the answer get every tool either way; some do not, and stop
# after the first page. The SDK's own default is 50, below what the profile
# "all" registers.
ListPageSize=1000

[TransportSettings]
# Default transport when --transport is not given: stdio | http
DefaultTransport=stdio

# Streamable HTTP transport. Off unless AllowHttp=true: the SDK's HTTP
# endpoint authenticates nobody by itself. With it on, the server refuses requests whose Host header names another host
# than AllowedHosts[] (DNS rebinding), requests with an Origin header that
# is not on AllowedOrigins[] (web pages in a browser), and with HttpToken
# set every request without "Authorization: Bearer <token>".
# Writes over HTTP need [Security] AllowHttpWrite and a per-agent token.
AllowHttp=false
# Host names accepted in the Host header (without port).
AllowedHosts[]
AllowedHosts[]=localhost
AllowedHosts[]=127.0.0.1
AllowedHosts[]=[::1]
# Browser origins that may call the server, each in full: scheme, host and
# port ("http://localhost:3000"). Empty (the default): every request that
# carries an Origin header is refused, CORS preflights included. MCP
# clients outside a browser send no Origin and are not affected. A port
# matters: any web application on localhost is a different origin.
AllowedOrigins[]
# DEPRECATED, read-only. Shared secret for the HTTP transport: a caller that
# presents it can use the read tools, never a write tool, and runs as no
# particular user. Prefer per-agent tokens (see [TokenSettings] and
# doc/security.md, "Agent tokens"), which are checked against the user table
# and open writes over HTTP. Empty: no shared token is asked for. If set, put
# it in settings/override or a secrets extension, not here.
HttpToken=
# A request that sends no token at all, while HttpToken is empty, is refused
# (401). true admits it as a legacy caller with the read tools: then every
# process on the machine can call them. Only for a single-user workstation.
AllowAnonymousHttp=false

# The MCP specification prohibits binding 0.0.0.0.
# For remote access, keep this on loopback and put a reverse proxy in front
# that terminates TLS and performs authentication. See README.md.
Host=127.0.0.1
Port=8080
Path=/mcp

# How long an idle HTTP session lives, in seconds (at least 60). Several
# clients initialize over HTTP, each leaving a session in the server's
# memory; a client whose session expired initializes again.
HttpSessionTtlSeconds=3600

[HttpEndpoint]
# The MCP endpoint inside the web stack: the module view mcp/endpoint,
# reachable as /<siteaccess>/mcp/endpoint (a global URL alias "mcp" ->
# "mcp/endpoint" gives /mcp). It needs no listener process. Every request
# carries its own per-agent bearer token ("expmcp_..."); the shared
# [TransportSettings] HttpToken is never accepted, and nor is a request
# without a token. The siteaccess must also be on [Security]
# AllowedSiteAccesses. Switch it on per siteaccess in the installation's own
# settings (override or siteaccess expmcp.ini.append.php), not here.
Enabled=false
# Host names accepted in the Host header (without port). Empty refuses
# every host: list the public host names of the siteaccess.
AllowedHosts[]
# Origins (scheme://host[:port]) accepted from browsers. Empty refuses every
# request that sends an Origin header; programs do not send one.
AllowedOrigins[]
# How long an idle MCP session of the endpoint lives, in seconds. Sessions
# are stored in the database, each bound to the token that opened it.
SessionTtlSeconds=3600
# Largest request body in bytes; a larger one is answered with 413.
MaxBodyBytes=4194304
# Tool profile of the endpoint ([ToolProfile_<name>]); empty = [Tools] Profile.
Profile=

[Security]
# Master switch for write-capable tools. BOTH this setting and the
# --allow-write command line flag must be set before any write tool is
# registered. A single accidentally committed INI is therefore not enough.
AllowWrite=false
# Opens write tools over the HTTP transport, in addition to AllowWrite, for
# callers with a per-agent token only; shared-token callers never write.
# The --allow-write flag is not used over HTTP.
AllowHttpWrite=false

# Siteaccesses this server may touch at all, including read-only. Empty list
# means "deny everything" — this is deliberately fail-closed.
#
# The extension default stays empty on purpose: the names are a property of the
# installation, not of expmcp. Fill the list where the installation is
# configured — settings/override/expmcp.ini.append.php, or an environment
# extension. See README.md, step 5.
AllowedSiteAccesses[]

# User account that write tools act as. Write operations go through the regular
# eZUser/eZRole policy check under this account — expmcp does not implement a
# permission model of its own.
WriteUserLogin=

# exp_role_write changes who may do what, which is the most sensitive write
# there is. Even with the write gate open the tool refuses every action
# until this is true, and it never changes the write account's own roles.
AllowRoleWrite=false

[TokenSettings]
# Per-agent tokens. Lifetime in days when none is given at creation,
# and the longest lifetime a token may be created with.
DefaultLifetimeDays=90
MaxLifetimeDays=365
# A token's last use is written at most once per this many seconds.
LastUsedInterval=60

[LogSettings]
# All logging goes to this file. Nothing may ever be written to stdout while
# the stdio transport is active.
LogFile=var/log/expmcp.log
LogLevel=info

# Rotation on write by the server itself (as eZLog does), and on demand by the
# cronjob part "mcp" and ext:expmcp:log-rotate: expmcp.log
# becomes expmcp.log.1 once it reaches RotateSize bytes (0 disables it), and
# RotateKeep copies are kept.
RotateSize=10485760
RotateKeep=5

[ToolSettings]
# Hard ceiling on rows returned by any list-style tool, so a broad query
# cannot flood the agent's context window.
DefaultLimit=25
MaxLimit=200

# exp_render: at most this many bytes of rendered output are returned.
RenderMaxBytes=20000
# exp_cache_info and exp_system_check: at most this many files are counted
# or hashed per call; the answer says "truncated" when the limit was hit.
ScanMaxFiles=20000
# exp_solr_query: at most this many bytes of a Solr answer are kept
# (unset: 60000; 0: no limit of the tool's own, ResponseMaxBytes still applies).
#SolrMaxResponseBytes=60000
# exp_index_check and exp_index_write: at most this many Solr documents (or
# facet values) are read per batch and kind; a batch with more says
# "truncated" (unset: 5000).
#IndexSolrMaxRows=5000
# exp_index_write reindex: at most this many objects in one call (unset: 50).
#IndexReindexMax=50

# The most bytes one tool answer may have, for every tool (0: no limit).
# Answers are compact JSON; a larger one keeps as many rows of its biggest
# list as fit and says so under "response_truncated". A net under the
# limits of the single tools, so one call cannot fill the context window.
ResponseMaxBytes=100000

# exp_content_write upsert: at most this many items per call ("items").
# A larger batch is refused before anything is written.
ContentWriteMaxItems=50

# exp_content_write prune: at most this many objects go to the trash per
# call. The rest is reported as "deferred" and taken by the next call.
#ContentWritePruneMax=50

# exp_content_write prune: the longest "keep_remote_ids" list accepted (the
# remote ids still in the source). A longer list is refused.
#ContentWritePruneKeepMax=5000

[FileImport]
# File sources of exp_content_write: an ezimage, ezbinaryfile or ezmedia
# attribute value {"source": "<path or URL>", "alt": "...", "filename": "..."},
# and the images of html/markdown text when [RichText] ImageParentNodeID is
# set. Off by default: with both lists empty every source is refused. See
# doc/security.md, "File sources (SSRF)".
#
# Local directories files may be read from, absolute or relative to the
# installation root. A path is compared after resolving links and "..", so
# a symlink pointing out of the directory is refused; regular files only.
AllowedDirectories[]
# Hosts files may be downloaded from (http and https, ports 80 and 443):
# "media.example.org" exactly, or "*.example.org" for every subdomain (not
# example.org itself). Every address a host resolves to must be public --
# private, loopback, link-local, multicast and reserved ranges are refused,
# IPv4 inside IPv6 included -- and the connection is pinned to the checked
# address. Redirects (at most 3) are checked like the first request.
AllowedHosts[]
# Largest file in bytes, enforced while reading (unset: 20971520 = 20 MB).
#MaxBytes=20971520
# Seconds one download may take (unset: 20).
#TimeoutSeconds=20
# MIME types accepted per target, sniffed from the content (never the file
# name or a Content-Type header). Unset: the defaults in
# doc/configuration.md (images: jpeg, png, gif, webp; SVG and HTML never).
#AllowedImageMimeTypes[]
#AllowedFileMimeTypes[]
#AllowedMediaMimeTypes[]

[RichText]
# Largest html/markdown text exp_content_write converts for one attribute,
# in bytes (unset: 1048576). A larger one is refused before it is parsed.
#MaxInputBytes=1048576
# Images in html/markdown given to exp_content_write. Empty (the default): an
# image that is no ezobject://ID / eznode://ID becomes a link to its URL,
# with a warning. Set to a node id: an image whose source [FileImport]
# allows becomes an object of ImageClass below this node (the write account
# needs content/create there) and is embedded; the same file is stored once
# (remote id expmcp-img-<sha1>) and reused after that.
#ImageParentNodeID=
# The class of those objects: its first ezimage attribute takes the file,
# its "name" (or first ezstring) attribute the alt text or file name.
#ImageClass=image

[Tools]
# The tool profile this server registers: one of the [ToolProfile_<name>]
# blocks below. The server's --profile=<name> option overrides it. A tool is
# registered when the profile names it (Tools[]) or matches it (Patterns[],
# shell patterns), or Enabled[] adds it -- and never when Disabled[] names or
# matches it. Write tools additionally need the write gate, the generated
# service tools [Services] Enabled. See doc/profiles.md.
Profile=core

# Names or patterns added to any profile.
Enabled[]

# Names or patterns never registered, whatever the profile says.
# exp_render is off until it is chosen: rendering a node fills the view
# cache and runs template code with side effects (view counters, cache
# blocks), see doc/tools.md.
# exp_dataset_export is off until it is chosen as well: it reads the whole
# selection of a rule file and writes a package file, see doc/dataset.md.
Disabled[]
Disabled[]=exp_render
Disabled[]=exp_dataset_export

[ToolProfile_core]
Description=The tools of 0.2.0 and the read-only tools of tier 1: content, configuration, templates, classes, users, URLs, access, modules, extensions, caches and search. Fits clients that accept about 40 tools.
Tools[]
Tools[]=exp_system_info
Tools[]=exp_ini_resolve
Tools[]=exp_template_resolve
Tools[]=exp_class_list
Tools[]=exp_class_describe
Tools[]=exp_content_query
Tools[]=exp_content_get
Tools[]=exp_fetch
Tools[]=exp_solr_query
Tools[]=exp_log_tail
Tools[]=exp_role_describe
Tools[]=exp_trash
Tools[]=exp_trash_write
Tools[]=exp_user_get
Tools[]=exp_content_write
Tools[]=exp_cache_clear
Tools[]=exp_autoload_regen
Tools[]=exp_class_write
Tools[]=exp_user_write
Tools[]=exp_content_versions
Tools[]=exp_content_relations
Tools[]=exp_url
Tools[]=exp_content_meta
Tools[]=exp_siteaccess
Tools[]=exp_access_check
Tools[]=exp_module
Tools[]=exp_extension
Tools[]=exp_cache_info
Tools[]=exp_search
Tools[]=exp_index_check
Patterns[]

[ToolProfile_content]
Description=Content work: the native content, location, URL and metadata tools with their write tools, the search index check and repair, the workflow instance tools (read, and firing or voting on a transition), and the generated services of the domains node, object, version, urlalias, location, relation and translation.
Tools[]
Tools[]=exp_system_info
Tools[]=exp_class_list
Tools[]=exp_class_describe
Tools[]=exp_content_query
Tools[]=exp_content_get
Tools[]=exp_content_versions
Tools[]=exp_content_relations
Tools[]=exp_content_meta
Tools[]=exp_url
Tools[]=exp_search
Tools[]=exp_solr_query
Tools[]=exp_trash
Tools[]=exp_trash_write
Tools[]=exp_media
Tools[]=exp_access_check
Tools[]=exp_content_job
Tools[]=exp_content_job_write
Tools[]=exp_content_write
Tools[]=exp_location_write
Tools[]=exp_content_meta_write
Tools[]=exp_url_write
Tools[]=exp_index_check
Tools[]=exp_index_write
Tools[]=exp_workflow_instance
Tools[]=exp_workflow_instance_write
Patterns[]
Patterns[]=exp_svc_node_*
Patterns[]=exp_svc_object_*
Patterns[]=exp_svc_version_*
Patterns[]=exp_svc_urlalias_*
Patterns[]=exp_svc_location_*
Patterns[]=exp_svc_relation_*
Patterns[]=exp_svc_translation_*

[ToolProfile_users]
Description=Accounts, groups, roles and policies: the native user and role tools, access checks, the audit trail, and the generated services of the domains user, usergroup, role, policy and sessionadmin.
Tools[]
Tools[]=exp_system_info
Tools[]=exp_user_get
Tools[]=exp_user_write
Tools[]=exp_role_describe
Tools[]=exp_role_write
Tools[]=exp_access_check
Tools[]=exp_audit
Tools[]=exp_module
Patterns[]
Patterns[]=exp_svc_user_*
Patterns[]=exp_svc_usergroup_*
Patterns[]=exp_svc_role_*
Patterns[]=exp_svc_policy_*
Patterns[]=exp_svc_sessionadmin_*

[ToolProfile_system]
Description=Running the installation: configuration, templates, modules, extensions, caches, cronjobs, workflows, schema and system checks, sections and object states, dataset export and import, the search index check and repair, and the generated services of the domains system, cache, cronjob, ini, extension, package and workflow.
Tools[]
Tools[]=exp_system_info
Tools[]=exp_ini_resolve
Tools[]=exp_template_resolve
Tools[]=exp_template_inspect
Tools[]=exp_render
Tools[]=exp_fetch
Tools[]=exp_log_tail
Tools[]=exp_module
Tools[]=exp_extension
Tools[]=exp_siteaccess
Tools[]=exp_cache_info
Tools[]=exp_cache_clear
Tools[]=exp_autoload_regen
Tools[]=exp_cronjob
Tools[]=exp_catalog
Tools[]=exp_db_schema
Tools[]=exp_system_check
Tools[]=exp_workflow
Tools[]=exp_inventory
Tools[]=exp_dataset_export
Tools[]=exp_dataset_inspect
Tools[]=exp_dataset_import
Tools[]=exp_section_write
Tools[]=exp_state_write
Tools[]=exp_index_check
Tools[]=exp_index_write
Patterns[]
Patterns[]=exp_svc_system_*
Patterns[]=exp_svc_cache_*
Patterns[]=exp_svc_cronjob_*
Patterns[]=exp_svc_ini_*
Patterns[]=exp_svc_extension_*
Patterns[]=exp_svc_package_*
Patterns[]=exp_svc_workflow_*

[ToolProfile_shop]
Description=The shop: orders, products, currencies and VAT (customer data redacted), information collections, and the generated services of the commerce domains.
Tools[]
Tools[]=exp_system_info
Tools[]=exp_commerce
Tools[]=exp_info_collection
Tools[]=exp_class_list
Tools[]=exp_content_query
Tools[]=exp_content_get
Patterns[]
Patterns[]=exp_svc_order_*
Patterns[]=exp_svc_product_*
Patterns[]=exp_svc_basket_*
Patterns[]=exp_svc_currency_*
Patterns[]=exp_svc_vat_*
Patterns[]=exp_svc_discount_*
Patterns[]=exp_svc_payment_*
Patterns[]=exp_svc_shipping_*
Patterns[]=exp_svc_wishlist_*

[ToolProfile_services]
Description=The expservices bridge: exp_service and exp_service_write, and one generated tool per service (exp_svc_<domain>_<method>). Needs [Services] Enabled=true.
Tools[]
Tools[]=exp_system_info
Tools[]=exp_service
Tools[]=exp_service_write
Patterns[]
Patterns[]=exp_svc_*

[ToolProfile_all]
Description=Every tool that exists on this server: all native tools and every generated service tool. Several hundred tools; for clients without a tool cap.
Tools[]
Patterns[]
Patterns[]=*

[Services]
# The bridge to the remote services of expservices (ezjscore/call/exp<domain>
# ::<method>): the tools exp_service and exp_service_write, and one generated
# tool per service, exp_svc_<domain>_<method>. Off by default. Used only
# where the extension expservices is active; see doc/services.md.
Enabled=false

# The account the read services, exp_search and exp_service run as: each
# service's own access check and the ezjscore/call policy are checked for
# it, exactly as for a person calling the web route. Empty: the anonymous
# user, which sees what a visitor sees.
ServiceUserLogin=

# Domains whose read services are reachable (shell patterns, e.g. node,
# url*). * = every domain.
AllowedReadDomains[]
AllowedReadDomains[]=*

# Write services that may be called, as <domain>::<method> (patterns
# allowed, e.g. node::setPriority, tags::*) or as the generated tool name.
# Empty denies every write service. They run as [Security] WriteUserLogin,
# and only on a server whose write gate is open.
AllowedWriteServices[]

# Native ezjscore server functions exp_service may call, as
# <class>::<function> (e.g. ezjsc::time). They read the web request itself
# and may write, so each one is a decision, and they run only behind the
# write gate; empty allows none.
AllowedNativeFunctions[]

[Dataset]
# Export, anonymization and import of a dataset (exp_dataset_export,
# exp_dataset_inspect, exp_dataset_import, the admin view mcp/dataset and
# bin/php/dataset_*.php). See doc/dataset.md.
#
# The export reads everything a rule file selects and writes an anonymized
# package. Off until this is true; the admin view and the tool also need the
# policy mcp/dataset_export, the tool additionally has to be removed from
# [Tools] Disabled[]. A package with leak findings is never built by the
# admin view or the tool; the rule file can dismiss single false positives
# ([Anonymize] LeakAllow[]), and the only global override is
# bin/php/dataset_export.php --allow-findings on the shell.
AllowExport=false

# The import creates languages, sections, states, classes, content, roles
# and accounts. Off until this is true; the tool also needs the write gate,
# a write account with full access (every module, every function) and, for
# step 5 (roles and policies), [Security] AllowRoleWrite=true.
AllowImport=false

# Rule files the admin view and exp_dataset_export may use, as paths relative
# to the installation root (or absolute). Nothing else can be chosen, so no
# caller can make the export read an arbitrary file. The CLI takes any path.
RuleFiles[]

# Where packages are written and where exp_dataset_inspect/import read them.
# Empty: <VarDir>/expmcp/dataset/packages. Relative paths start at the
# installation root. The export writes a deny file (.htaccess, index.html)
# into it and into the run directory, in case it lies below the document
# root.
PackageDir=

# Finished packages are deleted after this many hours. The cronjob part
# "mcp" and dataset_export.php prune the var directory of every siteaccess.
KeepPackagesHours=24

# How long one request of the admin view and one call of a dataset tool may
# work before it answers with a run_id to continue with.
WebSliceSeconds=20
ToolSliceSeconds=25

# Above this many objects exp_dataset_import recommends the CLI instead.
ToolMaxObjects=500

[Privacy]
# Personal data (e-mail addresses, IP addresses, user agents, names and
# addresses of customers, ...) in the answers of exp_audit, exp_commerce,
# exp_info_collection, exp_inventory and of every service tool is replaced
# by "[redacted]". false shows it to the AI client as it is stored.
RedactPersonalData=true

[Audit]
# Every call of a write tool is recorded in the table expmcp_audit before it
# runs ("started") and after it ("done" or "failed").
# true = a write whose started entry cannot be written (table missing,
# database error) is refused and not run. false = it runs unrecorded, with an
# error in the log.
RequireAuditStore=true
# Stored arguments and outcomes longer than this (bytes of JSON) are cut to
# {"truncated":true,"bytes":n,"head":"..."}.
MaxArgumentBytes=8192
# At most this many refused sign-ins are recorded per minute.
MaxAuthFailedPerMinute=60
# Entries older than this many days are removed when the audit is pruned.
RetentionDays=365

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
# naming the new tool, and is logged. disabled (the default) = only
# the exp_* names exist; enable it while clients still call the old names.
LegacyToolNames=disabled
# enabled = settings found in ezmcp.ini files (settings/override, siteaccess
# directories, settings extensions) are applied where expmcp.ini does not set
# the value itself; the server log, ext:expmcp:status and the dashboard name
# every value taken this way. disabled = ezmcp.ini files are ignored.
LegacySettings=enabled

[RedactionSettings]
# Every tool answer goes through expMcpRedactor: values under names that look
# like a secret appear only as "[redacted: set, n chars]" or
# "[redacted: empty]"; credentials in URLs, Authorization headers, bearer
# tokens, password=/api_key=/token= in free text become "[redacted]".
#
# Built in are the endings key, secret, password, passwd, pwd, pass, token,
# credential(s), authorization, passwordhash, salt, passphrase, cookie,
# sessid, dsn — compared lower-cased and without non-alphanumeric
# characters, so "key" also matches ApiKey, APIKey, api_key, X-Api-Key. List
# and exceptions: expMcpRedactor::SECRET_NAME_SUFFIXES / NON_SECRET_NAMES.
#
# Here the list can only be EXTENDED, e.g. for a name that carries a secret
# and ends in none of these:
#   AdditionalSecretNames[]=Pepper
# Nothing can be exempted or switched off, neither here nor by a tool
# parameter. Whoever needs a value reads the INI on disk.
AdditionalSecretNames[]

*/ ?>
