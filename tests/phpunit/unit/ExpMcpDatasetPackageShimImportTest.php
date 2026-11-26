<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Import side of the package shim: the file map of one attribute
 * value and the named copies image datatypes need, because
 * eZImageAliasHandler::initializeFromFile() takes the stored file name from
 * the path it is given.
 */
final class ExpMcpDatasetPackageShimImportTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/expmcp-shim-' . bin2hex( random_bytes( 6 ) );
        mkdir( $this->dir . '/files', 0700, true );
        file_put_contents( $this->dir . '/files/' . str_repeat( 'a', 40 ) . '.png', 'PNGDATA' );
        file_put_contents( $this->dir . '/files/' . str_repeat( 'b', 40 ) . '.pdf', '%PDF-1.4' );
    }

    protected function tearDown(): void
    {
        $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->dir, FilesystemIterator::SKIP_DOTS ),
                                             RecursiveIteratorIterator::CHILD_FIRST );
        foreach ( $it as $file )
        {
            $file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
        }
        rmdir( $this->dir );
    }

    public function testValueFilesAnswerANamedCopyWithTheSameBytes(): void
    {
        $key  = str_repeat( 'a', 40 );
        $shim = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, $this->dir );
        self::assertSame( 1, $shim->setValueFiles( array(
            $key => array( 'package_path' => 'files/' . $key . '.png', 'name' => 'file-3.png', 'width' => 10 ),
        ) ) );

        $path = $shim->simpleFilePath( $key );
        self::assertSame( 'file-3.png', basename( (string)$path ) );
        self::assertStringStartsWith( $this->dir . '/.staged/', (string)$path );
        self::assertSame( 'PNGDATA', file_get_contents( (string)$path ) );
        self::assertSame( $path, $shim->simpleFilePath( $key ), 'the copy is made once per key' );

        self::assertSame( 1, $shim->clearStaged() );
        self::assertFileDoesNotExist( (string)$path );
        self::assertDirectoryDoesNotExist( $this->dir . '/.staged' );
        self::assertFileExists( $this->dir . '/files/' . $key . '.png', 'the package file stays' );
    }

    public function testPlainStringEntriesAndUnsafeNamesAnswerThePackagePath(): void
    {
        $a    = str_repeat( 'a', 40 );
        $b    = str_repeat( 'b', 40 );
        $shim = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, $this->dir );
        $shim->setValueFiles( array(
            $a => array( 'package_path' => 'files/' . $a . '.png', 'name' => '../evil.png' ),
            $b => 'files/' . $b . '.pdf',
        ) );
        self::assertSame( $this->dir . '/files/' . $a . '.png', $shim->simpleFilePath( $a ) );
        self::assertSame( $this->dir . '/files/' . $b . '.pdf', $shim->simpleFilePath( $b ) );
        self::assertSame( 0, $shim->clearStaged() );
    }

    public function testEachValueReplacesTheMapOfThePreviousOne(): void
    {
        $a    = str_repeat( 'a', 40 );
        $shim = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, $this->dir );
        $shim->setValueFiles( array( $a => array( 'package_path' => 'files/' . $a . '.png', 'name' => 'file-1.png' ) ) );
        self::assertSame( 'file-1.png', basename( (string)$shim->simpleFilePath( $a ) ) );
        // Same placeholder bytes (same key) in a second image of the object, other name.
        $shim->setValueFiles( array( $a => array( 'package_path' => 'files/' . $a . '.png', 'name' => 'file-2.png' ) ) );
        self::assertSame( 'file-2.png', basename( (string)$shim->simpleFilePath( $a ) ) );
        self::assertSame( 2, $shim->clearStaged() );
    }

    public function testMissingPackageFileAndExportModeAnswerNoCopy(): void
    {
        $shim = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, $this->dir );
        $shim->setValueFiles( array( 'k' => array( 'package_path' => 'files/missing.png', 'name' => 'file-1.png' ) ) );
        self::assertSame( $this->dir . '/files/missing.png', $shim->simpleFilePath( 'k' ) );
        self::assertDirectoryDoesNotExist( $this->dir . '/.staged' );

        $export = new expMcpDatasetPackageShim();
        $export->setValueFiles( array( 'k' => array( 'package_path' => 'files/x.png', 'name' => 'file-1.png' ) ) );
        self::assertNull( $export->simpleFilePath( 'k' ) );
    }

    public function testStagingDirectoryCanBeChosen(): void
    {
        $a    = str_repeat( 'a', 40 );
        $shim = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, $this->dir, $this->dir . '/elsewhere' );
        $shim->setValueFiles( array( $a => array( 'package_path' => 'files/' . $a . '.png', 'name' => 'file-9.png' ) ) );
        self::assertStringStartsWith( $this->dir . '/elsewhere/', (string)$shim->simpleFilePath( $a ) );
        $shim->clearStaged();
    }

    public function testFactoryUsesTheFilesOfOneValue(): void
    {
        $a    = str_repeat( 'a', 40 );
        $shim = new expMcpDatasetPackageShim( expMcpDatasetPackageShim::MODE_IMPORT, $this->dir );
        self::assertFalse( expMcpDatasetObjectFactory::useValueFiles( $shim, array( 'serialized' => '<x/>' ) ) );
        self::assertFalse( expMcpDatasetObjectFactory::useValueFiles( null, array( 'files' => array( $a => 'files/' . $a . '.png' ) ) ) );
        self::assertTrue( expMcpDatasetObjectFactory::useValueFiles( $shim, array(
            'files' => array( $a => array( 'package_path' => 'files/' . $a . '.png', 'name' => 'file-4.png' ) ),
        ) ) );
        self::assertSame( 'file-4.png', basename( (string)$shim->simpleFilePath( $a ) ) );
        $shim->clearStaged();
    }

    public function testRepeatedImportLeavesStoredFilesAlone(): void
    {
        $a = str_repeat( 'a', 40 );
        $files = array( $a => array( 'package_path' => 'files/' . $a . '.png', 'sha1' => $a, 'name' => 'file-1.png' ) );
        self::assertTrue( expMcpDatasetStepTree::filesAlreadyStored( $files, array( array( 'sha1' => $a, 'name' => 'file-1.png' ) ) ) );
        self::assertFalse( expMcpDatasetStepTree::filesAlreadyStored( $files, array( array( 'sha1' => $a, 'name' => 'file-2.png' ) ) ), 'other name' );
        self::assertFalse( expMcpDatasetStepTree::filesAlreadyStored( $files, array( array( 'sha1' => str_repeat( 'b', 40 ), 'name' => 'file-1.png' ) ) ), 'other bytes' );
        self::assertFalse( expMcpDatasetStepTree::filesAlreadyStored( $files, array() ), 'nothing stored' );
        self::assertFalse( expMcpDatasetStepTree::filesAlreadyStored( array( $a => 'files/' . $a . '.png' ), array( array( 'sha1' => $a, 'name' => '' ) ) ),
                           'a bare path carries no sha1: written again' );
    }
}
