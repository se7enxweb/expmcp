<?php /* #?ini charset="utf-8"?

# The registries of the MCP server, counted and checked by the extension point survey
# (Setup > RAD tools > Extension point survey, setup/radsurvey/(show)/registries). What a block holds is
# described in settings/rad.ini of the kernel; doc/architecture.md "Registries in the extension point survey".

[RegistrySettings]
Registries[]=expmcp_tools
Registries[]=expmcp_bridge_tools
Registries[]=expmcp_profiles
Registries[]=expmcp_profile_tools
Registries[]=expmcp_allowlists

[Registry_expmcp_tools]
Title=MCP tools
Description=The native tools the server registers (expMcpServerFactory), each a class extending expMcpToolBase. The generated tools exp_svc_* are the remote services of expservices and are counted there.
Doc=extension/expmcp/doc/tools.md
TranslationContext=extension/expmcp/rad
List=expMcpToolCatalog::nativeClasses
Implements=expMcpToolBase

[Registry_expmcp_bridge_tools]
Title=MCP tools of the in-process bridge
Description=The tools expMcpBridge runs as the signed-in user (expMcpBridge::TOOL_CLASSES); they are tools of the server, so not added again.
Doc=extension/expmcp/doc/bridge.md
TranslationContext=extension/expmcp/rad
List=expMcpBridge::tools
Implements=expMcpToolBase
InTotal=disabled

[Registry_expmcp_profiles]
Title=MCP tool profiles
Description=The tool sets a server can be started with (expmcp.ini [ToolProfile_<name>]).
Doc=extension/expmcp/doc/profiles.md
TranslationContext=extension/expmcp/rad
Ini=expmcp.ini
Section=ToolProfile_*
Entries[Description]=name

[Registry_expmcp_profile_tools]
Title=MCP tools named by the profiles
Description=Every tool a profile names (expmcp.ini [ToolProfile_<name>] Tools[]), each one the server registers; they are tools of the server, so not added again.
Doc=extension/expmcp/doc/profiles.md
TranslationContext=extension/expmcp/rad
Ini=expmcp.ini
Section=ToolProfile_*
Entries[Tools]=in:expMcpToolCatalog::nativeClasses
InTotal=disabled

[Registry_expmcp_allowlists]
Title=MCP allowlists
Description=The siteaccesses, service domains, write services and native server functions the server may reach (expmcp.ini [Security] and [Services]); settings, not points, so not added to the total.
Doc=extension/expmcp/doc/security.md
TranslationContext=extension/expmcp/rad
Ini=expmcp.ini
Sections[]
Sections[]=Security
Sections[]=Services
Entries[AllowedSiteAccesses]=name
Entries[AllowedReadDomains]=name
Entries[AllowedWriteServices]=name
Entries[AllowedNativeFunctions]=name
InTotal=disabled

*/ ?>
