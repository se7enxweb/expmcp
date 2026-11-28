<?php
/**
 * A bearer token was refused. The reason is a short machine-readable code and
 * the message carries only that code and the public token prefix, never any
 * part of the secret. A no_policy refusal also names the missing policy
 * mcp/use.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpAuthException extends RuntimeException
{
    public const MALFORMED = 'malformed';
    public const UNKNOWN = 'unknown';
    public const REVOKED = 'revoked';
    public const EXPIRED = 'expired';
    public const USER_MISSING = 'user_missing';
    public const USER_DISABLED = 'user_disabled';
    public const NO_POLICY = 'no_policy';

    private string $reason;
    private string $prefix;

    public function __construct(string $reason, string $prefix = '')
    {
        $this->reason = $reason;
        $this->prefix = $prefix;
        parent::__construct('Token refused: ' . $reason . ($prefix !== '' ? ' (prefix ' . $prefix . ')' : '')
            . ($reason === self::NO_POLICY ? ': the user does not hold the policy mcp/use' : ''));
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }
}
