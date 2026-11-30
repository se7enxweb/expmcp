<?php
/**
 * Session store of the web endpoint in the table expmcp_session. Every
 * instance is bound to one token: it sees, overwrites and destroys only that
 * token's rows, so a session id leaked to another token is worthless. A row
 * is gone for exists()/read() once expires <= now; gc() deletes such rows.
 *
 * Token id 0 makes a collector: gc() over all tokens, read()/write() refuse.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

use Mcp\Server\Exception\SessionStoreException;
use Mcp\Server\Session\SessionStoreInterface;
use Symfony\Component\Uid\Uuid;

final class expMcpDatabaseSessionStore implements SessionStoreInterface
{
    private const TABLE = 'expmcp_session';

    private int $tokenId;
    private int $ttl;
    /** @var eZDBInterface */
    private $db;
    /** @var callable(): int */
    private $clock;

    /**
     * @param int                $tokenId owning token, 0 for a collector
     * @param int                $ttl     seconds a session lives after its last write
     * @param eZDBInterface|null $db      default eZDB::instance()
     * @param callable|null      $clock   returns the current Unix time, default time()
     */
    public function __construct( int $tokenId, int $ttl, $db = null, ?callable $clock = null )
    {
        $this->tokenId = $tokenId;
        $this->ttl = $ttl;
        $this->db = $db ?? eZDB::instance();
        $this->clock = $clock ?? static function (): int {
            return time();
        };
    }

    /**
     * @throws SessionStoreException when the table cannot be read: the SDK
     *         then answers 503 and the client retries, instead of a 404 that
     *         would make it open a new session
     */
    public function exists( Uuid $id ): bool
    {
        if ( $this->tokenId <= 0 )
        {
            return false;
        }
        try
        {
            $rows = $this->db->arrayQuery( 'SELECT 1 AS found FROM ' . self::TABLE . ' WHERE ' . $this->ownRow( $id )
                . ' AND expires > ' . $this->now(), array( 'limit' => 1 ) );
        }
        catch ( Throwable $e )
        {
            throw new SessionStoreException( 'The MCP session table could not be read.', 0, $e );
        }
        if ( $rows === false )
        {
            throw new SessionStoreException( 'The MCP session table could not be read.' );
        }
        return isset( $rows[0] );
    }

    public function read( Uuid $id ): string|false
    {
        if ( $this->tokenId <= 0 )
        {
            return false;
        }
        $rows = $this->db->arrayQuery( 'SELECT data FROM ' . self::TABLE . ' WHERE ' . $this->ownRow( $id )
            . ' AND expires > ' . $this->now(), array( 'limit' => 1 ) );
        return isset( $rows[0] ) ? (string)$rows[0]['data'] : false;
    }

    public function write( Uuid $id, string $data ): bool
    {
        if ( $this->tokenId <= 0 )
        {
            return false;
        }
        $owner = $this->owner( $id );
        if ( $owner === null )
        {
            if ( $this->insert( $id, $data ) )
            {
                return true;
            }
            // a concurrent write created the row first
            $owner = $this->owner( $id );
        }
        if ( $owner !== $this->tokenId )
        {
            return false;
        }
        $now = $this->now();
        if ( $this->db->query( 'UPDATE ' . self::TABLE . " SET data = '" . $this->db->escapeString( $data ) . "'"
            . ', updated = ' . $now . ', expires = ' . ( $now + $this->ttl )
            . ' WHERE ' . $this->ownRow( $id ) ) === false )
        {
            return false;
        }
        // eZDB reports no affected rows: if gc() removed the row meanwhile, recreate it
        if ( $this->owner( $id ) === null )
        {
            return $this->insert( $id, $data );
        }
        return true;
    }

    public function destroy( Uuid $id ): bool
    {
        if ( $this->tokenId <= 0 || $this->owner( $id ) !== $this->tokenId )
        {
            return false;
        }
        return $this->db->query( 'DELETE FROM ' . self::TABLE . ' WHERE ' . $this->ownRow( $id ) ) !== false;
    }

    /** @return Uuid[] */
    public function gc(): array
    {
        $where = 'expires <= ' . $this->now();
        if ( $this->tokenId > 0 )
        {
            $where .= ' AND token_id = ' . $this->tokenId;
        }
        $rows = $this->db->arrayQuery( 'SELECT id FROM ' . self::TABLE . ' WHERE ' . $where ) ?: array();
        $ids = array();
        foreach ( $rows as $row )
        {
            $value = (string)$row['id'];
            if ( !Uuid::isValid( $value ) )
            {
                continue;
            }
            // delete by id and expiry, so a row refreshed in between stays
            $this->db->query( 'DELETE FROM ' . self::TABLE . " WHERE id = '" . $this->db->escapeString( $value )
                . "' AND " . $where );
            $ids[] = Uuid::fromString( $value );
        }
        return $ids;
    }

    private function owner( Uuid $id ): ?int
    {
        $rows = $this->db->arrayQuery( 'SELECT token_id FROM ' . self::TABLE . ' WHERE id = '
            . $this->quotedId( $id ), array( 'limit' => 1 ) );
        return isset( $rows[0] ) ? (int)$rows[0]['token_id'] : null;
    }

    /**
     * INSERT with the database's exceptions switched on, so a duplicate key
     * comes back as false instead of ending the request.
     */
    private function insert( Uuid $id, string $data ): bool
    {
        $now = $this->now();
        $sql = 'INSERT INTO ' . self::TABLE . ' (id, token_id, data, created, updated, expires) VALUES ('
            . $this->quotedId( $id ) . ', ' . $this->tokenId . ", '" . $this->db->escapeString( $data ) . "', "
            . $now . ', ' . $now . ', ' . ( $now + $this->ttl ) . ')';

        $canSwitch = method_exists( $this->db, 'setErrorHandling' ) && property_exists( $this->db, 'errorHandling' );
        $previous = $canSwitch
            ? (int)( new ReflectionProperty( eZDBInterface::class, 'errorHandling' ) )->getValue( $this->db )
            : null;
        if ( $canSwitch )
        {
            $this->db->setErrorHandling( eZDB::ERROR_HANDLING_EXCEPTIONS );
        }
        try
        {
            return $this->db->query( $sql ) !== false;
        }
        catch ( eZDBException $e )
        {
            return false;
        }
        finally
        {
            if ( $canSwitch )
            {
                $this->db->setErrorHandling( $previous );
            }
        }
    }

    private function ownRow( Uuid $id ): string
    {
        return 'id = ' . $this->quotedId( $id ) . ' AND token_id = ' . $this->tokenId;
    }

    private function quotedId( Uuid $id ): string
    {
        return "'" . $this->db->escapeString( $id->toRfc4122() ) . "'";
    }

    private function now(): int
    {
        return (int)( $this->clock )();
    }
}
