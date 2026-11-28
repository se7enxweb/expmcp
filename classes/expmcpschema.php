<?php
/**
 * The tables of expmcp, defined once in the kernel's generic schema format.
 * share/db_schema.dba and sql/<engine>/schema.sql are generated from it, and
 * ensure() creates what is missing with the schema handler of the database
 * in use. Every name stays within Oracle's 30 characters and no column is a
 * reserved word of MySQL, PostgreSQL, SQLite or Oracle.
 *
 *   expmcp_token  one row per agent token: owner, name, prefix, SHA-256 of
 *                 the token, scopes, lifetime and use
 *   expmcp_audit  one row per audit record of a tool call: time, phase,
 *                 tool, caller, transport, arguments and outcome
 *   expmcp_session one row per web endpoint session: id, owning token,
 *                 serialized data and lifetime
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpSchema
{
    /** @return array generic schema (without _info) */
    public static function definition()
    {
        $int = array( 'length' => 11, 'type' => 'int', 'not_null' => '1', 'default' => 0 );
        $varchar = function ( $length )
        {
            return array( 'length' => $length, 'type' => 'varchar', 'not_null' => '1', 'default' => '' );
        };

        return array(
            'expmcp_token' => array(
                'name' => 'expmcp_token',
                'fields' => array(
                    'created' => $int,
                    'created_by' => $int,
                    'expires' => $int,
                    'id' => array( 'type' => 'auto_increment', 'default' => false ),
                    'last_used' => $int,
                    'name' => $varchar( 100 ),
                    'prefix' => $varchar( 8 ),
                    'revoked' => $int,
                    'scopes' => $varchar( 255 ),
                    'token_hash' => $varchar( 64 ),
                    'user_id' => $int,
                ),
                'indexes' => array(
                    'PRIMARY' => array( 'type' => 'primary', 'fields' => array( 'id' ) ),
                    'expmcp_token_prefix' => array( 'type' => 'unique', 'fields' => array( 'prefix' ) ),
                    'expmcp_token_user' => array( 'type' => 'non-unique', 'fields' => array( 'user_id' ) ),
                ),
            ),
            'expmcp_audit' => array(
                'name' => 'expmcp_audit',
                'fields' => array(
                    'action' => $varchar( 255 ),
                    'arguments' => array( 'type' => 'longtext', 'not_null' => '1', 'default' => false ),
                    'correlation' => $varchar( 32 ),
                    'created' => $int,
                    'id' => array( 'type' => 'auto_increment', 'default' => false ),
                    'outcome' => array( 'type' => 'longtext', 'not_null' => '1', 'default' => false ),
                    'phase' => $varchar( 16 ),
                    'siteaccess' => $varchar( 100 ),
                    'token_id' => $int,
                    'tool' => $varchar( 100 ),
                    'transport' => $varchar( 16 ),
                    'user_id' => $int,
                ),
                'indexes' => array(
                    'PRIMARY' => array( 'type' => 'primary', 'fields' => array( 'id' ) ),
                    'expmcp_audit_corr' => array( 'type' => 'non-unique', 'fields' => array( 'correlation' ) ),
                    'expmcp_audit_created' => array( 'type' => 'non-unique', 'fields' => array( 'created' ) ),
                    'expmcp_audit_phase' => array( 'type' => 'non-unique', 'fields' => array( 'phase', 'created' ) ),
                ),
            ),
            // Sessions of the web endpoint, shared by every node; a row belongs to the token that opened it.
            'expmcp_session' => array(
                'name' => 'expmcp_session',
                'fields' => array(
                    'created' => $int,
                    'data' => array( 'type' => 'longtext', 'not_null' => '1', 'default' => false ),
                    'expires' => $int,
                    'id' => $varchar( 36 ),
                    'token_id' => $int,
                    'updated' => $int,
                ),
                'indexes' => array(
                    'PRIMARY' => array( 'type' => 'primary', 'fields' => array( 'id' ) ),
                    'expmcp_session_expires' => array( 'type' => 'non-unique', 'fields' => array( 'expires' ) ),
                    'expmcp_session_token' => array( 'type' => 'non-unique', 'fields' => array( 'token_id' ) ),
                ),
            ),
        );
    }

    /** @return string[] */
    public static function tables()
    {
        return array_keys( self::definition() );
    }

    /** @return string the share/db_schema.dba file content */
    public static function dbaText()
    {
        $schema = self::definition();
        ksort( $schema );
        $schema['_info'] = array( 'format' => 'generic' );
        return "<?php\n"
             . "// The database schema of expmcp: generated from expMcpSchema::definition(). Do not edit by hand.\n"
             . '$schema = ' . var_export( $schema, true ) . ";\n\n?>\n";
    }

    /**
     * The schema handler for an engine (mysql, postgresql, sqlite, oracle).
     * @return eZDBSchemaInterface|null
     */
    public static function handler( $engine, array $schema, $db = null )
    {
        $classes = array( 'mysql' => 'eZMysqlSchema', 'postgresql' => 'eZPgsqlSchema',
                          'sqlite' => 'eZSQLiteSchema', 'oracle' => 'eZOracleSchema' );
        if ( !isset( $classes[$engine] ) )
        {
            return null;
        }
        $class = $classes[$engine];
        if ( !class_exists( $class ) && $engine === 'oracle' )
        {
            $file = eZExtension::baseDirectory() . '/ezoracle/ezdb/dbms-schema/ezoracleschema.php';
            if ( is_file( $file ) )
            {
                require_once $file;
            }
        }
        if ( !class_exists( $class ) )
        {
            return null;
        }
        return new $class( array( 'schema' => $schema, 'instance' => $db, 'type' => $engine ) );
    }

    /** @return string[] the statements of the engine for the given tables (all when empty) */
    public static function sqlStatements( $engine, array $tables = array() )
    {
        $schema = self::definition();
        $handler = self::handler( $engine, $schema );
        if ( !$handler )
        {
            return array();
        }
        $local = $schema;
        $local['_info'] = array( 'format' => 'generic' );
        $handler->transformSchema( $local, true );
        unset( $local['_info'] );

        $out = array();
        foreach ( $local as $table => $def )
        {
            if ( $tables && !in_array( $table, $tables, true ) )
            {
                continue;
            }
            $options = array( 'format' => 'local', 'table_type' => $engine === 'mysql' ? 'innodb' : '' );
            foreach ( $handler->generateTableSQLList( $table, $def, $options, false ) as $statement )
            {
                $statement = trim( $statement );
                // PL/SQL blocks (Oracle sequences and triggers) end in "END;", which belongs to them
                if ( !preg_match( '/^(BEGIN\b|CREATE OR REPLACE TRIGGER\b)/i', $statement ) )
                {
                    $statement = rtrim( $statement, ';' );
                }
                if ( $statement !== '' )
                {
                    $out[] = $statement;
                }
            }
        }
        return $out;
    }

    /** @return string engine name of a database connection */
    public static function engineOf( eZDBInterface $db )
    {
        $name = strtolower( (string) $db->databaseName() );
        if ( $name === 'pgsql' )
        {
            return 'postgresql';
        }
        if ( strpos( $name, 'sqlite' ) === 0 )
        {
            return 'sqlite';
        }
        return $name;
    }

    /**
     * The expmcp tables that exist. eZTableList() of the drivers lists only
     * tables named ez*, so each engine is asked directly.
     * @return string[]
     */
    public static function existingTables( $db = null )
    {
        $db = $db ?: eZDB::instance();
        switch ( self::engineOf( $db ) )
        {
            case 'sqlite':
                $sql = "SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'expmcp%'";
                break;
            case 'mysql':
                $sql = "SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'expmcp%'";
                break;
            case 'postgresql':
                $sql = "SELECT relname AS name FROM pg_class WHERE relkind = 'r' AND relname LIKE 'expmcp%'";
                break;
            case 'oracle':
                $sql = "SELECT LOWER(table_name) AS name FROM user_tables WHERE table_name LIKE 'EXPMCP%'";
                break;
            default:
                return array_values( array_intersect( self::tables(), array_map( 'strtolower', array_keys( $db->eZTableList() ) ) ) );
        }
        $names = array();
        foreach ( (array) $db->arrayQuery( $sql ) as $row )
        {
            $row = array_change_key_case( $row, CASE_LOWER );
            $names[] = strtolower( (string) ( isset( $row['name'] ) ? $row['name'] : reset( $row ) ) );
        }
        return array_values( array_intersect( self::tables(), $names ) );
    }

    /** @return string[] the expmcp tables missing in the database */
    public static function missingTables( $db = null )
    {
        $db = $db ?: eZDB::instance();
        return array_values( array_diff( self::tables(), self::existingTables( $db ) ) );
    }

    /**
     * Creates the missing tables (idempotent).
     * @return string[] the tables created
     */
    public static function ensure( $db = null )
    {
        $db = $db ?: eZDB::instance();
        $missing = self::missingTables( $db );
        if ( !$missing )
        {
            return array();
        }
        $engine = self::engineOf( $db );
        $statements = self::sqlStatements( $engine, $missing );
        if ( !$statements )
        {
            throw new RuntimeException( "No schema handler for the database engine $engine" );
        }
        foreach ( $statements as $statement )
        {
            if ( $db->query( $statement ) === false )
            {
                throw new RuntimeException( $engine . ': ' . substr( $statement, 0, 80 ) );
            }
        }
        return array_values( array_diff( $missing, self::missingTables( $db ) ) );
    }

    /**
     * Creates the missing tables, or only lists what that would run.
     * @param bool $dryRun return the statements and change nothing
     * @return string[] the statements of a dry run, otherwise the tables created
     */
    public static function install( $db = null, $dryRun = false )
    {
        $db = $db ?: eZDB::instance();
        if ( !$dryRun )
        {
            return self::ensure( $db );
        }
        $missing = self::missingTables( $db );
        return $missing ? self::sqlStatements( self::engineOf( $db ), $missing ) : array();
    }

    /**
     * The command ext:expmcp:schema. Always says which siteaccess and database it looked at.
     * @param array $options check, install, dry-run, write-files (truthy values)
     * @return int exit code: 0 when nothing is missing afterwards (or a dry run/write-files succeeded), 1 otherwise
     */
    public static function run( array $options, eZCLI $cli )
    {
        if ( !empty( $options['write-files'] ) )
        {
            return self::writeFiles( $cli );
        }
        $db = eZDB::instance();
        $access = isset( $GLOBALS['eZCurrentAccess']['name'] ) ? $GLOBALS['eZCurrentAccess']['name'] : '-';
        $cli->output( 'siteaccess: ' . $access );
        $cli->output( 'database: ' . $db->DB . ' (' . self::engineOf( $db ) . ')' );
        $cli->output( 'no other siteaccess was looked at' );

        $missing = self::missingTables( $db );
        if ( !empty( $options['install'] ) )
        {
            if ( !empty( $options['dry-run'] ) )
            {
                foreach ( self::install( $db, true ) as $statement )
                {
                    $cli->output( $statement . ';' );
                }
                $cli->output( $missing ? 'dry run: nothing was changed, missing: ' . implode( ', ', $missing )
                                       : 'dry run: nothing to create' );
                return 0;
            }
            try
            {
                foreach ( self::install( $db, false ) as $table )
                {
                    $cli->output( "created $table" );
                }
            }
            catch ( RuntimeException $e )
            {
                $cli->error( 'FAIL ' . $e->getMessage() );
                return 1;
            }
            $missing = self::missingTables( $db );
        }
        if ( $missing )
        {
            $cli->output( 'FAIL missing: ' . implode( ', ', $missing ) );
            if ( empty( $options['install'] ) )
            {
                $cli->output( 'run with --install to create them' );
            }
            return 1;
        }
        $cli->output( 'PASS the tables ' . implode( ', ', self::tables() ) . ' exist' );
        return 0;
    }

    /**
     * The content of sql/<engine>/schema.sql. A PL/SQL block already ends in "END;" and is closed with a "/" line
     * for SQL*Plus; every other statement gets its ";".
     * @return string empty when the engine has no schema handler
     */
    public static function sqlFileText( $engine )
    {
        $statements = self::sqlStatements( $engine );
        if ( !$statements )
        {
            return '';
        }
        $text = "-- expmcp: the tables " . implode( ', ', self::tables() ) . " ($engine).\n"
              . "-- Generated from expMcpSchema::definition() by bin/php/schema.php --write-files;\n"
              . "-- ext:expmcp:schema --install creates the same tables in a running installation.\n\n";
        foreach ( $statements as $statement )
        {
            if ( preg_match( '/\bEND;$/', $statement ) )
            {
                $text .= $statement . "\n/\n\n";
                continue;
            }
            $text .= $statement . ";\n" . ( preg_match( '/^CREATE TABLE/i', $statement ) ? "\n" : '' );
        }
        return $text;
    }

    /**
     * Writes share/db_schema.dba and sql/<engine>/schema.sql from definition(). Needs no database.
     * @return int
     */
    public static function writeFiles( eZCLI $cli )
    {
        $base = dirname( __DIR__ );
        $write = function ( $file, $text ) use ( $cli )
        {
            if ( !is_dir( dirname( $file ) ) )
            {
                mkdir( dirname( $file ), 0755, true );
            }
            return file_put_contents( $file, $text ) !== false;
        };
        $failed = false;
        if ( $write( "$base/share/db_schema.dba", self::dbaText() ) )
        {
            $cli->output( 'PASS wrote share/db_schema.dba' );
        }
        else
        {
            $cli->error( 'FAIL share/db_schema.dba could not be written' );
            $failed = true;
        }
        foreach ( array( 'mysql', 'postgresql', 'sqlite', 'oracle' ) as $engine )
        {
            $statements = self::sqlStatements( $engine );
            if ( !$statements )
            {
                $cli->output( "SKIP sql/$engine/schema.sql: no schema handler for $engine" );
                continue;
            }
            $text = self::sqlFileText( $engine );
            if ( $write( "$base/sql/$engine/schema.sql", $text ) )
            {
                $cli->output( "PASS wrote sql/$engine/schema.sql (" . count( $statements ) . ' statements)' );
            }
            else
            {
                $cli->error( "FAIL sql/$engine/schema.sql could not be written" );
                $failed = true;
            }
        }
        return $failed ? 1 : 0;
    }
}
