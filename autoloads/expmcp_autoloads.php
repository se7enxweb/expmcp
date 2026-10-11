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
    'expMcpBootstrap'          => 'extension/expmcp/classes/expmcpbootstrap.php',
    'expMcpLogger'             => 'extension/expmcp/classes/expmcplogger.php',
    'expMcpSecurity'           => 'extension/expmcp/classes/expmcpsecurity.php',
    'expMcpWriteGuard'         => 'extension/expmcp/classes/expmcpwriteguard.php',
    'expMcpServerFactory'      => 'extension/expmcp/classes/expmcpserverfactory.php',
    'expMcpSettings'           => 'extension/expmcp/classes/expmcpsettings.php',
    'expMcpBridge'             => 'extension/expmcp/classes/expmcpbridge.php',

    // Tools
    'expMcpToolBase'           => 'extension/expmcp/classes/tools/expmcptoolbase.php',
    'expMcpSystemInfoTool'     => 'extension/expmcp/classes/tools/expmcpsysteminfotool.php',
    'expMcpIniResolveTool'     => 'extension/expmcp/classes/tools/expmcpiniresolvetool.php',
    'expMcpTemplateResolveTool'=> 'extension/expmcp/classes/tools/expmcptemplateresolvetool.php',
    'expMcpClassTool'          => 'extension/expmcp/classes/tools/expmcpclasstool.php',
    'expMcpContentTool'        => 'extension/expmcp/classes/tools/expmcpcontenttool.php',
    'expMcpFetchTool'          => 'extension/expmcp/classes/tools/expmcpfetchtool.php',
    'expMcpSolrQueryTool'      => 'extension/expmcp/classes/tools/expmcpsolrquerytool.php',
    'expMcpLogTailTool'        => 'extension/expmcp/classes/tools/expmcplogtailtool.php',
    'expMcpRoleTool'           => 'extension/expmcp/classes/tools/expmcproletool.php',

    // Mixed: trash listing is read-only, restore/purge need the write gate
    'expMcpTrashTool'          => 'extension/expmcp/classes/tools/expmcptrashtool.php',

    // Mixed: exp_user_get is read-only, exp_user_write needs the write gate
    'expMcpUserTool'           => 'extension/expmcp/classes/tools/expmcpusertool.php',

    // Write tools — registered only when the write gate is open
    'expMcpContentWriteTool'   => 'extension/expmcp/classes/tools/expmcpcontentwritetool.php',
    'expMcpMaintenanceTool'    => 'extension/expmcp/classes/tools/expmcpmaintenancetool.php',
    'expMcpClassWriteTool'     => 'extension/expmcp/classes/tools/expmcpclasswritetool.php',

    // Admin module "mcp" (Setup > MCP)
    'expMcpAdmin'             => 'extension/expmcp/classes/admin/expmcpadmin.php',
    'expMcpStdioClient'       => 'extension/expmcp/classes/admin/expmcpstdioclient.php',
    'expMcpToolCatalog'       => 'extension/expmcp/classes/admin/expmcptoolcatalog.php',
    'expMcpLogReader'         => 'extension/expmcp/classes/admin/expmcplogreader.php',
    'expMcpSelfTest'          => 'extension/expmcp/classes/admin/expmcpselftest.php',
    'expMcpSettingsResolver'  => 'extension/expmcp/classes/admin/expmcpsettingsresolver.php',
);
