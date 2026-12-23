<?php /* #?ini charset="utf-8"?

# Setup > MCP: the dashboard of the MCP server, shown only to a user with the
# policy mcp/dashboard (the Administrator role holds every policy). In admin4's
# grouped Setup menu it stands in the group "AI" (Groups[]=ai), not under "More".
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
