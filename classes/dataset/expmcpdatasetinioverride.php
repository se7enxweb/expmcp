<?php
/**
 * Builds the INI override proposal of a remap import: which settings of the
 * target must point at the new node ids.
 *
 * Input is ini_refs.json of the package (expMcpDatasetIniResolver::resolve()
 * output: refs with node_id and origin "file.ini/Section/Key@siteaccess" or
 * "override.ini/<Block>/Match[node]@siteaccess") and the id translation
 * (expMcpDatasetRemap). Output is text in the eZ INI format, one block per
 * siteaccess and file, headed by the path it belongs to
 * (settings/siteaccess/<siteaccess>/<file>.append.php).
 *
 * The proposal is RETURNED, never written: settings are the operator's, and
 * a wrong value there breaks a site silently.
 *
 * The resolver never records the original value, only the node id it found
 * and where. So:
 *   - a key with one ref becomes "Key=<new id>"; with 'kind' => 'path' in the
 *     ref it becomes "Key=/content/view/full/<new id>";
 *   - a key with several refs (an array, a hash) is proposed as comments
 *     ("node <old> is now <new>"), because rewriting only some elements of
 *     an array would drop the others;
 *   - override.ini Match[node] / Match[parent_node] become "Match[...]=<new>".
 * A ref whose id did not change produces no line; in preserve mode the
 * proposal is therefore empty. A ref the import did not map is listed in
 * 'unmapped' and as a comment, never guessed.
 *
 * Kernel-free.
 */
class expMcpDatasetIniOverride
{
    /** @var array */
    private $iniRefs;

    /** @var expMcpDatasetRemap */
    private $remap;

    /**
     * @param array $iniRefs decoded ini_refs.json: array( 'refs' => array( array( 'node_id', 'origin'[, 'kind'] ) ), 'unresolved' => ... )
     */
    public function __construct( array $iniRefs, expMcpDatasetRemap $remap )
    {
        $this->iniRefs = $iniRefs;
        $this->remap   = $remap;
    }

    /**
     * @return array(
     *   'text'       => string, all blocks (empty string when nothing changes),
     *   'files'      => array( 'settings/siteaccess/<sa>/<file>.append.php' => text ),
     *   'changed'    => int refs whose id changed,
     *   'unchanged'  => int refs whose id stayed,
     *   'unmapped'   => array( array( 'origin', 'node_id' ) ),
     *   'invalid'    => array( origin ) refs that could not be parsed,
     *   'unresolved' => passed through from ini_refs.json (values named by URL alias),
     * )
     */
    public function build()
    {
        $groups    = array(); // path => section => key => list of array( old, new|null, kind )
        $changed   = 0;
        $unchanged = 0;
        $unmapped  = array();
        $invalid   = array();

        $refs = isset( $this->iniRefs['refs'] ) && is_array( $this->iniRefs['refs'] ) ? $this->iniRefs['refs'] : array();
        foreach ( $refs as $ref )
        {
            $origin = isset( $ref['origin'] ) ? (string)$ref['origin'] : '';
            $parsed = self::parseOrigin( $origin );
            if ( $parsed === null || !isset( $ref['node_id'] ) )
            {
                $invalid[] = $origin;
                continue;
            }
            $old = (int)$ref['node_id'];
            $new = $this->remap->id( 'node', $old );
            if ( $new === null )
            {
                $unmapped[] = array( 'origin' => $origin, 'node_id' => $old );
            }
            elseif ( $new === $old )
            {
                $unchanged++;
                continue;
            }
            else
            {
                $changed++;
            }
            $path = 'settings/siteaccess/' . $parsed['siteaccess'] . '/' . $parsed['file'] . '.append.php';
            $groups[$path][$parsed['section']][$parsed['key']][] = array(
                'old'  => $old,
                'new'  => $new,
                'kind' => isset( $ref['kind'] ) ? (string)$ref['kind'] : '',
            );
        }

        ksort( $groups );
        $files = array();
        foreach ( $groups as $path => $sections )
        {
            $files[$path] = $this->renderFile( $path, $sections );
        }

        return array(
            'text'       => implode( "\n", $files ),
            'files'      => $files,
            'changed'    => $changed,
            'unchanged'  => $unchanged,
            'unmapped'   => $unmapped,
            'invalid'    => $invalid,
            'unresolved' => isset( $this->iniRefs['unresolved'] ) && is_array( $this->iniRefs['unresolved'] )
                            ? $this->iniRefs['unresolved'] : array(),
        );
    }

    /**
     * "content.ini/NodeSettings/RootNode@site" -> file content.ini, section
     * NodeSettings, key RootNode, siteaccess site. Keys may carry one
     * "[name]" (Match[node]).
     *
     * @return array|null
     */
    public static function parseOrigin( $origin )
    {
        if ( !preg_match( '#^([A-Za-z0-9_.-]+\.ini)/([A-Za-z0-9_-]+)/([A-Za-z0-9_-]+(?:\[[A-Za-z0-9_]+\])?)@([A-Za-z0-9_-]+)\z#',
                          (string)$origin, $m ) )
        {
            return null;
        }
        return array( 'file' => $m[1], 'section' => $m[2], 'key' => $m[3], 'siteaccess' => $m[4] );
    }

    private function renderFile( $path, array $sections )
    {
        $lines   = array();
        $lines[] = '# ' . $path;
        $lines[] = '<?php /* #?ini charset="utf-8"?';
        foreach ( $sections as $section => $keys )
        {
            $lines[] = '';
            $lines[] = '[' . $section . ']';
            foreach ( $keys as $key => $entries )
            {
                foreach ( $this->renderKey( $key, $entries ) as $line )
                {
                    $lines[] = $line;
                }
            }
        }
        $lines[] = '*/ ?>';
        return implode( "\n", $lines ) . "\n";
    }

    private function renderKey( $key, array $entries )
    {
        $out = array();
        $mapped = array();
        foreach ( $entries as $entry )
        {
            if ( $entry['new'] === null )
            {
                $out[] = "# {$key}: node {$entry['old']} is not part of the import; check this value by hand";
            }
            else
            {
                $mapped[] = $entry;
            }
        }
        if ( !$mapped )
        {
            return $out;
        }
        if ( count( $entries ) > 1 )
        {
            $out[] = "# {$key} holds several node ids; adapt the value by hand:";
            foreach ( $mapped as $entry )
            {
                $out[] = "#   node {$entry['old']} is now {$entry['new']}";
            }
            return $out;
        }
        $entry = $mapped[0];
        $value = $entry['kind'] === 'path' ? '/content/view/full/' . $entry['new'] : (string)$entry['new'];
        $out[] = "# was node {$entry['old']}";
        $out[] = $key . '=' . $value;
        return $out;
    }
}
