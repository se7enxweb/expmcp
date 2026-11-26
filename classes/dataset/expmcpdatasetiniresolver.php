<?php
/**
 * Resolves the node ids that installation settings point to.
 *
 * A site hangs its important places on INI values: a root node in
 * content.ini, a start page in a custom file, and template overrides in
 * override.ini that match on a node or its parent. A dataset that leaves
 * those nodes out is a site that does not render, so the rule file lists the
 * INI keys ("file.ini/Section/Key") and the siteaccesses to read them for,
 * and this class turns them into seeds -- each with where it came from, so
 * the target can be pointed at the new ids afterwards (ini_refs.json).
 *
 * Values are read through eZSiteAccess::getIni(), because the same key
 * differs per siteaccess. An id is found in a scalar, in every element of an
 * array, in a path such as /content/view/full/42, and in a hash under the
 * key Node, NodeID or node_id. A value that names a place by URL alias
 * instead (/products/list) cannot be turned into an id here; it is returned
 * in "unresolved" so the report can tell the author.
 *
 * Reads only. The INI instances come from a provider callable so tests can
 * hand in stubs; the default provider is eZSiteAccess::getIni().
 */
class expMcpDatasetIniResolver
{
    /** @var string[] */
    private $iniKeys;

    /** @var string[] */
    private $siteAccesses;

    /** @var bool */
    private $overrideMatches;

    /** @var callable function ( string $siteAccess, string $file ): object */
    private $provider;

    /**
     * @param string[] $iniKeys         "file.ini/Section/Key"
     * @param string[] $siteAccesses
     * @param bool     $overrideMatches also read Match[node] and Match[parent_node] of override.ini
     * @param callable|null $provider   function ( $siteAccess, $file ) returning an eZINI-like object
     */
    public function __construct( array $iniKeys, array $siteAccesses, $overrideMatches = true, $provider = null )
    {
        $this->iniKeys         = array_values( $iniKeys );
        $this->siteAccesses    = array_values( $siteAccesses );
        $this->overrideMatches = (bool)$overrideMatches;
        $this->provider        = $provider;
    }

    public static function fromRuleFile( expMcpDatasetRuleFile $rules, $provider = null )
    {
        $seeds = $rules->section( 'seeds' );

        return new self( $seeds['ini_key'], $seeds['site_access_list'], $seeds['override_matches'], $provider );
    }

    /**
     * @return array array(
     *     'refs'       => array( array( 'node_id' => int, 'origin' => string[, 'kind' => 'path'] ), ... ),
     *     'node_ids'   => int[]   unique, ascending,
     *     'unresolved' => array( array( 'origin' => string, 'kind' => string ), ... ),
     *     'warnings'   => string[],
     * )
     * where origin is "content.ini/NodeSettings/RootNode@siteaccess" or
     * "override.ini/<Block>/Match[node]@siteaccess". Values are never echoed.
     */
    public function resolve()
    {
        $refs       = array();
        $unresolved = array();
        $warnings   = array();

        foreach ( $this->siteAccesses as $siteAccess )
        {
            foreach ( $this->iniKeys as $iniKey )
            {
                $parts = explode( '/', $iniKey, 3 );
                if ( count( $parts ) !== 3 )
                {
                    $warnings[] = "'{$iniKey}' is not file.ini/Section/Key";
                    continue;
                }
                list( $file, $section, $key ) = $parts;
                $origin = "{$iniKey}@{$siteAccess}";
                try
                {
                    $ini = $this->ini( $siteAccess, $file );
                    if ( !$ini->hasVariable( $section, $key ) )
                    {
                        $warnings[] = "{$origin} is not set";
                        continue;
                    }
                    $this->extract( $ini->variable( $section, $key ), $origin, $refs, $unresolved );
                }
                catch ( Throwable $e )
                {
                    $warnings[] = "{$origin} could not be read: " . get_class( $e );
                }
            }
            if ( $this->overrideMatches )
            {
                $this->overrideRefs( $siteAccess, $refs, $unresolved, $warnings );
            }
        }

        $ids = array();
        foreach ( $refs as $ref )
        {
            $ids[$ref['node_id']] = true;
        }
        $ids = array_keys( $ids );
        sort( $ids );

        return array(
            'refs'       => $refs,
            'node_ids'   => $ids,
            'unresolved' => $unresolved,
            'warnings'   => array_values( array_unique( $warnings ) ),
        );
    }

