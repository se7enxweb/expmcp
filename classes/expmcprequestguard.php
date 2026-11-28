<?php
/**
 * Reports refused token sign-ins on the web endpoint to an optional request
 * guard loaded in front of the site (CjwNetwork\RequestShield). The guard's
 * budget decides from the next request on; this request is answered as usual.
 * Without a guard, or for stdio, nothing happens.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
final class expMcpRequestGuard
{
    public const BUDGET = 'mcp-auth';

    /** @var (callable(): ?object)|null */
    private static $resolver = null;

    /** Failure listener of expMcpTokenService. */
    public static function failedSignIn( string $reason, string $prefix, string $transport ): void
    {
        // stdio has no client address to count against.
        if ( $transport === 'stdio' )
        {
            return;
        }
        try
        {
            $shield = self::shield();
            if ( $shield !== null )
            {
                $shield->consume( self::BUDGET );
            }
        }
        catch ( \Throwable $e )
        {
            // A broken guard must not turn a refused sign-in into a server error.
        }
    }

    /** For tests: replaces the lookup of the active guard; null restores it. */
    public static function setShieldResolver( ?callable $resolver ): void
    {
        self::$resolver = $resolver;
    }

    private static function shield(): ?object
    {
        if ( self::$resolver !== null )
        {
            return ( self::$resolver )();
        }
        if ( !class_exists( 'CjwNetwork\\RequestShield\\Shield' ) )
        {
            return null;
        }
        return \CjwNetwork\RequestShield\Shield::active();
    }
}
