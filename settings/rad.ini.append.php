<?php /* #?ini charset="utf-8"?

# The registries of the MCP server, counted and checked by the extension point survey
# (Setup > RAD tools > Extension point survey, setup/radsurvey/(show)/registries). What a block holds is
# described in settings/rad.ini of the kernel; doc/architecture.md "Registries in the extension point survey".
# A kernel without the survey ignores this file.

[RegistrySettings]
Registries[]=expmcp_tools
Registries[]=expmcp_profiles
Registries[]=expmcp_profile_tools

[Registry_expmcp_tools]
Title=MCP tools
Description=The native tools of the MCP server (expMcpToolTable::TOOLS), each a class extending expMcpToolBase. The generated service tools are not listed.
Doc=extension/expmcp/doc/tools.md
TranslationContext=extension/mcp/rad
List=expMcpToolTable::TOOLS
Implements=expMcpToolBase

[Registry_expmcp_profiles]
Title=MCP tool profiles
Description=The tool profiles a server can register (expmcp.ini [ToolProfile_<name>]), expmcp's own and every extension's.
Doc=extension/expmcp/doc/profiles.md
TranslationContext=extension/mcp/rad
Ini=expmcp.ini
Section=ToolProfile_*
Entries[Description]=name

[Registry_expmcp_profile_tools]
Title=Tools named by MCP tool profiles
Description=Every tool a profile lists in Tools[], checked to be a native tool; generated service tools are listed unchecked. Refers to the tools, so not added again.
Doc=extension/expmcp/doc/profiles.md
TranslationContext=extension/mcp/rad
Ini=expmcp.ini
Section=ToolProfile_*
Entries[Tools]=in:expMcpToolTable::profileToolNames
InTotal=disabled

*/ ?>
