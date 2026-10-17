<?php
/**
 * The state directory of Setup > MCP (var/mcp: the self-test, the cached tool and settings lists) stays writable for
 * the web server when root writes there too. PHP-FPM runs as the site user; a CLI run and Velocity's workers run as
 * root. A directory or file root created belonged to root, and the web server could no longer store its state.
 *
 * - The directory and its files are group-writable, whatever [FileSettings] StorageDirPermissions and
 *   StorageFilePermissions narrow them to.
 * - Run as root: the directory expMcpAdmin::prepareStateDir() creates, the files writeStateFile() writes and the files
 *   root owned there before belong to the owner and group of the directory that holds it (var/, the site's), with the
 *   group bits set; a symlink in it is never followed.
 *
 * The root cases are skipped when the test does not run as root. The scratch directories go below EXPMCP_TEST_TMP
 * (default: the system's temporary directory) and are removed afterwards.
 *
 * Run: vendor/bin/phpunit --no-coverage --bootstrap extension/expmcp/tests/phpunit/bootstrap.php extension/expmcp/tests/phpunit/unit/ExpMcpStateDirOwnershipTest.php
 *
 * @copyright Copyright (C) 1998 - 2026 7x & Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tests
 */

require_once dirname( __DIR__, 3 ) . '/classes/admin/expmcpadmin.php';

final class ExpMcpStateDirOwnershipTest extends PHPUnit\Framework\TestCase
{
    /** The owner the "site" gets in the root cases: nobody, never root */
    const SITE_UID = 65534;
    const SITE_GID = 65534;

    private $base;

    protected function setUp(): void
    {
        eZINI::reset();
        $tmp = getenv( 'EXPMCP_TEST_TMP' ) ?: sys_get_temp_dir();
        $this->base = rtrim( $tmp, '/' ) . '/expmcp-statedir-' . getmypid() . '-' . mt_rand( 1000, 9999 );
        $this->assertTrue( mkdir( $this->base, 0755, true ), 'scratch directory' );
    }

    protected function tearDown(): void
    {
        $this->remove( $this->base );
        eZINI::reset();
    }

    public function testModesAreGroupWritableWhateverTheSettingsSay(): void
    {
        $this->assertSame( 0770, expMcpAdmin::dirPermissions() );
        $this->assertSame( 0660, expMcpAdmin::filePermissions() );

        eZINI::$fixtures['site.ini'] = array( 'values' => array( 'FileSettings' => array(
            'StorageDirPermissions' => '0750', 'StorageFilePermissions' => '0640' ) ) );
        $this->assertSame( 0770, expMcpAdmin::dirPermissions() );
        $this->assertSame( 0660, expMcpAdmin::filePermissions() );

        eZINI::reset();
        eZINI::$fixtures['site.ini'] = array( 'values' => array( 'FileSettings' => array(
            'StorageDirPermissions' => '0777', 'StorageFilePermissions' => '0666' ) ) );
        $this->assertSame( 0770, expMcpAdmin::dirPermissions(), 'never shared with others' );
        $this->assertSame( 0660, expMcpAdmin::filePermissions(), 'never shared with others' );
    }

    public function testDirectoryIsCreatedGroupWritable(): void
    {
        $dir = $this->base . '/var/mcp';
        $this->assertTrue( expMcpAdmin::prepareStateDir( $dir ) );
        $this->assertDirectoryExists( $dir );
        $this->assertSame( 0070, fileperms( $dir ) & 0070, 'group rwx' );
        $this->assertSame( 0, fileperms( $dir ) & 0007, 'nothing for others' );

        $this->assertTrue( expMcpAdmin::writeStateFile( $dir, 'tools/admin', array( 'a' => 1 ) ) );
        $file = $dir . '/tools_admin.json';
        $this->assertSame( array( 'a' => 1 ), json_decode( (string)file_get_contents( $file ), true ) );
        $this->assertSame( 0660, fileperms( $file ) & 0777 );
    }

