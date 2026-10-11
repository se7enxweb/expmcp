<?php
/**
 * Autoload map for the ezmcp extension.
 *
 * Refresh with:
 *   php bin/php/ezpgenerateautoloads.php -e
 *
 * Note that bin/php/ezmcp_server.php does not rely on this map. It requires
 * its classes explicitly, because ezmcpBootstrap has to run before the kernel
 * — and therefore before this autoloader — exists. The map is what makes the
 * classes reachable from ordinary kernel context: template operators, other
 * extensions, and tests.
 */
return array(
    'ezmcpBootstrap'          => 'extension/ezmcp/classes/ezmcpbootstrap.php',
    'ezmcpLogger'             => 'extension/ezmcp/classes/ezmcplogger.php',
    'ezmcpSecurity'           => 'extension/ezmcp/classes/ezmcpsecurity.php',
    'ezmcpWriteGuard'         => 'extension/ezmcp/classes/ezmcpwriteguard.php',
    'ezmcpServerFactory'      => 'extension/ezmcp/classes/ezmcpserverfactory.php',

    // Tools
    'ezmcpToolBase'           => 'extension/ezmcp/classes/tools/ezmcptoolbase.php',
    'ezmcpSystemInfoTool'     => 'extension/ezmcp/classes/tools/ezmcpsysteminfotool.php',
    'ezmcpIniResolveTool'     => 'extension/ezmcp/classes/tools/ezmcpiniresolvetool.php',
    'ezmcpTemplateResolveTool'=> 'extension/ezmcp/classes/tools/ezmcptemplateresolvetool.php',
    'ezmcpClassTool'          => 'extension/ezmcp/classes/tools/ezmcpclasstool.php',
    'ezmcpContentTool'        => 'extension/ezmcp/classes/tools/ezmcpcontenttool.php',
    'ezmcpFetchTool'          => 'extension/ezmcp/classes/tools/ezmcpfetchtool.php',
    'ezmcpSolrQueryTool'      => 'extension/ezmcp/classes/tools/ezmcpsolrquerytool.php',
    'ezmcpLogTailTool'        => 'extension/ezmcp/classes/tools/ezmcplogtailtool.php',
    'ezmcpRoleTool'           => 'extension/ezmcp/classes/tools/ezmcproletool.php',

    // Mixed: trash listing is read-only, restore/purge need the write gate
    'ezmcpTrashTool'          => 'extension/ezmcp/classes/tools/ezmcptrashtool.php',

    // Mixed: ez_user_get is read-only, ez_user_write needs the write gate
    'ezmcpUserTool'           => 'extension/ezmcp/classes/tools/ezmcpusertool.php',

    // Write tools — registered only when the write gate is open
    'ezmcpContentWriteTool'   => 'extension/ezmcp/classes/tools/ezmcpcontentwritetool.php',
    'ezmcpMaintenanceTool'    => 'extension/ezmcp/classes/tools/ezmcpmaintenancetool.php',
    'ezmcpClassWriteTool'     => 'extension/ezmcp/classes/tools/ezmcpclasswritetool.php',

    // Admin module "mcp" (Setup > MCP)
    'expMcpAdmin'             => 'extension/ezmcp/classes/admin/expmcpadmin.php',
    'expMcpStdioClient'       => 'extension/ezmcp/classes/admin/expmcpstdioclient.php',
    'expMcpToolCatalog'       => 'extension/ezmcp/classes/admin/expmcptoolcatalog.php',
    'expMcpLogReader'         => 'extension/ezmcp/classes/admin/expmcplogreader.php',
    'expMcpSelfTest'          => 'extension/ezmcp/classes/admin/expmcpselftest.php',
    'expMcpSettingsResolver'  => 'extension/ezmcp/classes/admin/expmcpsettingsresolver.php',
);
