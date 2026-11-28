<?php
/**
 * mcp/audit: the write-ahead audit trail (table expmcp_audit), newest first,
 * filtered by phase, user, tool, transport and time, with paging; or the
 * list of unfinished writes.
 *
 * Every filter is a view parameter: mcp/audit/(phase)/auth_failed/(offset)/50.
 * The filter form posts to the view, which redirects to that address.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

$http = eZHTTPTool::instance();
$keys = array( 'phase', 'user', 'tool', 'transport', 'since', 'until', 'unfinished' );

// The filter form: post, then show the filtered view at its own address.
if ( $_SERVER['REQUEST_METHOD'] === 'POST' && $http->hasPostVariable( 'FilterButton' ) )
{
    $posted = array();
    foreach ( $keys as $key )
    {
        $posted[$key] = (string)$http->postVariable( ucfirst( $key ), '' );
    }
    $clean = expMcpAuditStore::filtersFromParams( $posted );
    // Dates stay as typed, so the address stays readable.
    expMcpAdmin::redirect( 'audit', array(
        'phase'      => $clean['phase'] ?? '',
        'user'       => isset( $clean['user_id'] ) ? (string)$clean['user_id'] : '',
        'tool'       => $clean['tool'] ?? '',
        'transport'  => $clean['transport'] ?? '',
        'since'      => isset( $clean['since'] ) ? trim( $posted['since'] ) : '',
        'until'      => isset( $clean['until'] ) ? trim( $posted['until'] ) : '',
        'unfinished' => $clean['unfinished'] ? '1' : '',
    ), '303 See Other' );
}

$params = array( 'offset' => (string)expMcpAdmin::viewParameter( $Params, 'offset' ) );
foreach ( $keys as $key )
{
    $params[$key] = (string)expMcpAdmin::viewParameter( $Params, $key );
}
$filters = expMcpAuditStore::filtersFromParams( $params );
$offset = $filters['offset'];
$unfinished = $filters['unfinished'];
$limit = 50;

$missing = class_exists( 'expMcpServerFactory' ) ? expMcpServerFactory::missingTablesOrNull() : null;
$storeMissing = is_array( $missing ) && in_array( expMcpAuditStore::TABLE, $missing, true );

$rows = array();
$total = 0;
if ( !$storeMissing )
{
    $store = new expMcpAuditStore( (string)( $GLOBALS['eZCurrentAccess']['name'] ?? '' ) );
    if ( $unfinished )
    {
        $rows = $store->unfinished( $limit );
        $total = count( $rows );
        $offset = 0;
    }
    else
    {
        $total = $store->count( $filters );
        if ( $offset >= $total )
        {
            $offset = $total > 0 ? (int)( floor( ( $total - 1 ) / $limit ) * $limit ) : 0;
        }
        $rows = $store->query( $filters, $limit, $offset );
    }
}

// The login next to the user id, when the user still exists.
$logins = array();
foreach ( $rows as $index => $row )
{
    $userId = (int)$row['user_id'];
    if ( $userId > 0 && !array_key_exists( $userId, $logins ) )
    {
        $user = eZUser::fetch( $userId );
        $logins[$userId] = $user instanceof eZUser ? (string)$user->attribute( 'login' ) : '';
    }
    $rows[$index]['login'] = $userId > 0 ? $logins[$userId] : '';
    $rows[$index]['created_text'] = gmdate( 'Y-m-d H:i:s', (int)$row['created'] ) . ' UTC';
}

$current = array(
    'phase'      => $filters['phase'] ?? '',
    'user'       => isset( $filters['user_id'] ) ? (string)$filters['user_id'] : '',
    'tool'       => $filters['tool'] ?? '',
    'transport'  => $filters['transport'] ?? '',
    'since'      => isset( $filters['since'] ) ? expMcpAdmin::cleanValue( $params['since'] ) : '',
    'until'      => isset( $filters['until'] ) ? expMcpAdmin::cleanValue( $params['until'] ) : '',
    'unfinished' => $unfinished ? '1' : '',
);
$pageUrl = static function ( $newOffset ) use ( $current ) {
    return expMcpAdmin::viewUrl( 'audit', $current + array( 'offset' => $newOffset > 0 ? (string)$newOffset : '' ) );
};

$tpl = eZTemplate::factory();
$tpl->setVariable( 'store_missing', $storeMissing );
$tpl->setVariable( 'rows', $rows );
$tpl->setVariable( 'phases', array( expMcpAuditStore::PHASE_STARTED, expMcpAuditStore::PHASE_DONE,
                                    expMcpAuditStore::PHASE_FAILED, expMcpAuditStore::PHASE_REFUSED,
                                    expMcpAuditStore::PHASE_AUTH_FAILED ) );
$tpl->setVariable( 'current', $current );
$tpl->setVariable( 'unfinished', $unfinished );
$tpl->setVariable( 'total', $total );
$tpl->setVariable( 'first', $total ? $offset + 1 : 0 );
$tpl->setVariable( 'last', min( $total, $offset + $limit ) );
$tpl->setVariable( 'prev_url', !$unfinished && $offset > 0 ? $pageUrl( max( 0, $offset - $limit ) ) : '' );
$tpl->setVariable( 'next_url', !$unfinished && $offset + $limit < $total ? $pageUrl( $offset + $limit ) : '' );

$Result = expMcpAdmin::result( 'audit', $tpl->fetch( 'design:mcp/audit.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Audit' ) ) );
