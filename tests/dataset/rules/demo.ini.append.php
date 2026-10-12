<?php /* #?ini charset="utf-8"?

# Rule file of the export smoke test (tests/dataset/export_smoke.php).
# Neutral: it names kernel settings, generic classes and tables of a
# generic extension only.

[Dataset]
Name=demo
Languages[]
Mode=preserve
MaxObjects=600
MaxBytes=200M
IncludeAllClasses=false
ShiftDates=0d
OwnerPlaceholder=target-admin

[Seeds]
IniKey[]=content.ini/NodeSettings/RootNode
IniKey[]=content.ini/NodeSettings/MediaRootNode
SiteAccessList[]
SiteAccessList[]=exponential
OverrideMatches=enabled
NodeID[]=2

[Samples]
SamplesPerClass[*]=2
Strategy=newest
ChildrenPerContainer=3
ExcludeClass[]
ExcludeSubtree[]
ExcludeSection[]
RelationDepth=1

[Anonymize]
Keep[folder/name]=seeds-only
KeepTypes[]
KeepLinkDomain[]=example.org
MaxPdfPages=5
UrlAliases=enabled
Wildcards=enabled
LeakAllowEmailDomain[]=example.org

# Extra tables of extensions only: kernel tables are never exported as
# tables and an import refuses them. Key[] names the columns that order
# the rows uniquely (here the primary key of the table).
[Table_ezstarrating]
Mode=copy
Column[]=contentobject_id
Column[]=contentobject_attribute_id
Column[]=rating_average
Column[]=rating_count
Key[]=contentobject_id
Key[]=contentobject_attribute_id
Replace[rating_average]=int-range:1-5
Replace[rating_count]=int-range:0-50
IdColumn[contentobject_id]=object

[Table_ezstarrating_data]
Mode=empty

[Table_expmcp_demo_settings]
Mode=synthetic
Row[]={"name":"colour","value":"blue"}

*/ ?>
