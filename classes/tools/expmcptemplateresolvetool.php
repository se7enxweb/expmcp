<?php
/**
 * exp_template_resolve — answers "which .tpl actually renders this?".
 *
 * Two mechanisms decide that, and both are reported:
 *
 *  1. Design base order. A template path is looked up across the design bases
 *     of the siteaccess, first hit wins. The candidates that were *not* found
 *     matter as much as the winner, so they are returned too.
 *
 *  2. override.ini. A matching override replaces the result entirely when its
 *     conditions hold. Pass "conditions" to see which override would win for a
 *     concrete case, e.g. {"class_identifier": "folder"}.
 */
class expMcpTemplateResolveTool extends expMcpToolBase
{
    public static function description()
    {
        return 'Resolves which template file Exponential actually renders for a given template path, '
             . 'reporting the winning design base, the candidate paths that were tried and missed, and '
             . 'any override.ini overrides. Pass "conditions" (e.g. {"class_identifier":"folder"}) to '
             . 'see which override wins for a concrete case. Use this instead of guessing from '
             . 'design/ directories — base order and overrides are not visible in the file tree.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'template' => array(
                    'type'        => 'string',
                    'description' => 'Template path, e.g. "node/view/full.tpl" or "content/view/line.tpl". '
                                   . 'A leading slash is optional; it must end in .tpl and must not contain "..".',
                ),
                'conditions' => array(
                    'type'                 => 'object',
                    'description'          => 'Override conditions to evaluate, e.g. {"class_identifier":"folder"}. '
                                            . 'Omit to list the available overrides instead.',
                    'additionalProperties' => array( 'type' => 'string' ),
                ),
                'limit' => array(
                    'type'        => 'integer',
                    'description' => 'Maximum number of overrides and tried paths to list.',
                ),
            ),
            'required'             => array( 'template' ),
            'additionalProperties' => false,
        );
    }

    public function run( $template, $conditions = null, $limit = null )
    {
        return $this->guard( function () use ( $template, $conditions, $limit ) {
            $refusal = self::refusedTemplatePath( $template );
            if ( $refusal !== null )
            {
                return array( 'error' => $refusal );
            }

            $limit    = $this->clampLimit( $limit );
            $normal   = '/' . ltrim( (string)$template, '/' );
            $bases    = eZTemplateDesignResource::allDesignBases( $this->siteAccess );
            $override = eZTemplateDesignResource::overrideArray( $this->siteAccess );

            $tried  = array();
            $match  = eZTemplateDesignResource::fileMatch( $bases, '', 'templates' . $normal, $tried );
            $entry  = $override[$normal] ?? null;

            $result = array(
                'template'     => $normal,
                'siteaccess'   => $this->siteAccess,
                'resolved'     => $match === false ? null : $this->relativePath( $match['path'] ),
                'design_base'  => $match === false ? null : $match['resource'],
                'found'        => $match !== false,
                'design_bases' => $bases,
            );

            if ( $match === false )
            {
                $result['tried']       = array_slice( $tried, 0, $limit );
                $result['tried_total'] = count( $tried );
                $result['hint']        = 'Not found in any design base. Check the path, or whether the '
                                       . 'providing extension is active for this siteaccess.';

                return $result;
            }

            // Paths tried before the winner are the ones a developer usually
            // wants: those are the places an override could have been placed.
            $missed = array();
            foreach ( $tried as $candidate )
            {
                if ( $candidate === $match['path'] )
                {
                    break;
                }
                $missed[] = $candidate;
            }

            $result['tried_before_match']       = array_slice( $missed, 0, $limit );
            $result['tried_before_match_total'] = count( $missed );

            $overrides = ( $entry !== null && isset( $entry['custom_match'] ) && is_array( $entry['custom_match'] ) )
                ? $entry['custom_match']
                : array();

            $result['override_count'] = count( $overrides );

            if ( $conditions !== null && $conditions !== array() )
            {
                $result['conditions']        = $conditions;
                $result['matching_override'] = $this->firstMatchingOverride( $overrides, (array)$conditions );
                $result['effective_template'] = $result['matching_override'] !== null
                    ? $result['matching_override']['match_file']
                    : $result['resolved'];
            }
            elseif ( $overrides !== array() )
            {
                $result['overrides'] = array_map(
                    static function ( $o ) {
                        return array(
                            'override_name' => $o['override_name'] ?? null,
                            'conditions'    => $o['conditions'] ?? array(),
                            'match_file'    => $o['match_file'] ?? null,
                        );
                    },
                    array_slice( $overrides, 0, $limit )
                );

                if ( count( $overrides ) > $limit )
                {
                    $result['overrides_truncated'] = count( $overrides ) - $limit;
                    $result['hint'] = 'Pass "conditions" to resolve a concrete case instead of listing all overrides.';
                }
            }

            return $result;
        } );
    }

    /**
     * Why a template path is refused, or null when it may be resolved: the
     * same rule as exp_template_inspect "check" and exp_render -- a .tpl
     * path below templates/, without "..". A single leading slash is
     * allowed (the path is relative to templates/ either way); a file
     * system path (several leading slashes, a drive letter, "~", a URL
     * scheme), a backslash or a NUL byte is not.
     */
    public static function refusedTemplatePath( $template )
    {
        $template = (string)$template;
        $message  = '"template" must be a .tpl path below templates/, e.g. "node/view/full.tpl", without "..".';
        if ( $template === '' || !preg_match( '#\.tpl$#D', $template ) )
        {
            return $message;
        }
        if ( str_contains( $template, '..' ) || str_contains( $template, "\\" ) || str_contains( $template, "\0" ) )
        {
            return $message;
        }
        if ( str_starts_with( $template, '//' ) || str_starts_with( $template, '~' )
             || preg_match( '#^[A-Za-z]:#', $template ) || str_contains( $template, '://' ) )
        {
            return $message . ' Absolute file system paths are refused.';
        }

        return null;
    }

    /**
     * Overrides are evaluated in declaration order, first match wins. An
     * override applies when every one of its conditions is satisfied by the
     * supplied values; conditions the caller did not supply cannot match.
     */
    private function firstMatchingOverride( array $overrides, array $conditions )
    {
        foreach ( $overrides as $override )
        {
            $required = $override['conditions'] ?? array();
            if ( $required === array() )
            {
                continue;
            }

            $satisfied = true;
            foreach ( $required as $key => $expected )
            {
                if ( !array_key_exists( $key, $conditions ) || (string)$conditions[$key] !== (string)$expected )
                {
                    $satisfied = false;
                    break;
                }
            }

            if ( $satisfied )
            {
                return array(
                    'override_name' => $override['override_name'] ?? null,
                    'conditions'    => $required,
                    'match_file'    => $override['match_file'] ?? null,
                );
            }
        }

        return null;
    }
}
