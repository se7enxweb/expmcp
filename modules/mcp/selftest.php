<?php
/**
 * mcp/selftest: runs tests/probe_stdio.php for one allowed siteaccess (POST
 * only, with the form token) and shows its ok and FAIL lines. The result is
 * kept for the dashboard.
 */

expMcpAdmin::redirectQuery( 'selftest', array( 'siteaccess' => 'siteaccess' ) );

$tpl     = eZTemplate::factory();
$http    = eZHTTPTool::instance();
$allowed = expMcpAdmin::allowedSiteAccesses();
$current = expMcpAdmin::currentSiteAccess();

// Preselection: mcp/selftest/(siteaccess)/<name>, from the allowlist only.
$preselected = (string)expMcpAdmin::viewParameter( $Params, 'siteaccess' );
$siteAccess  = in_array( $preselected, $allowed, true )
    ? $preselected
    : ( in_array( $current, $allowed, true ) ? $current : ( $allowed ? $allowed[0] : '' ) );
$result     = null;
$error      = '';

if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $http->hasPostVariable( 'RunButton' ) )
{
    $siteAccess = (string)$http->postVariable( 'SiteAccess', '' );
    if ( !expMcpWriteGuard::formTokenProtects() )
    {
        $error = ezpI18n::tr( 'extension/mcp', 'The form token extension (ezformtoken) is not active, so nothing is run.' );
    }
    elseif ( !in_array( $siteAccess, $allowed, true ) )
    {
        $error = ezpI18n::tr( 'extension/mcp', 'The siteaccess %siteaccess is not on the allowlist of expmcp.ini.', null,
                              array( '%siteaccess' => $siteAccess ) );
    }
    else
    {
        $result = expMcpSelfTest::run( $siteAccess );
    }
}

$tpl->setVariable( 'allowed', $allowed );
$tpl->setVariable( 'siteaccess', $siteAccess );
$tpl->setVariable( 'result', $result );
$tpl->setVariable( 'last', $result === null ? expMcpSelfTest::last() : null );
$tpl->setVariable( 'error', $error );

$Result = expMcpAdmin::result( 'selftest', $tpl->fetch( 'design:mcp/selftest.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Self-test' ) ) );
