<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The web endpoint's files: the view mcp/endpoint, the two kernel lists that
 * let a request without web login reach it, the shipped [HttpEndpoint]
 * defaults and the order of the view script. Reads the files only.
 */
final class ExpMcpEndpointFilesTest extends TestCase
{
    private static function path( string $relative ): string
    {
        $path = dirname( __DIR__, 3 ) . '/' . $relative;
        self::assertFileExists( $path );

        return $path;
    }

    private static function iniBody( string $relative ): string
    {
        return (string)file_get_contents( self::path( $relative ) );
    }

    /**
     * @return array<string, string[]|string> keys of one block, list keys collected
     */
    private static function block( string $text, string $name ): array
    {
        $values = array();
        $inside = false;
        foreach ( preg_split( '/\R/', $text ) as $line )
        {
            $line = trim( $line );
            if ( preg_match( '/^\[(.+)\]$/', $line, $m ) )
            {
                $inside = $m[1] === $name;
                continue;
            }
            if ( !$inside || $line === '' || $line[0] === '#' )
            {
                continue;
            }
            if ( preg_match( '/^([A-Za-z0-9_]+)\[\]=?(.*)$/', $line, $m ) )
            {
                $values[$m[1]] = $values[$m[1]] ?? array();
                if ( $m[2] !== '' )
                {
                    $values[$m[1]][] = $m[2];
                }
                continue;
            }
            if ( preg_match( '/^([A-Za-z0-9_]+)=(.*)$/', $line, $m ) )
            {
                $values[$m[1]] = $m[2];
            }
        }

        return $values;
    }

    public function testViewHasNoFunctions(): void
    {
        $Module = null;
        $ViewList = array();
        $FunctionList = array();
        include self::path( 'modules/mcp/module.php' );

        self::assertArrayHasKey( 'endpoint', $ViewList );
        self::assertSame( 'endpoint.php', $ViewList['endpoint']['script'] );
        self::assertArrayNotHasKey( 'functions', $ViewList['endpoint'] );
        self::assertFileExists( self::path( 'modules/mcp/endpoint.php' ) );
    }

    public function testBothKernelListsNameTheView(): void
    {
        $text = self::iniBody( 'settings/site.ini.append.php' );

        self::assertContains( 'mcp/endpoint', self::block( $text, 'RoleSettings' )['PolicyOmitList'] ?? array() );
        self::assertContains( 'mcp/endpoint', self::block( $text, 'SiteAccessSettings' )['AnonymousAccessList'] ?? array() );
    }

    public function testShippedEndpointIsOffAndRefusesEveryHost(): void
    {
        $block = self::block( self::iniBody( 'settings/expmcp.ini.append.php' ), 'HttpEndpoint' );

        self::assertSame( 'false', $block['Enabled'] ?? null );
        self::assertArrayHasKey( 'AllowedHosts', $block );
        self::assertSame( array(), $block['AllowedHosts'] );
        self::assertArrayHasKey( 'AllowedOrigins', $block );
        self::assertSame( '3600', $block['SessionTtlSeconds'] ?? null );
        self::assertSame( '4194304', $block['MaxBodyBytes'] ?? null );
        self::assertArrayHasKey( 'Profile', $block );
    }

    public function testViewScriptOrder(): void
    {
        $code = (string)file_get_contents( self::path( 'modules/mcp/endpoint.php' ) );
        // Comments do not count: only code decides the order.
        $stripped = '';
        foreach ( token_get_all( $code ) as $token )
        {
            if ( is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) )
            {
                continue;
            }
            $stripped .= is_array( $token ) ? $token[1] : $token;
        }

        $debugOff = strpos( $stripped, "'debug-enabled' => false" );
        $handle = strpos( $stripped, '->handle(' );
        self::assertNotFalse( $debugOff );
        self::assertNotFalse( $handle );
        self::assertLessThan( $handle, $debugOff );

        self::assertSame( 1, preg_match_all( '/\bcatch\s*\(/', $stripped, $m, PREG_OFFSET_CAPTURE ) );
        $catchAt = $m[0][0][1];
        $open = strpos( $stripped, '{', $catchAt );
        $depth = 0;
        $close = null;
        for ( $i = $open, $n = strlen( $stripped ); $i < $n; $i++ )
        {
            if ( $stripped[$i] === '{' )
            {
                $depth++;
            }
            elseif ( $stripped[$i] === '}' && --$depth === 0 )
            {
                $close = $i;
                break;
            }
        }
        self::assertNotNull( $close );
        $cleanExit = strpos( $stripped, 'cleanExit(' );
        self::assertNotFalse( $cleanExit );
        self::assertGreaterThan( $close, $cleanExit );
        self::assertFalse( strpos( $stripped, 'cleanExit(', $cleanExit + 1 ), 'cleanExit() appears once' );

        self::assertStringNotContainsString( 'setCurrentlyLoggedInUser', $code );
        self::assertStringNotContainsString( 'eZSession::set', $code );
        self::assertStringContainsString( 'eZSession::hasStarted()', $stripped );
        self::assertStringContainsString( 'discardOutputBuffers', $stripped );
    }
}
