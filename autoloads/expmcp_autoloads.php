<?php
/**
 * Autoload map for the expmcp extension.
 *
 * Refresh with:
 *   php bin/php/ezpgenerateautoloads.php -e
 *
 * Note that bin/php/server.php does not rely on this map. It requires
 * its classes explicitly, because expMcpBootstrap has to run before the kernel
 * — and therefore before this autoloader — exists. The map is what makes the
 * classes reachable from ordinary kernel context: template operators, other
 * extensions, and tests.
 */
return array(
    'expMcpAdmin'                => 'extension/expmcp/classes/admin/expmcpadmin.php',
    'expMcpLogReader'            => 'extension/expmcp/classes/admin/expmcplogreader.php',
    'expMcpMaintenance'          => 'extension/expmcp/classes/admin/expmcpmaintenance.php',
    'expMcpSelfTest'             => 'extension/expmcp/classes/admin/expmcpselftest.php',
    'expMcpSettingsResolver'     => 'extension/expmcp/classes/admin/expmcpsettingsresolver.php',
    'expMcpStdioClient'          => 'extension/expmcp/classes/admin/expmcpstdioclient.php',
    'expMcpToolCatalog'          => 'extension/expmcp/classes/admin/expmcptoolcatalog.php',
    'expMcpAuditBranch'          => 'extension/expmcp/classes/expmcpauditbranch.php',
    'expMcpBootstrap'            => 'extension/expmcp/classes/expmcpbootstrap.php',
    'expMcpBridge'               => 'extension/expmcp/classes/expmcpbridge.php',
    'expMcpIdentity'             => 'extension/expmcp/classes/expmcpidentity.php',
    'expMcpLogger'               => 'extension/expmcp/classes/expmcplogger.php',
    'expMcpRedactor'             => 'extension/expmcp/classes/expmcpredactor.php',
    'expMcpSecurity'             => 'extension/expmcp/classes/expmcpsecurity.php',
    'expMcpServerFactory'        => 'extension/expmcp/classes/expmcpserverfactory.php',
    'expMcpServiceCatalog'       => 'extension/expmcp/classes/expmcpservicecatalog.php',
    'expMcpSettings'             => 'extension/expmcp/classes/expmcpsettings.php',
    'expMcpToolSelection'        => 'extension/expmcp/classes/expmcptoolselection.php',
    'expMcpWriteGuard'           => 'extension/expmcp/classes/expmcpwriteguard.php',
    'expMcpAccessCheckTool'      => 'extension/expmcp/classes/tools/expmcpaccesschecktool.php',
    'expMcpAuditTool'            => 'extension/expmcp/classes/tools/expmcpaudittool.php',
    'expMcpCacheInfoTool'        => 'extension/expmcp/classes/tools/expmcpcacheinfotool.php',
    'expMcpCatalogTool'          => 'extension/expmcp/classes/tools/expmcpcatalogtool.php',
    'expMcpClassTool'            => 'extension/expmcp/classes/tools/expmcpclasstool.php',
    'expMcpClassWriteTool'       => 'extension/expmcp/classes/tools/expmcpclasswritetool.php',
    'expMcpCommerceTool'         => 'extension/expmcp/classes/tools/expmcpcommercetool.php',
    'expMcpContentJobTool'       => 'extension/expmcp/classes/tools/expmcpcontentjobtool.php',
    'expMcpContentMetaTool'      => 'extension/expmcp/classes/tools/expmcpcontentmetatool.php',
    'expMcpContentMetaWriteTool' => 'extension/expmcp/classes/tools/expmcpcontentmetawritetool.php',
    'expMcpContentRelationsTool' => 'extension/expmcp/classes/tools/expmcpcontentrelationstool.php',
    'expMcpContentTool'          => 'extension/expmcp/classes/tools/expmcpcontenttool.php',
    'expMcpContentVersionsTool'  => 'extension/expmcp/classes/tools/expmcpcontentversionstool.php',
    'expMcpContentWriteTool'     => 'extension/expmcp/classes/tools/expmcpcontentwritetool.php',
    'expMcpCronjobTool'          => 'extension/expmcp/classes/tools/expmcpcronjobtool.php',
    'expMcpDbSchemaTool'         => 'extension/expmcp/classes/tools/expmcpdbschematool.php',
    'expMcpExtensionTool'        => 'extension/expmcp/classes/tools/expmcpextensiontool.php',
    'expMcpFetchTool'            => 'extension/expmcp/classes/tools/expmcpfetchtool.php',
    'expMcpInfoCollectionTool'   => 'extension/expmcp/classes/tools/expmcpinfocollectiontool.php',
    'expMcpIniResolveTool'       => 'extension/expmcp/classes/tools/expmcpiniresolvetool.php',
    'expMcpInventoryTool'        => 'extension/expmcp/classes/tools/expmcpinventorytool.php',
    'expMcpLocationWriteTool'    => 'extension/expmcp/classes/tools/expmcplocationwritetool.php',
    'expMcpLogTailTool'          => 'extension/expmcp/classes/tools/expmcplogtailtool.php',
    'expMcpMaintenanceTool'      => 'extension/expmcp/classes/tools/expmcpmaintenancetool.php',
    'expMcpMediaTool'            => 'extension/expmcp/classes/tools/expmcpmediatool.php',
    'expMcpModuleTool'           => 'extension/expmcp/classes/tools/expmcpmoduletool.php',
    'expMcpRenderTool'           => 'extension/expmcp/classes/tools/expmcprendertool.php',
    'expMcpRoleTool'             => 'extension/expmcp/classes/tools/expmcproletool.php',
    'expMcpRoleWriteTool'        => 'extension/expmcp/classes/tools/expmcprolewritetool.php',
    'expMcpSearchTool'           => 'extension/expmcp/classes/tools/expmcpsearchtool.php',
    'expMcpServiceTool'          => 'extension/expmcp/classes/tools/expmcpservicetool.php',
    'expMcpServiceWriteTool'     => 'extension/expmcp/classes/tools/expmcpservicewritetool.php',
    'expMcpSiteAccessTool'       => 'extension/expmcp/classes/tools/expmcpsiteaccesstool.php',
    'expMcpSolrQueryTool'        => 'extension/expmcp/classes/tools/expmcpsolrquerytool.php',
    'expMcpSystemCheckTool'      => 'extension/expmcp/classes/tools/expmcpsystemchecktool.php',
    'expMcpScanBudgetException'  => 'extension/expmcp/classes/tools/expmcpsystemchecktool.php',
    'expMcpSystemInfoTool'       => 'extension/expmcp/classes/tools/expmcpsysteminfotool.php',
    'expMcpTemplateInspectTool'  => 'extension/expmcp/classes/tools/expmcptemplateinspecttool.php',
    'expMcpTemplateResolveTool'  => 'extension/expmcp/classes/tools/expmcptemplateresolvetool.php',
    'expMcpToolBase'             => 'extension/expmcp/classes/tools/expmcptoolbase.php',
    'expMcpTrashTool'            => 'extension/expmcp/classes/tools/expmcptrashtool.php',
    'expMcpUrlTool'              => 'extension/expmcp/classes/tools/expmcpurltool.php',
    'expMcpUrlWriteTool'         => 'extension/expmcp/classes/tools/expmcpurlwritetool.php',
    'expMcpUserTool'             => 'extension/expmcp/classes/tools/expmcpusertool.php',
    'expMcpWorkflowTool'         => 'extension/expmcp/classes/tools/expmcpworkflowtool.php',
);
