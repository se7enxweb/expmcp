<?php
/**
 * exp_catalog — the vocabulary of the installation: datatypes, template
 * operators and functions, workflow event types, image aliases and the
 * policy functions with their limitations. What an agent needs before it
 * writes a class, a template or a role.
 *
 * Read-only. Template operators and functions come from the
 * eztemplateautoload.php files the template engine reads (there is no
 * registry to ask, gap G6); including them only declares arrays.
 */
class expMcpCatalogTool extends expMcpToolBase
{
    const ACTIONS = array( 'datatypes', 'template_operators', 'template_functions', 'workflow_event_types', 'image_aliases', 'policy_limitations' );

    public static function description()
    {
        return 'The vocabulary of this installation. "datatypes" the attribute datatypes allowed for classes; '
             . '"template_operators" and "template_functions" every template operator and function with the class '
             . 'and file that provides it; "workflow_event_types" the event types a workflow can use; '
             . '"image_aliases" the image aliases with reference and filters; "policy_limitations" the policy '
             . 'functions of a module with their limitations (module). "filter" narrows by name.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action' => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Default "datatypes".' ),
                'module' => array( 'type' => 'string', 'description' => 'policy_limitations: the module, e.g. content.' ),
                'filter' => array( 'type' => 'string', 'description' => 'Only names containing this text.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $module = null, $filter = null )
    {
        return $this->guard( function () use ( $action, $module, $filter ) {
            switch ( $action ?? 'datatypes' )
            {
                case 'datatypes':
                    $rows = $this->datatypes();
                    break;
                case 'template_operators':
                    $rows = $this->templateEntries( 'operators' );
                    break;
                case 'template_functions':
                    $rows = $this->templateEntries( 'functions' );
                    break;
                case 'workflow_event_types':
                    $rows = $this->workflowTypes();
                    break;
                case 'image_aliases':
                    $rows = $this->imageAliases();
                    break;
                case 'policy_limitations':
                    if ( $module === null || $module === '' )
                    {
                        return array( 'error' => '"policy_limitations" needs module.', 'hint' => 'exp_module lists the modules.' );
                    }
                    $result = $this->policyLimitations( (string)$module );
                    if ( isset( $result['error'] ) )
                    {
                        return $result;
                    }
                    $rows = $result;
                    break;
                default:
                    return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
            }

            if ( $filter !== null && $filter !== '' )
            {
                $rows = array_values( array_filter( $rows, static function ( $row ) use ( $filter ) {
                    return stripos( (string)$row['name'], (string)$filter ) !== false;
                } ) );
            }

            return array( 'action' => $action ?? 'datatypes', 'total' => count( $rows ), 'items' => $rows );
        } );
    }

    private function datatypes()
    {
        eZDataType::loadAndRegisterAllTypes();
        $allowed = (array)eZDataType::allowedTypes();
        $rows    = array();
        foreach ( (array)eZDataType::registeredDataTypes() as $string => $type )
        {
            $rows[] = array(
                'name'                  => (string)$string,
                'label'                 => (string)( $type->attribute( 'information' )['name'] ?? '' ),
                'class'                 => get_class( $type ),
                'allowed'               => in_array( $string, $allowed, true ),
                'translatable'          => (bool)$type->isTranslatable(),
                'information_collector' => (bool)$type->isInformationCollector(),
                'indexable'             => (bool)$type->isIndexable(),
            );
        }
        usort( $rows, static function ( $a, $b ) { return strcmp( $a['name'], $b['name'] ); } );

        return $rows;
    }

    /**
     * @param string $kind operators | functions
     */
    private function templateEntries( $kind )
    {
        $ini   = eZINI::instance( 'site.ini' );
        $paths = array_unique( array_merge(
            (array)$ini->variable( 'TemplateSettings', 'AutoloadPathList' ),
            eZExtension::expandedPathList( (array)$ini->variable( 'TemplateSettings', 'ExtensionAutoloadPath' ), 'autoloads/' )
        ) );

        $rows = array();
        foreach ( $paths as $path )
        {
            $file = $path . 'eztemplateautoload.php';
            if ( !is_file( $file ) )
            {
                continue;
            }
            $arrays = self::readAutoload( $file );
            $list   = $kind === 'operators' ? $arrays['operators'] : $arrays['functions'];
            $key    = $kind === 'operators' ? 'operator_names' : 'function_names';
            foreach ( (array)$list as $definition )
            {
                foreach ( (array)( $definition[$key] ?? array() ) as $name )
                {
                    $rows[] = array(
                        'name'  => (string)$name,
                        'class' => (string)( $definition['class'] ?? '' ),
                        'file'  => $this->relativePath( $file ),
                    );
                }
            }
        }
        usort( $rows, static function ( $a, $b ) { return strcmp( $a['name'], $b['name'] ); } );

        return $rows;
    }

    /**
     * The two arrays an eztemplateautoload.php declares, read in a scope of
     * their own.
     */
    private static function readAutoload( $file )
    {
        $eZTemplateOperatorArray = array();
        $eZTemplateFunctionArray = array();
        include $file;

        return array( 'operators' => $eZTemplateOperatorArray, 'functions' => $eZTemplateFunctionArray );
    }

    private function workflowTypes()
    {
        $allowed = (array)eZWorkflowType::allowedTypes();
        $rows    = array();
        foreach ( (array)eZWorkflowType::fetchRegisteredTypes() as $string => $type )
        {
            $rows[] = array(
                'name'     => (string)$string,
                'label'    => (string)$type->attribute( 'name' ),
                'group'    => (string)$type->attribute( 'group_name' ),
                'class'    => get_class( $type ),
                'allowed'  => in_array( $string, $allowed, true ) || in_array( preg_replace( '/^[^_]+_/', '', (string)$string ), $allowed, true ),
                'triggers' => $type->attribute( 'allowed_triggers' ),
            );
        }
        usort( $rows, static function ( $a, $b ) { return strcmp( $a['name'], $b['name'] ); } );

        return $rows;
    }

    private function imageAliases()
    {
        $ini  = eZINI::instance( 'image.ini' );
        $rows = array();
        foreach ( (array)$ini->variable( 'AliasSettings', 'AliasList' ) as $alias )
        {
            if ( !is_string( $alias ) || $alias === '' )
            {
                continue;
            }
            $rows[] = array(
                'name'      => $alias,
                'defined'   => $ini->hasGroup( $alias ),
                'reference' => $ini->hasVariable( $alias, 'Reference' ) ? (string)$ini->variable( $alias, 'Reference' ) : '',
                'filters'   => $ini->hasVariable( $alias, 'Filters' ) ? array_values( (array)$ini->variable( $alias, 'Filters' ) ) : array(),
                'mime_type' => $ini->hasVariable( $alias, 'MIMEType' ) ? (string)$ini->variable( $alias, 'MIMEType' ) : '',
            );
        }

        return $rows;
    }

    private function policyLimitations( $moduleName )
    {
        $module = eZModule::exists( $moduleName );
        if ( !$module instanceof eZModule )
        {
            return array( 'error' => "There is no module '{$moduleName}'.", 'hint' => 'exp_module lists the modules.' );
        }

        $rows = array();
        foreach ( (array)$module->attribute( 'available_functions' ) as $function => $limitations )
        {
            $list = array();
            foreach ( (array)$limitations as $name => $limitation )
            {
                $entry = array( 'name' => (string)$name );
                if ( is_array( $limitation ) )
                {
                    foreach ( array( 'class', 'function', 'extension' ) as $key )
                    {
                        if ( isset( $limitation[$key] ) && is_scalar( $limitation[$key] ) )
                        {
                            $entry[$key] = (string)$limitation[$key];
                        }
                    }
                    if ( isset( $limitation['values'] ) && is_array( $limitation['values'] ) && $limitation['values'] !== array() )
                    {
                        $entry['values'] = array_slice( array_map( static function ( $v ) {
                            return is_array( $v ) ? array( 'name' => (string)( $v['Name'] ?? '' ), 'value' => (string)( $v['value'] ?? '' ) ) : (string)$v;
                        }, $limitation['values'] ), 0, 50 );
                    }
                }
                $list[] = $entry;
            }
            $rows[] = array( 'name' => (string)$function, 'limitations' => $list );
        }

        return $rows;
    }
}
