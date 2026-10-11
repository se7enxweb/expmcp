<?php
/**
 * exp_template_inspect — the override rules of override.ini as the design
 * resource resolves them, a syntax check of one template file, and the
 * templates a design base provides.
 *
 * exp_template_resolve answers "which file renders this"; this tool answers
 * "which rules are there" and "does this file parse".
 *
 * "check" parses the template with caching and compiling switched off
 * (eZTemplate::validateTemplateFile()), so it writes no compiled template.
 * "overrides" builds the design resource's override array, which the kernel
 * caches in memory for the process.
 */
class expMcpTemplateInspectTool extends expMcpToolBase
{
    const ACTIONS = array( 'overrides', 'check', 'list' );

    public static function description()
    {
        return 'Template overrides and template syntax. "overrides" lists the override rules of override.ini for '
             . 'the siteaccess, with their source, match file and conditions (filter by template); "check" parses one '
             . 'template file and reports errors and warnings without compiling it (file, relative to the root); '
             . '"list" lists the templates of the design bases (filter by path, design).';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'   => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Default "overrides".' ),
                'template' => array( 'type' => 'string', 'description' => 'overrides: only rules for this source template, e.g. node/view/full.tpl; list: only paths containing this.' ),
                'file'     => array( 'type' => 'string', 'description' => 'check: the template file relative to the root, e.g. design/standard/templates/node/view/full.tpl.' ),
                'design'   => array( 'type' => 'string', 'description' => 'list: only this design (directory name below design/ or extension/*/design/).' ),
                'limit'    => array( 'type' => 'integer', 'description' => 'Rows per page.' ),
                'offset'   => array( 'type' => 'integer', 'description' => 'Rows to skip.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $template = null, $file = null, $design = null, $limit = null, $offset = null )
    {
        return $this->guard( function () use ( $action, $template, $file, $design, $limit, $offset ) {
            $limit  = $this->clampLimit( $limit );
            $offset = max( 0, (int)$offset );
            switch ( $action ?? 'overrides' )
            {
                case 'overrides':
                    return $this->overrides( $template, $limit, $offset );
                case 'check':
                    return $this->check( $file );
                case 'list':
                    return $this->listTemplates( $template, $design, $limit, $offset );
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
            }
        } );
    }

    private function overrides( $template, $limit, $offset )
    {
        $ini  = eZINI::instance( 'override.ini' );
        $rows = array();
        foreach ( (array)$ini->groups() as $name => $settings )
        {
            $source = (string)( $settings['Source'] ?? '' );
            if ( $template !== null && $template !== '' && ltrim( $source, '/' ) !== ltrim( (string)$template, '/' ) )
            {
                continue;
            }
            $rows[] = array(
                'name'       => (string)$name,
                'source'     => $source,
                'match_file' => (string)( $settings['MatchFile'] ?? '' ),
                'subdir'     => (string)( $settings['Subdir'] ?? '' ),
                'priority'   => isset( $settings['Priority'] ) && $settings['Priority'] !== '' ? (int)$settings['Priority'] : null,
                'conditions' => (array)( $settings['Match'] ?? array() ),
            );
        }

        return array( 'design_bases' => array_map( array( $this, 'relativePath' ), (array)eZTemplateDesignResource::allDesignBases() ) )
             + $this->page( array_slice( $rows, $offset, $limit ), count( $rows ), $offset, $limit );
    }

    private function check( $file )
    {
        if ( $file === null || $file === '' )
        {
            return array( 'error' => '"check" needs file.', 'hint' => 'exp_template_resolve names the file that renders a template.' );
        }
        $file = ltrim( (string)$file, '/' );
        if ( str_contains( $file, '..' ) || !preg_match( '/\.tpl$/', $file ) )
        {
            return array( 'error' => 'file must be a .tpl path inside the installation, without "..".' );
        }
        $root = expMcpBootstrap::rootDir();
        $path = $root !== '' ? $root . '/' . $file : $file;
        if ( !is_file( $path ) )
        {
            return array( 'error' => "There is no template file {$file}." );
        }

        $tpl  = eZTemplate::factory();
        $data = $tpl->validateTemplateFile( $file, true );
        if ( !is_array( $data ) )
        {
            return array( 'file' => $file, 'valid' => false, 'error' => 'The template engine could not read the file.' );
        }

        $simplify = static function ( $log ) {
            $out = array();
            foreach ( (array)$log as $entry )
            {
                $out[] = is_array( $entry )
                    ? array( 'name' => (string)( $entry['name'] ?? '' ), 'text' => (string)( $entry['text'] ?? '' ),
                             'placement' => $entry['placement'] ?? null )
                    : (string)$entry;
            }

            return $out;
        };

        return array(
            'file'     => $file,
            'valid'    => (bool)$data['result'],
            'errors'   => $simplify( $data['errors'] ?? array() ),
            'warnings' => $simplify( $data['warnings'] ?? array() ),
        );
    }

    private function listTemplates( $filter, $design, $limit, $offset )
    {
        $rows  = array();
        $seen  = array();
        foreach ( (array)eZTemplateDesignResource::allDesignBases() as $base )
        {
            if ( $design !== null && $design !== '' && basename( $base ) !== $design )
            {
                continue;
            }
            $dir = $base . '/templates';
            if ( !is_dir( $dir ) )
            {
                continue;
            }
            foreach ( (array)eZDir::recursiveFindRelative( $dir, '', 'tpl' ) as $relative )
            {
                $relative = ltrim( (string)$relative, '/' );
                if ( $filter !== null && $filter !== '' && stripos( $relative, (string)$filter ) === false )
                {
                    continue;
                }
                $rows[] = array(
                    'template'   => $relative,
                    'design'     => basename( $base ),
                    'file'       => $this->relativePath( $dir . '/' . $relative ),
                    'shadowed'   => isset( $seen[$relative] ), // a design base earlier in the list has the same template
                );
                $seen[$relative] = true;
            }
        }

        return $this->page( array_slice( $rows, $offset, $limit ), count( $rows ), $offset, $limit );
    }
}
