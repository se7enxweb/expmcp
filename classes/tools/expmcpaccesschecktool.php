<?php
/**
 * exp_access_check — may this user do this with this content, and if not,
 * which policy and limitation refuses it.
 *
 * Read-only and without signing anybody in: the kernel's
 * expContentAccessReport (the engine of exp:access:check) checks the access
 * for another user than the current one, exactly as the views decide. Where
 * the kernel has no such report, the tool says so.
 */
class expMcpAccessCheckTool extends expMcpToolBase
{
    /**
     * Bridge-safe: it reads policies, never content. In bridge mode it
     * checks the current user unless another user is named, and naming
     * another user needs the role module (as reading his roles in the
     * administration interface does); personal data in the answer is
     * redacted as configured.
     */
    public static function bridgeSafe()
    {
        return array( 'exp_access_check' => array( 'run', 'description', 'inputSchema' ) );
    }

    public static function description()
    {
        return 'Checks whether a user may read, edit, remove, hide, translate, ... one object or node, and '
             . 'names the policies and limitations that refuse it. Give the user by login or user_id '
             . '(default: the anonymous user), the content by node_id or object_id, the function (default '
             . 'read) and optionally a language. Changes nothing and signs nobody in.';
    }

    public static function inputSchema()
    {
        return array(
            'type'       => 'object',
            'properties' => array(
                'login'     => array( 'type' => 'string', 'description' => 'The user by login.' ),
                'user_id'   => array( 'type' => 'integer', 'description' => 'The user by id (content object id of the account).' ),
                'node_id'   => array( 'type' => 'integer', 'description' => 'The content by node (node limitations such as Subtree apply).' ),
                'object_id' => array( 'type' => 'integer', 'description' => 'The content by object.' ),
                'function'  => array( 'type' => 'string', 'description' => 'read (default), edit, remove, pdf, diff, view_embed, translate, manage_locations or hide.' ),
                'language'  => array( 'type' => 'string', 'description' => 'A language code, for edit and translate.' ),
            ),
            'additionalProperties' => false,
        );
    }

    public function run( $login = null, $user_id = null, $node_id = null, $object_id = null, $function = null, $language = null )
    {
        return $this->guard( function () use ( $login, $user_id, $node_id, $object_id, $function, $language ) {
            if ( !self::featureAvailable( 'accessreport' ) )
            {
                return $this->unavailable( 'the kernel class expContentAccessReport', 'The access check' );
            }

            $function = $function === null || $function === '' ? 'read' : (string)$function;
            if ( !in_array( $function, expContentAccessReport::$functions, true ) )
            {
                return array( 'error' => "The function '{$function}' is not checked on content.",
                              'available' => expContentAccessReport::$functions );
            }

            if ( $node_id !== null )
            {
                $subject = eZContentObjectTreeNode::fetch( (int)$node_id );
                // In the bridge a node the current user may not read is
                // answered exactly like a missing one: no object id, no
                // other message, so the check cannot probe what exists.
                if ( !$subject instanceof eZContentObjectTreeNode
                     || ( $this->runAsCurrentUser && !$this->userMayReadNode( $subject ) ) )
                {
                    return array( 'error' => "Node {$node_id} does not exist." );
                }
            }
            elseif ( $object_id !== null )
            {
                $subject = eZContentObject::fetch( (int)$object_id );
                if ( !$subject instanceof eZContentObject
                     || ( $this->runAsCurrentUser && !$this->userMayReadObject( $subject ) ) )
                {
                    return array( 'error' => "Object {$object_id} does not exist." );
                }
            }
            else
            {
                return array( 'error' => 'Provide "node_id" or "object_id".' );
            }

            if ( $this->runAsCurrentUser )
            {
                $self  = $this->currentUser();
                $other = ( $login !== null && $login !== '' && $login !== (string)$self->attribute( 'login' ) )
                      || ( $user_id !== null && (int)$user_id !== (int)$self->attribute( 'contentobject_id' ) );
                if ( $other && !$this->userHasAccessTo( 'role', 'view' ) )
                {
                    return array( 'error' => 'In the bridge the access of another user can only be checked with the role module policy.' );
                }
                if ( !$other )
                {
                    $login   = null;
                    $user_id = (int)$self->attribute( 'contentobject_id' );
                }
            }

            if ( $login !== null && $login !== '' )
            {
                $user = eZUser::fetchByName( (string)$login );
                if ( !$user instanceof eZUser )
                {
                    return array( 'error' => "There is no user with the login '{$login}'." );
                }
                $userId = (int)$user->attribute( 'contentobject_id' );
            }
            elseif ( $user_id !== null )
            {
                $user = eZUser::fetch( (int)$user_id );
                if ( !$user instanceof eZUser )
                {
                    return array( 'error' => "There is no user with the id {$user_id}." );
                }
                $userId = (int)$user_id;
            }
            else
            {
                $userId = (int)eZINI::instance( 'site.ini' )->variable( 'UserSettings', 'AnonymousUserID' );
                $user   = eZUser::fetch( $userId );
            }

            $report = expContentAccessReport::check( $subject, $userId, $function,
                                                     $language !== null && $language !== '' ? (string)$language : false );

            $answer = array(
                'login'      => $user instanceof eZUser ? (string)$user->attribute( 'login' ) : null,
                'user_id'    => $userId,
                'node_id'    => $node_id !== null ? (int)$node_id : null,
                'object_id'  => $subject instanceof eZContentObjectTreeNode
                    ? (int)$subject->attribute( 'contentobject_id' ) : (int)$subject->attribute( 'id' ),
                'function'   => $function,
                'language'   => $report['language'] ?? false,
                'allowed'    => (bool)( $report['allowed'] ?? false ),
                'refused_by' => array_values( (array)( $report['refused_by'] ?? array() ) ),
                'error'      => $report['error'] ?? null,
            );

            return $this->runAsCurrentUser ? $this->redact( $answer ) : $answer;
        } );
    }
}
