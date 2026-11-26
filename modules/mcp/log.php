<?php
/**
 * mcp/log: the end of the server log, newest first, with a level filter,
 * an AUDIT filter, a search and paging.
 *
 * Every filter is a view parameter: mcp/log/(level)/warning/(audit)/1/
 * (search)/Read-only/(offset)/50. The filter form posts to the view, which
 * redirects to that address; an old address with a query string
 * (mcp/log?level=warning) is redirected to it once.
 */

$http = eZHTTPTool::instance();

expMcpAdmin::redirectQuery( 'log', array( 'level' => 'level', 'audit' => 'audit',
                                          'q' => 'search', 'offset' => 'offset' ) );

$levels = expMcpLogReader::LEVELS;

// The filter form: post, then show the filtered view at its own address.
if ( $_SERVER['REQUEST_METHOD'] === 'POST' && ( $http->hasPostVariable( 'FilterButton' ) || $http->hasPostVariable( 'Level' ) ) )
{
    $postLevel = (string)$http->postVariable( 'Level', 'debug' );
    expMcpAdmin::redirect( 'log', array(
        'level'  => in_array( $postLevel, $levels, true ) && $postLevel !== 'debug' ? $postLevel : '',
        'audit'  => $http->postVariable( 'Audit', '' ) === '1' ? '1' : '',
        'search' => expMcpAdmin::cleanValue( (string)$http->postVariable( 'Search', '' ) ),
    ), '303 See Other' );
}

$tpl = eZTemplate::factory();

$level = (string)expMcpAdmin::viewParameter( $Params, 'level' );
if ( !in_array( $level, $levels, true ) )
{
    $level = 'debug';
}
$audit  = expMcpAdmin::viewParameter( $Params, 'audit' ) === '1';
$query  = expMcpAdmin::cleanValue( (string)expMcpAdmin::viewParameter( $Params, 'search' ) );
$rawOffset = (string)expMcpAdmin::viewParameter( $Params, 'offset' );
$offset = ctype_digit( $rawOffset ) ? (int)$rawOffset : 0;
$limit  = max( 10, min( 500, (int)expMcpAdmin::setting( 'AdminSettings', 'LogPageSize', 50 ) ) );

$log      = expMcpLogReader::read();
$filtered = expMcpLogReader::filter( $log['entries'], $level, $audit, $query );
$total    = count( $filtered );
if ( $offset >= $total )
{
    $offset = $total > 0 ? (int)( floor( ( $total - 1 ) / $limit ) * $limit ) : 0;
}

$pageUrl = static function ( $newOffset ) use ( $level, $audit, $query ) {
    return expMcpAdmin::viewUrl( 'log', array(
        'level'  => $level === 'debug' ? '' : $level,
        'audit'  => $audit ? '1' : '',
        'search' => $query,
        'offset' => $newOffset > 0 ? (string)$newOffset : '',
    ) );
};

$tpl->setVariable( 'log', $log );
$tpl->setVariable( 'entries', array_slice( $filtered, $offset, $limit ) );
$tpl->setVariable( 'levels', $levels );
$tpl->setVariable( 'level', $level );
$tpl->setVariable( 'audit_only', $audit );
$tpl->setVariable( 'query', $query );
$tpl->setVariable( 'total', $total );
$tpl->setVariable( 'offset', $offset );
$tpl->setVariable( 'limit', $limit );
$tpl->setVariable( 'first', $total ? $offset + 1 : 0 );
$tpl->setVariable( 'last', min( $total, $offset + $limit ) );
$tpl->setVariable( 'prev_url', $offset > 0 ? $pageUrl( max( 0, $offset - $limit ) ) : '' );
$tpl->setVariable( 'next_url', $offset + $limit < $total ? $pageUrl( $offset + $limit ) : '' );

$Result = expMcpAdmin::result( 'log', $tpl->fetch( 'design:mcp/log.tpl' ),
                               array( ezpI18n::tr( 'extension/mcp', 'Log' ) ) );
