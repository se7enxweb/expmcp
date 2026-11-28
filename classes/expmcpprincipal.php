<?php
/**
 * Who is calling the MCP server: an immutable value. A "token" principal acts
 * as the user of a verified agent token; "legacy" is a call without any token
 * (stdio, or HTTP without a bearer); "shared" is the shared HTTP token.
 *
 * The raw token is kept only so the token can be verified again before a later
 * call. It never appears in toArray() and must never be logged.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpPrincipal
{
    public const KIND_TOKEN = 'token';
    public const KIND_LEGACY = 'legacy';
    public const KIND_SHARED = 'shared';

    private string $kind;
    private string $transport;
    private int $userId;
    private string $login;
    private int $tokenId;
    private string $prefix;
    /** @var string[] */
    private array $scopes;
    /** @var string[]|null */
    private ?array $policyProfiles;
    private string $rawToken;

    private static ?expMcpPrincipal $current = null;

    /**
     * @param string[]      $scopes         profile names the token was narrowed to, empty for no narrowing
     * @param string[]|null $policyProfiles profiles the user's mcp/use policies allow, null for every profile
     */
    public function __construct(
        string $kind,
        string $transport,
        int $userId = 0,
        string $login = '',
        int $tokenId = 0,
        string $prefix = '',
        array $scopes = array(),
        ?array $policyProfiles = null,
        #[\SensitiveParameter] string $rawToken = ''
    ) {
        if (!in_array($kind, array(self::KIND_TOKEN, self::KIND_LEGACY, self::KIND_SHARED), true)) {
            throw new InvalidArgumentException('Unknown principal kind: ' . $kind);
        }
        $this->kind = $kind;
        $this->transport = $transport;
        $this->userId = $userId;
        $this->login = $login;
        $this->tokenId = $tokenId;
        $this->prefix = $prefix;
        $this->scopes = array_values(array_map('strval', $scopes));
        $this->policyProfiles = $policyProfiles === null ? null : array_values(array_map('strval', $policyProfiles));
        $this->rawToken = $rawToken;
    }

    public function kind(): string
    {
        return $this->kind;
    }

    public function transport(): string
    {
        return $this->transport;
    }

    public function userId(): int
    {
        return $this->userId;
    }

    public function login(): string
    {
        return $this->login;
    }

    public function tokenId(): int
    {
        return $this->tokenId;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /** @return string[] */
    public function scopes(): array
    {
        return $this->scopes;
    }

    /** @return string[]|null null means every profile */
    public function policyProfiles(): ?array
    {
        return $this->policyProfiles;
    }

    /** The full token, for re-verification only. Never log or return it. */
    public function rawToken(): string
    {
        return $this->rawToken;
    }

    public function isToken(): bool
    {
        return $this->kind === self::KIND_TOKEN;
    }

    /** @return string token:<id>, shared or legacy */
    public function callerKey(): string
    {
        return $this->isToken() ? 'token:' . $this->tokenId : $this->kind;
    }

    /** @return array everything except the raw token */
    public function toArray(): array
    {
        return array(
            'kind' => $this->kind,
            'transport' => $this->transport,
            'userId' => $this->userId,
            'login' => $this->login,
            'tokenId' => $this->tokenId,
            'prefix' => $this->prefix,
            'scopes' => $this->scopes,
            'policyProfiles' => $this->policyProfiles,
        );
    }

    /** Keeps the raw token out of var_dump() and print_r(). */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    /**
     * The principal of the call in progress. A server process serves one call
     * at a time (stdio by nature, the HTTP transport in a single loop), so one
     * process-wide holder is enough.
     *
     * @return expMcpPrincipal|null null when no call runs under runWith(); the
     *         caller then treats the call as a legacy principal of its own
     *         transport, which this holder does not know
     */
    public static function current(): ?expMcpPrincipal
    {
        return self::$current;
    }

    /**
     * The agent token a stdio server was started with: the file wins over the
     * environment. The value is trimmed; no source means legacy mode.
     *
     * @param string|null $file path from --token-file
     * @param string|null $env  value of EXPMCP_TOKEN
     * @return string|null null when no source names a token
     * @throws RuntimeException when the file is missing, not a regular file,
     *         readable by group or others, or empty
     */
    public static function tokenFromSources(?string $file, #[\SensitiveParameter] ?string $env): ?string
    {
        if ($file !== null) {
            if ($file === '') {
                throw new RuntimeException('--token-file was given without a path; refusing to fall back to another token source.');
            }
            // One handle for the checks and the read, so the file cannot be swapped in between.
            $handle = is_file($file) && !is_link($file) ? @fopen($file, 'rb') : false;
            if ($handle === false) {
                throw new RuntimeException('The token file is missing or not a readable regular file: ' . $file);
            }
            try {
                $stat = fstat($handle);
                if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                    throw new RuntimeException('The token file is not a regular file: ' . $file);
                }
                if (($stat['mode'] & 0077) !== 0) {
                    throw new RuntimeException('The token file must be readable by its owner only (chmod 600): ' . $file);
                }
                $token = trim((string) stream_get_contents($handle));
            } finally {
                fclose($handle);
            }
            if ($token === '') {
                throw new RuntimeException('The token file is empty: ' . $file);
            }
            return $token;
        }

        $token = trim((string) $env);
        return $token === '' ? null : $token;
    }

    /**
     * Runs $fn with $principal as the current principal and puts the previous
     * one back afterwards, also when $fn throws.
     *
     * @return mixed what $fn returns
     */
    public static function runWith(expMcpPrincipal $principal, callable $fn): mixed
    {
        $previous = self::$current;
        self::$current = $principal;
        try {
            return $fn();
        } finally {
            self::$current = $previous;
        }
    }

    /**
     * The values the role editor offers for the limitation Profile of the
     * policy mcp/use: one per [ToolProfile_<name>] block of expmcp.ini.
     * Stored limitation values are not checked against this list; a value
     * whose block is gone simply matches no tool.
     *
     * @param eZINI|null $ini expmcp.ini, default expMcpSettings::ini()
     * @return array[] array( 'id' => <name>, 'name' => <name> ) per profile, sorted by name
     */
    public static function profileLimitationValues(?eZINI $ini = null): array
    {
        $selection = new expMcpToolSelection($ini ?? expMcpSettings::ini());
        $values = array();
        foreach (array_keys($selection->profiles()) as $name) {
            $values[] = array('id' => (string) $name, 'name' => (string) $name);
        }
        return $values;
    }

    /**
     * Whether this principal may call the tool: the write rule passed, the
     * token scope (if any) names a profile with the tool, and the user's
     * policies (if any) allow a profile with the tool. A scope or policy
     * profile that does not exist matches nothing, and an empty policy list
     * allows no tool. Scope "all" is bounded only by the tools registered.
     *
     * @param string   $name      tool name
     * @param bool     $isWrite   the tool writes
     * @param bool     $mayWrite  result of the write rule, used for write tools only
     * @param callable $profileDecides fn(string $profile, string $tool): bool, see profileDecider()
     */
    public function allowsTool(string $name, bool $isWrite, bool $mayWrite, callable $profileDecides): bool
    {
        if ($isWrite && !$mayWrite) {
            return false;
        }
        if ($this->scopes !== [] && !self::anyProfileDecides($this->scopes, $name, $profileDecides)) {
            return false;
        }
        if ($this->policyProfiles !== null && !self::anyProfileDecides($this->policyProfiles, $name, $profileDecides)) {
            return false;
        }

        return true;
    }

    /** @param string[] $profiles */
    private static function anyProfileDecides(array $profiles, string $name, callable $profileDecides): bool
    {
        foreach ($profiles as $profile) {
            if ($profileDecides($profile, $name) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Decides like the server would for that profile: a profile that does not
     * exist decides false, any other is asked through expMcpToolSelection
     * (so [Tools] Enabled[] and Disabled[] apply as documented). An old ez_*
     * name is matched under its current name. One selection per profile.
     */
    public static function profileDecider(eZINI $ini): callable
    {
        $known = array_keys((new expMcpToolSelection($ini))->profiles());
        $selections = array();

        return static function (string $profile, string $name) use ($ini, $known, &$selections): bool {
            if (!in_array($profile, $known, true)) {
                return false;
            }
            $selections[$profile] ??= new expMcpToolSelection($ini, $profile);

            return $selections[$profile]->decide(expMcpToolSelection::currentName($name) ?? $name)['active'] === true;
        };
    }
}
