<?php /* #?ini charset="utf-8"?

# Setup > MCP: the dashboard of the MCP server, shown only to a user with the
# policy mcp/dashboard (the Administrator role holds every policy).
#
# admin4 draws the Setup menu in groups ([Leftmenu_setup] Groups[] of the
# kernel's settings/menu.ini); a link in no group shows under "More". The
# kernel's group "ai" holds the links of extensions, and an extension adds its
# own with GroupLinks_<group>[]=<key>, so the MCP link stands there. A kernel
# or design without groups does not read the setting.
[Leftmenu_setup]
Links[mcp]=mcp/dashboard
LinkNames[mcp]=MCP
PolicyList_mcp[]=mcp/dashboard
GroupLinks_ai[]=mcp
# The write-ahead audit trail, only with the policy mcp/audit.
Links[mcp_audit]=mcp/audit
LinkNames[mcp_audit]=MCP audit
PolicyList_mcp_audit[]=mcp/audit
GroupLinks_ai[]=mcp_audit

*/ ?>
