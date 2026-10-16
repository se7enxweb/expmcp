<?php /* #?ini charset="utf-8"?

# Example rule file for a dataset export. Neutral values only: copy it,
# rename it and adapt it. Unknown sections and keys are errors.

[Dataset]
Name=demo
Languages[]
Languages[]=eng-GB
Mode=preserve
# Without Seed every run keys its pseudonyms with a secret of its own that
# never leaves the run directory. Seed=<text> makes repeat runs
# byte-identical - and lets anybody who knows it recompute the pseudonyms.
#Seed=
MaxObjects=500
MaxBytes=200M
IncludeAllClasses=false
# random (the default): one random offset of up to a year for the whole run;
# 0d keeps the dates.
ShiftDates=random
OwnerPlaceholder=target-admin

[Seeds]
# Node ids that installation settings point to, read per siteaccess.
IniKey[]=content.ini/NodeSettings/RootNode
IniKey[]=content.ini/NodeSettings/MediaRootNode
SiteAccessList[]
SiteAccessList[]=site
SiteAccessList[]=site_admin
OverrideMatches=enabled
NodeID[]=2
ObjectID[]

[Samples]
SamplesPerClass[*]=2
SamplesPerClass[article]=5
Strategy=random(4711)
SampleSubtree[article]=2
ChildrenPerContainer=10
ExcludeClass[]=user
ExcludeSubtree[]
ExcludeSection[]
RelationDepth=1

[Anonymize]
# Everything is replaced unless it is listed here or its datatype is kept
# by default (booleans, selections, countries; dates are shifted).
Keep[folder/name]=always
Keep[article/title]=seeds-only
Keep[article/intro]=node:2
KeepTypes[]
KeepLinkDomain[]=example.org
DenyList=
DatatypeHandler[ezstring]=expMcpDatasetTextHandler
MaxPdfPages=20
MaxImagePixels=4000000
# Off by default. When on, every path segment is replaced and wildcards are
# kept only where their source lies on the path of a dataset node.
UrlAliases=disabled
Wildcards=disabled
# Single false positives of the leak scan, instead of a global override.
LeakAllow[]
LeakAllowLocation[]
LeakAllowEmailDomain[]

[Table_example_notes]
Mode=copy
Column[]=id
Column[]=owner_id
Column[]=message
Key[]=id
MaxRows=5000
Replace[message]=words
Replace[owner_id]=keep
IdColumn[owner_id]=user

[Table_example_settings]
Mode=synthetic
Row[]={"name":"colour","value":"blue"}

[Import]
DisableWorkflows=true
RunEditHandlers=false
PostImportTruncate[]
# Full-access policies (every module, every function) of package roles are
# left out unless this is true.
AllowFullAccessRoles=false
# login;group-node;password - at least 12 characters, not the login, not a
# common password. For development and test targets only.
TestUser[]=editor;13;replace-this-test-passphrase

*/ ?>