    public function testRootGivesANewDirectoryAndItsFilesToTheSite(): void
    {
        $this->requireRoot();
        $var = $this->base . '/var';
        mkdir( $var, 0755 );
        $this->assertTrue( chown( $var, self::SITE_UID ) && chgrp( $var, self::SITE_GID ) );

        $dir = $var . '/mcp';
        $this->assertTrue( expMcpAdmin::prepareStateDir( $dir ) );
        clearstatcache();
        $this->assertSame( self::SITE_UID, fileowner( $dir ) );
        $this->assertSame( self::SITE_GID, filegroup( $dir ) );
        $this->assertSame( 0070, fileperms( $dir ) & 0070 );

        $this->assertTrue( expMcpAdmin::writeStateFile( $dir, 'selftest-last', array( 'ok' => true ) ) );
        $file = $dir . '/selftest-last.json';
        clearstatcache();
        $this->assertSame( self::SITE_UID, fileowner( $file ) );
        $this->assertSame( self::SITE_GID, filegroup( $file ) );
        $this->assertSame( 0660, fileperms( $file ) & 0777 );
        $this->assertSame( array(), glob( $dir . '/state-*' ) ?: array(), 'no temporary file left' );
    }

    public function testRootHandsBackWhatItOwnedBefore(): void
    {
        $this->requireRoot();
        $var = $this->base . '/var';
        $dir = $var . '/mcp';
        mkdir( $dir, 0700, true );
        $this->assertTrue( chown( $var, self::SITE_UID ) && chgrp( $var, self::SITE_GID ) );
        file_put_contents( $dir . '/settings-admin.json', '{}' );
        chmod( $dir . '/settings-admin.json', 0600 );
        // a file outside, linked from inside: never changed through the link
        $outside = $this->base . '/outside.txt';
        file_put_contents( $outside, 'x' );
        chmod( $outside, 0600 );
        symlink( $outside, $dir . '/link.json' );

        $this->assertTrue( expMcpAdmin::prepareStateDir( $dir ) );
        clearstatcache();
        $this->assertSame( self::SITE_UID, fileowner( $dir ) );
        $this->assertSame( 0070, fileperms( $dir ) & 0070 );
        $this->assertSame( self::SITE_UID, fileowner( $dir . '/settings-admin.json' ) );
        $this->assertSame( self::SITE_GID, filegroup( $dir . '/settings-admin.json' ) );
        $this->assertSame( 0660, fileperms( $dir . '/settings-admin.json' ) & 0777 );
        $this->assertSame( 0, fileowner( $outside ), 'the link target stays as it was' );
        $this->assertSame( 0600, fileperms( $outside ) & 0777 );
        $this->assertSame( 0, lstat( $dir . '/link.json' )['uid'], 'the link itself is left alone' );
    }

    public function testNothingIsHandedToRoot(): void
    {
        $this->requireRoot();
        // var/ owned by root: there is no site owner to hand anything to
        $dir = $this->base . '/var/mcp';
        $this->assertTrue( expMcpAdmin::prepareStateDir( $dir ) );
        $this->assertNull( expMcpAdmin::siteOwner( $dir ) );
        $this->assertSame( 0, fileowner( $dir ) );
        $this->assertSame( 0070, fileperms( $dir ) & 0070 );
    }

    private function requireRoot(): void
    {
        if ( !function_exists( 'posix_geteuid' ) || posix_geteuid() !== 0 )
        {
            $this->markTestSkipped( 'changing an owner needs root' );
        }
    }

    private function remove( $path ): void
    {
        if ( is_link( $path ) || is_file( $path ) )
        {
            unlink( $path );
            return;
        }
        if ( !is_dir( $path ) )
        {
            return;
        }
        foreach ( array_diff( scandir( $path ) ?: array(), array( '.', '..' ) ) as $entry )
        {
            $this->remove( $path . '/' . $entry );
        }
        rmdir( $path );
    }
}
