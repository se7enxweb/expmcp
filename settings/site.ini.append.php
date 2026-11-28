<?php /* #?ini charset="utf-8"?

# The admin module "mcp" follows the interface language.
[RegionalSettings]
TranslationExtensions[]=expmcp

# Issuing, rotating and revoking an agent token asks "Verify it's you" first,
# on kernels that have it; elsewhere the token page asks for the password.
[ReauthSettings]
Groups[]=mcp

[ReauthGroup_mcp]
Enabled=true
Rules[]
Rules[]=mcp/tokens CreateButton RotateButton RevokeButton

# The MCP endpoint (mcp/endpoint) answers programs, not people: the bearer
# token of an agent is the permission, so the kernel neither asks for a
# policy nor redirects to the login page. A siteaccess that resets
# AnonymousAccessList[] in its own settings must list the view again.
[RoleSettings]
PolicyOmitList[]=mcp/endpoint

[SiteAccessSettings]
AnonymousAccessList[]=mcp/endpoint

*/ ?>