    /**
     * Node ids from one INI value; the shapes described in the class comment.
     *
     * @param mixed $value
     * @return int[] ids found directly; anything unresolvable is skipped
     */
    public static function extractIds( $value )
    {
        $refs = array();
        $unresolved = array();
        $resolver = new self( array(), array() );
        $resolver->extract( $value, 'x', $refs, $unresolved );

        return array_values( array_map( function ( $r ) { return $r['node_id']; }, $refs ) );
    }

    private function ini( $siteAccess, $file )
    {
        if ( $this->provider !== null )
        {
            return call_user_func( $this->provider, $siteAccess, $file );
        }
        if ( !class_exists( 'eZSiteAccess' ) )
        {
            throw new RuntimeException( 'eZSiteAccess is not available' );
        }

        return eZSiteAccess::getIni( $siteAccess, $file );
    }

    private function extract( $value, $origin, array &$refs, array &$unresolved )
    {
        if ( is_array( $value ) )
        {
            // A hash with a Node/NodeID/node_id entry names the place by that
            // entry; every other entry (a title, a class) is not a place.
            $nodeKeys = array();
            foreach ( array_keys( $value ) as $name )
            {
                if ( is_string( $name ) && in_array( strtolower( $name ), array( 'node', 'nodeid', 'node_id' ), true ) )
                {
                    $nodeKeys[] = $name;
                }
            }
            foreach ( $nodeKeys !== array() ? $nodeKeys : array_keys( $value ) as $name )
            {
                $this->extract( $value[$name], $origin, $refs, $unresolved );
            }

            return;
        }
        if ( !is_scalar( $value ) )
        {
            return;
        }
        $text = trim( (string)$value );
        if ( $text === '' || $text === '0' )
        {
            return;
        }
        if ( ctype_digit( $text ) )
        {
            $refs[] = array( 'node_id' => (int)$text, 'origin' => $origin );

            return;
        }
        if ( preg_match( '#^/?content/view/full/(\d+)(?:/|$)#', $text, $m ) )
        {
            // kind 'path': the import's INI override writes the remapped id in the same URL form.
            $refs[] = array( 'node_id' => (int)$m[1], 'origin' => $origin, 'kind' => 'path' );

            return;
        }
        if ( $text[0] === '/' || strpos( $text, '/' ) !== false )
        {
            $unresolved[] = array( 'origin' => $origin, 'kind' => 'url-alias' );
        }
    }

    private function overrideRefs( $siteAccess, array &$refs, array &$unresolved, array &$warnings )
    {
        try
        {
            $ini    = $this->ini( $siteAccess, 'override.ini' );
            $blocks = method_exists( $ini, 'groups' ) ? $ini->groups() : array();
            foreach ( array_keys( (array)$blocks ) as $block )
            {
                if ( !$ini->hasVariable( $block, 'Match' ) )
                {
                    continue;
                }
                $match = $ini->variable( $block, 'Match' );
                if ( !is_array( $match ) )
                {
                    continue;
                }
                foreach ( array( 'node', 'parent_node' ) as $name )
                {
                    if ( isset( $match[$name] ) )
                    {
                        $this->extract( $match[$name], "override.ini/{$block}/Match[{$name}]@{$siteAccess}", $refs, $unresolved );
                    }
                }
            }
        }
        catch ( Throwable $e )
        {
            $warnings[] = "override.ini@{$siteAccess} could not be read: " . get_class( $e );
        }
    }
}
