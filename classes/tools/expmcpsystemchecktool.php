<?php
/**
 * exp_system_check — the health checks of the setup wizard and the upgrade
 * check, as data: PHP and its extensions, the read-only setup tests, file
 * consistency against share/filelist.md5, schema consistency, translation
 * files.
 *
 * Read-only and bounded:
 *  - setup tests: only the tests that read; the ones that write test files
 *    (directory and settings permissions), fetch a URL or run a program are
 *    listed as skipped;
 *  - files: hashes at most [ToolSettings] ScanMaxFiles files and stops after
 *    a time budget; a cut run says "truncated" and passes no verdict;
 *  - nothing reports a database password or other connection secret.
 */
class expMcpSystemCheckTool extends expMcpToolBase
{
    const ACTIONS = array( 'php', 'setup_tests', 'files', 'schema', 'translations' );

    /** Actions that need an optional part (a key of expMcpToolBase::FEATURES). */
    const ACTION_FEATURES = array( 'files' => 'fileconsistency', 'schema' => 'schemaconsistency' );

    /**
     * The actions this installation can run; see
     * expMcpDbSchemaTool::availableActions().
     *
     * @return string[]
     */
    public static function availableActions()
    {
        return self::actionsWithFeatures( self::ACTIONS, self::ACTION_FEATURES );
    }

    /** Setup tests that only read the running PHP and settings. */
    const SAFE_TESTS = array(
        'phpversion', 'variables_order', 'php_session', 'database_extensions', 'database_all_extensions',
        'php_magicquotes', 'magic_quotes_runtime', 'php_register_globals', 'mbstring_extension', 'curl_extension',
        'zlib_extension', 'dom_extension', 'iconv_extension', 'intl_extension', 'xsl_extension', 'file_upload',
        'open_basedir', 'safe_mode', 'imagegd_extension', 'texttoimage_functions', 'memory_limit', 'execution_time',
        'timezone', 'ezcversion',
    );

    /** Seconds the files check may take. */
    const FILES_TIME_BUDGET = 20;

