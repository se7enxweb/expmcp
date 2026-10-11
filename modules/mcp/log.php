<?php
/**
 * mcp/log: the end of the server log, newest first, with a level filter,
 * an AUDIT filter, a search and paging.
 */

$tpl  = eZTemplate::factory();
$http = eZHTTPTool::instance();

$level = $http->hasGetVariable( 'level' ) ? (string)$http->getVariable( 'level' ) : 'debug';
if ( !in_array( $level, expMcpLogReader::LEVELS, true ) )
{
    $level = 'debug';
}
$audit  = $http->hasGetVariable( 'audit' ) && $http->getVariable( 'audit' ) === '1';
$query  = $http->hasGetVariable( 'q' ) ? mb_substr( trim( (string)$http->getVariable( 'q' ) ), 0, 200 ) : '';
$offset = $http->hasGetVariable( 'offset' ) ? max( 0, (int)$http->getVariable( 'offset' ) ) : 0;
$limit  = max( 10, min( 500, (int)expMcpAdmin::setting( 'AdminSettings', 'LogPageSize', 50 ) ) );

$log      = expMcpLogReader::read();
$filtered = expMcpLogReader::filter( $log['entries'], $level, $audit, $query );
$total    = count( $filtered );
if ( $offset >= $total )
{
    $offset = $total > 0 ? (int)( floor( ( $total - 1 ) / $limit ) * $limit ) : 0;
}

$base = array( 'level' => $level, 'q' => $query );
if ( $audit )
{
    $base['audit'] = '1';
}
$pageUrl = static function ( $newOffset ) use ( $base ) {
    $args = $base + array( 'offset' => $newOffset );
    if ( $args['level'] === 'debug' ) { unset( $args['level'] ); }
    if ( $args['q'] === '' ) { unset( $args['q'] ); }
    if ( $args['offset'] === 0 ) { unset( $args['offset'] ); }
    return 'mcp/log' . ( $args ? '?' . http_build_query( $args ) : '' );
};

$tpl->setVariable( 'log', $log );
$tpl->setVariable( 'entries', array_slice( $filtered, $offset, $limit ) );
$tpl->setVariable( 'levels', expMcpLogReader::LEVELS );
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
