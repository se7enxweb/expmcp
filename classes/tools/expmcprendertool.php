<?php
/**
 * exp_render — renders a node in a view mode, or one design template, and
 * returns the HTML (cut at [ToolSettings] RenderMaxBytes).
 *
 * Disabled by default ([Tools] Disabled[]=exp_render). Rendering is not a
 * pure read:
 *  - it runs template code, and templates can do anything a template can
 *    (fetches with side effects, view counters, cache blocks that are
 *    written, operators of extensions);
 *  - the compiled templates it needs are written to the template compile
 *    cache;
 *  - it does not use or fill the content view cache: the node is rendered
 *    with eZNodeviewfunctions::generateNodeViewData(), the part of the view
 *    that runs below the view cache.
 * It runs as [Services] ServiceUserLogin (anonymous when empty) and refuses
 * a node that account cannot read, so it shows what that account would see.
 */
class expMcpRenderTool extends expMcpToolBase
{
    const ACTIONS = array( 'node', 'template' );

    public static function description()
    {
        return 'Renders a node in a view mode ("node": node_id, view_mode, language) or one design template '
             . '("template": template, with the node as $node when node_id is given) and returns the HTML, cut at '
             . '[ToolSettings] RenderMaxBytes. Runs as [Services] ServiceUserLogin. Side effects: template code '
             . 'runs (fetches, counters, cache blocks) and compiled templates are written; the view cache is not '
             . 'used. Off unless the operator enables it.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'action'    => array( 'type' => 'string', 'enum' => self::ACTIONS, 'description' => 'Default "node".' ),
                'node_id'   => array( 'type' => 'integer', 'description' => 'node: the node to render; template: passed as $node.' ),
                'view_mode' => array( 'type' => 'string', 'description' => 'node: the view mode, default full.' ),
                'language'  => array( 'type' => 'string', 'description' => 'node: the language code, default the siteaccess language.' ),
                'template'  => array( 'type' => 'string', 'description' => 'template: the design template, e.g. pagelayout.tpl or node/view/line.tpl.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $action = null, $node_id = null, $view_mode = null, $language = null, $template = null )
    {
        return $this->guard( function () use ( $action, $node_id, $view_mode, $language, $template ) {
            $action = $action ?? 'node';
            if ( !in_array( $action, self::ACTIONS, true ) )
            {
                return array( 'error' => "Unknown action '{$action}'.", 'available' => self::ACTIONS );
            }

            return $this->asServiceUser( function ( eZUser $user ) use ( $action, $node_id, $view_mode, $language, $template ) {
                $node = null;
                if ( $node_id !== null )
                {
                    $node = eZContentObjectTreeNode::fetch( (int)$node_id );
                    if ( !$node instanceof eZContentObjectTreeNode )
                    {
                        return array( 'error' => "Node {$node_id} does not exist." );
                    }
                    if ( !$node->canRead() )
                    {
                        return array( 'error' => sprintf( "The account '%s' may not read node %d.", (string)$user->attribute( 'login' ), (int)$node_id ) );
                    }
                }

                $started = microtime( true );
                if ( $action === 'node' )
                {
                    if ( $node === null )
                    {
                        return array( 'error' => '"node" needs node_id.' );
                    }
                    $viewMode = ( $view_mode === null || $view_mode === '' ) ? 'full' : (string)$view_mode;
                    if ( !preg_match( '/^[a-z0-9_]+$/', $viewMode ) )
                    {
                        return array( 'error' => 'view_mode may contain a-z, 0-9 and "_" only.' );
                    }
                    $languageCode = ( $language === null || $language === '' ) ? false : (string)$language;
                    $tpl  = eZTemplate::factory();
                    $data = eZNodeviewfunctions::generateNodeViewData( $tpl, $node, $node->attribute( 'object' ), $languageCode, $viewMode, 0 );
                    $html = (string)( $data['content'] ?? '' );
                    $what = array( 'node_id' => (int)$node_id, 'view_mode' => $viewMode );
                }
                else
                {
                    if ( $template === null || $template === '' || str_contains( (string)$template, '..' ) || !preg_match( '/\.tpl$/', (string)$template ) )
                    {
                        return array( 'error' => '"template" needs template, a .tpl path without "..".' );
                    }
                    $tpl = eZTemplate::factory();
                    if ( $node !== null )
                    {
                        $tpl->setVariable( 'node', $node );
                    }
                    $html = (string)$tpl->fetch( 'design:' . ltrim( (string)$template, '/' ) );
                    $what = array( 'template' => (string)$template, 'node_id' => $node_id === null ? null : (int)$node_id );
                }

                $max   = max( 1000, (int)$this->setting( 'ToolSettings', 'RenderMaxBytes', 20000 ) );
                $bytes = strlen( $html );

                return $what + array(
                    'rendered_as' => (string)$user->attribute( 'login' ),
                    'bytes'       => $bytes,
                    'truncated'   => $bytes > $max,
                    'ms'          => (int)round( ( microtime( true ) - $started ) * 1000 ),
                    'html'        => $bytes > $max ? mb_strcut( $html, 0, $max ) . "\n<!-- [truncated, {$bytes} bytes total] -->" : $html,
                );
            } );
        } );
    }
}