    public static function description()
    {
        return 'Health checks. "php" the PHP version, extensions and limits; "setup_tests" the read-only tests '
             . 'of the setup wizard (tests that write, fetch or execute are skipped and listed); "files" compares '
             . 'files with share/filelist.md5 (bounded by [ToolSettings] ScanMaxFiles and a time budget, says '
             . '"truncated" when cut; needs the kernel class expFileConsistencyReport); "schema" summarises the '
             . 'database against the shipped schema (details: exp_db_schema diff; needs the kernel class '
             . 'expSchemaConsistencyReport); "translations" the translation files of the site languages. An action '
             . 'whose kernel class is missing is not offered.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array( 'type' => 'string', 'enum' => self::availableActions(), 'description' => 'Default "php".' ),
                'limit'  => array( 'type' => 'integer', 'description' => 'files: problem paths to list.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $limit = null )
    {
        return $this->guard( function () use ( $action, $limit ) {
            switch ( $action ?? 'php' )
            {
                case 'php':
                    return $this->php();
                case 'setup_tests':
                    return $this->setupTests();
                case 'files':
                    return $this->files( $this->clampLimit( $limit ) );
                case 'schema':
                    return $this->schema();
                case 'translations':
                    return $this->translations();
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::availableActions() );
            }
        } );
    }

    private function php()
    {
        $opcache = function_exists( 'opcache_get_status' ) ? @opcache_get_status( false ) : false;

        return array(
            'version'    => PHP_VERSION,
            'sapi'       => PHP_SAPI,
            'os'         => PHP_OS_FAMILY,
            'extensions' => array_values( array_map( 'strtolower', get_loaded_extensions() ) ),
            'settings'   => array(
                'memory_limit'        => ini_get( 'memory_limit' ),
                'max_execution_time'  => ini_get( 'max_execution_time' ),
                'upload_max_filesize' => ini_get( 'upload_max_filesize' ),
                'post_max_size'       => ini_get( 'post_max_size' ),
                'date.timezone'       => ini_get( 'date.timezone' ),
                'open_basedir'        => ini_get( 'open_basedir' ) !== '' ? 'set' : '',
                'display_errors'      => ini_get( 'display_errors' ),
            ),
            'opcache'    => is_array( $opcache ) ? array( 'enabled' => (bool)( $opcache['opcache_enabled'] ?? false ) ) : array( 'enabled' => false ),
            'note'       => 'The MCP server runs on the command line PHP; the web server may run another PHP with other settings.',
        );
    }

    private function setupTests()
    {
        $file = 'kernel/setup/ezsetuptests.php';
        if ( !is_file( $file ) )
        {
            return $this->unavailable( 'the setup tests (kernel/setup/ezsetuptests.php)', 'The setup tests' );
        }
        include_once $file;
        if ( !function_exists( 'eZSetupTestTable' ) )
        {
            return array( 'error' => 'The setup tests could not be loaded.' );
        }

        $results = array();
        $skipped = array();
        foreach ( eZSetupTestTable() as $name => $info )
        {
            if ( !in_array( $name, self::SAFE_TESTS, true ) )
            {
                $skipped[] = $name;
                continue;
            }
            $function = $info[0];
            if ( !function_exists( $function ) )
            {
                $skipped[] = $name;
                continue;
            }
            try
            {
                $result = $function( $name );
            }
            catch ( Throwable $e )
            {
                $results[] = array( 'test' => $name, 'passed' => false, 'error' => $e->getMessage() );
                continue;
            }
            $row = array( 'test' => $name, 'passed' => (bool)( $result['result'] ?? false ) );
            foreach ( array( 'found', 'required', 'needed_version', 'current_version', 'warning_version', 'failed_list', 'extension_list' ) as $key )
            {
                if ( isset( $result[$key] ) && ( is_scalar( $result[$key] ) || is_array( $result[$key] ) ) )
                {
                    $row[$key] = $result[$key];
                }
            }
            $results[] = $row;
        }

        $failed = array_values( array_column( array_filter( $results, static function ( $r ) { return !$r['passed']; } ), 'test' ) );

        return array(
            'passed'  => $failed === array(),
            'failed'  => $failed,
            'tests'   => $results,
            'skipped' => $skipped,
            'note'    => 'Skipped tests write test files, fetch a URL or run a program; run them in the setup wizard.',
        );
    }

    private function files( $limit )
    {
        if ( !class_exists( 'expFileConsistencyReport' ) )
        {
            return $this->unavailable( 'expFileConsistencyReport (Exponential 6)', 'The file check' );
        }

        $max      = max( 1, (int)$this->setting( 'ToolSettings', 'ScanMaxFiles', 20000 ) );
        $deadline = microtime( true ) + self::FILES_TIME_BUDGET;
        $hashed   = 0;
        $hasher   = static function ( $file ) use ( &$hashed, $max, $deadline ) {
            if ( ++$hashed > $max || microtime( true ) > $deadline )
            {
                throw new expMcpScanBudgetException( 'budget' );
            }

            return is_readable( $file ) ? md5_file( $file ) : false;
        };

        $extensions = array();
        foreach ( eZExtension::activeExtensions() as $extension )
        {
            $path = eZExtension::extensionPath( $extension );
            if ( $path !== false )
            {
                $extensions[$extension] = $this->relativePath( $path );
            }
        }

        // The manifests forInstallation() reads, on a report with the
        // bounded hasher.
        $root    = expMcpBootstrap::rootDir() ?: '.';
        $rebuilt = new expFileConsistencyReport( $root, $hasher );
        $rebuilt->addManifest( 'exponential', expFileConsistencyReport::MANIFEST_FILE, '', 'Exponential', 'root', true );
        $manifests = array( 'exponential' );
        foreach ( $extensions as $name => $directory )
        {
            $directory = rtrim( (string)$directory, '/' ) . '/';
            if ( is_file( $root . '/' . $directory . expFileConsistencyReport::MANIFEST_FILE ) )
            {
                $rebuilt->addManifest( (string)$name, $directory . expFileConsistencyReport::MANIFEST_FILE, $directory, (string)$name, 'extension', false );
                $manifests[] = (string)$name;
            }
        }

        try
        {
            $result = $rebuilt->run();
        }
        catch ( expMcpScanBudgetException $e )
        {
            return array(
                'truncated' => true,
                'hashed'    => $hashed - 1,
                'limit'     => $max,
                'seconds'   => self::FILES_TIME_BUDGET,
                'manifests' => $manifests,
                'note'      => 'Stopped at [ToolSettings] ScanMaxFiles or the time budget; no verdict. The upgrade '
                             . 'check of the administration or bin/php/checkmanifest.php checks every file.',
            );
        }

        $problems = array();
        foreach ( (array)( $result['items'] ?? array() ) as $item )
        {
            if ( in_array( $item['state'] ?? '', array( 'modified', 'missing', 'unreadable' ), true ) )
            {
                $problems[] = array( 'state' => $item['state'], 'path' => (string)( $item['path'] ?? '' ), 'manifest' => (string)( $item['manifest'] ?? '' ) );
            }
        }

        return array(
            'truncated'      => false,
            'status'         => (string)$result['status'],
            'failure'        => (string)$result['failure'],
            'checked'        => (int)$result['checked'],
            'problems'       => (int)$result['problems'],
            'notes'          => (int)$result['notes'],
            'counts'         => (array)$result['counts'],
            'problem_paths'  => array_slice( $problems, 0, $limit ),
            'seconds'        => $result['seconds'],
        );
    }

    private function schema()
    {
        if ( !class_exists( 'expSchemaConsistencyReport' ) )
        {
            return $this->unavailable( 'expSchemaConsistencyReport (Exponential 6)', 'The schema check' );
        }
        $result = (array)expSchemaConsistencyReport::collect()->result();

        return array(
            'status'  => (string)( $result['status'] ?? '' ),
            'failure' => (string)( $result['failure'] ?? '' ),
            'engine'  => (string)( $result['engine'] ?? '' ),
            'counts'  => (array)( $result['counts'] ?? array() ),
            'seconds' => $result['seconds'] ?? null,
            'hint'    => 'exp_db_schema with action "diff" lists the tables and the upgrade SQL.',
        );
    }

    private function translations()
    {
        $site    = eZINI::instance( 'site.ini' );
        $locales = array_values( array_unique( array_filter( array_merge(
            array( (string)$site->variable( 'RegionalSettings', 'Locale' ) ),
            (array)( $site->hasVariable( 'RegionalSettings', 'SiteLanguageList' ) ? $site->variable( 'RegionalSettings', 'SiteLanguageList' ) : array() )
        ) ) ) );

        $dirs = array( 'share/translations' );
        foreach ( (array)( $site->hasVariable( 'RegionalSettings', 'TranslationExtensions' ) ? $site->variable( 'RegionalSettings', 'TranslationExtensions' ) : array() ) as $extension )
        {
            $path = eZExtension::extensionPath( $extension );
            if ( $path !== false )
            {
                $dirs[] = $this->relativePath( $path ) . '/translations';
            }
        }

        $rows = array();
        foreach ( $locales as $locale )
        {
            foreach ( $dirs as $dir )
            {
                $file = $dir . '/' . $locale . '/translation.ts';
                $row  = array( 'locale' => $locale, 'file' => $file, 'exists' => is_file( $file ) );
                if ( $row['exists'] )
                {
                    $row += self::tsStats( $file );
                }
                $rows[] = $row;
            }
        }

        $broken = array_values( array_filter( $rows, static function ( $r ) { return $r['exists'] && empty( $r['valid'] ); } ) );

        return array(
            'locales'       => $locales,
            'files'         => count( $rows ),
            'present'       => count( array_filter( $rows, static function ( $r ) { return $r['exists']; } ) ),
            'invalid'       => count( $broken ),
            'items'         => array_slice( $rows, 0, 200 ),
        );
    }

    private static function tsStats( $file )
    {
        $previous = libxml_use_internal_errors( true );
        $dom      = new DOMDocument();
        $ok       = @$dom->load( $file, LIBXML_NONET );
        libxml_clear_errors();
        libxml_use_internal_errors( $previous );
        if ( !$ok )
        {
            return array( 'valid' => false );
        }
        $messages   = $dom->getElementsByTagName( 'message' )->length;
        $unfinished = 0;
        foreach ( $dom->getElementsByTagName( 'translation' ) as $t )
        {
            if ( $t->getAttribute( 'type' ) === 'unfinished' || trim( $t->textContent ) === '' )
            {
                $unfinished++;
            }
        }

        return array( 'valid' => true, 'contexts' => $dom->getElementsByTagName( 'context' )->length,
                      'messages' => $messages, 'unfinished' => $unfinished );
    }
}

/**
 * Stops a bounded file check from inside the hasher.
 */
class expMcpScanBudgetException extends RuntimeException
{
}
