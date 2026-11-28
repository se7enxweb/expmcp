<?php
/**
 * The audit taxonomy branch of expmcp: system.mcp.<action>, one event per
 * write an AI client made through the MCP server. Registered in
 * settings/audit.ini.append.php; read only where the kernel has an audit
 * trail (expAudit). The server log keeps its own AUDIT lines either way.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpAuditBranch implements expAuditTaxonomyBranch
{
    /** Every action a write tool audits (expMcpWriteGuard::audit()) and the token management actions (expMcpTokenAudit). */
    const ACTIONS = array(
        'content.create', 'content.update', 'content.delete',
        'cache.clear', 'autoload.regen',
        'class.set_field', 'class.add_attribute', 'class.remove_attribute', 'class.set_attribute_field',
        'user.create', 'user.set_enabled', 'user.set_password', 'user.assign_group', 'user.remove_group',
        'user.kill_sessions', 'user.unlock',
        'trash.restore', 'trash.purge', 'trash.purge_all',
        'location.move', 'location.copy', 'location.add_location', 'location.remove_location', 'location.set_main',
        'location.hide', 'location.unhide', 'location.swap', 'location.set_priority', 'location.set_sort',
        'meta.set_section', 'meta.set_state', 'meta.remove_translation', 'meta.set_always_available',
        'meta.set_initial_language', 'meta.add_relation', 'meta.remove_relation', 'meta.remove_drafts',
        'meta.restore_version', 'meta.reindex',
        'url.alias_add', 'url.alias_remove', 'url.wildcard_add', 'url.wildcard_remove',
        'role.assign', 'role.unassign', 'role.add_policy', 'role.remove_policy', 'role.create_role',
        'job.create', 'job.cancel',
        'service.call',
        'token.create', 'token.rotate', 'token.revoke', 'token.reauth_refused',
    );

    public function events()
    {
        $events = array();
        foreach ( self::ACTIONS as $action )
        {
            $events[expMcpWriteGuard::auditName( $action )] = array(
                'label'    => 'MCP write: ' . $action,
                'severity' => 'notice',
                'channel'  => 'system',
                'default'  => 'on',
            );
        }

        return $events;
    }
}
