<?php
/**
 * Agent tokens: form, hashing and lifetime. A token reads
 * expmcp_<8 chars [a-z0-9]>_<43 chars base64url>; the prefix is public and
 * identifies the row, the secret is 256 random bits. Only the SHA-256 of the
 * whole token is ever stored.
 *
 * An instance stores, verifies, revokes and rotates tokens in the table
 * expmcp_token. Row arrays it returns never carry the hash; the full token
 * exists once, in the return value of create() or rotate(). Refusals, their
 * messages and the failure listeners carry the prefix at most.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
class expMcpTokenService
{
    private const PATTERN = '/\Aexpmcp_([a-z0-9]{8})_([A-Za-z0-9_-]{43})\z/';
    private const PREFIX_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';
    private const TABLE = 'expmcp_token';
    private const PREFIX_RETRIES = 3;
    private const NAME_MAX = 100;
    private const SCOPES_MAX = 255;

    public const DEFAULT_LIFETIME_DAYS = 90;
    public const MAX_LIFETIME_DAYS = 365;
    public const LAST_USED_INTERVAL = 60;

    /** @var callable[] */
    private static array $failureListeners = [];

    /** @var eZDBInterface */
    private $db;
    /** @var callable(): int */
    private $clock;
    private eZINI $ini;

    /**
     * @param eZDBInterface|null $db    default eZDB::instance()
     * @param callable|null      $clock returns the current Unix time, default time()
     * @param eZINI|null         $ini   expmcp.ini, default expMcpSettings::ini()
     */
    public function __construct($db = null, ?callable $clock = null, ?eZINI $ini = null)
    {
        $this->db = $db ?? eZDB::instance();
        $this->clock = $clock ?? static function (): int {
            return time();
        };
        $this->ini = $ini ?? expMcpSettings::ini();
    }

    /**
     * Called on every failed verify() with (string $reason, string $prefix,
     * string $transport, array $context). Static, so a listener registered at
     * boot sees the failures of every instance. The prefix is '' for a
     * malformed value; nothing passed carries the secret.
     */
    public static function addFailureListener(callable $listener): void
    {
        self::$failureListeners[] = $listener;
    }

    public static function resetFailureListeners(): void
    {
        self::$failureListeners = [];
    }

    /**
     * Creates a token for an enabled user.
     *
     * @param string[] $scopes names of [ToolProfile_<name>] blocks, empty for no narrowing
     * @return array{token:string,row:array} the full token (its only appearance) and the stored row without hash
     * @throws InvalidArgumentException on an unknown or disabled user, a bad name, lifetime or scope
     */
    public function create(int $userId, string $name, ?int $lifetimeDays = null, array $scopes = [], int $createdBy = 0): array
    {
        $this->assertUsableUser($userId);
        $name = $this->validName($name);
        $lifetime = self::lifetimeSeconds($lifetimeDays, $this->defaultLifetimeDays(), $this->maxLifetimeDays());
        $scopes = $this->validScopes($scopes);

        return $this->store($userId, $name, $lifetime, $scopes, $createdBy, 0);
    }

    /**
     * Checks a presented token: form, known prefix, hash, not revoked, not
     * expired, user exists, user enabled, user holds mcp/use. The policy is
     * read on every call, so a removed role stops the token at the next one.
     *
     * @throws expMcpAuthException with the reason and the prefix of the refused token
     */
    public function verify(#[\SensitiveParameter] string $token, string $transport): expMcpPrincipal
    {
        $parts = self::parse($token);
        if ($parts === null) {
            $this->refuse(expMcpAuthException::MALFORMED, '', $transport, []);
        }
        $prefix = $parts['prefix'];

        $row = $this->fetchStored('prefix = \'' . $this->db->escapeString($prefix) . '\'');
        if ($row === null) {
            $this->refuse(expMcpAuthException::UNKNOWN, $prefix, $transport, []);
        }
        if (!hash_equals((string) $row['token_hash'], self::hashOf($token))) {
            $this->refuse(expMcpAuthException::UNKNOWN, $prefix, $transport, []);
        }

        $context = ['token_id' => (int) $row['id'], 'user_id' => (int) $row['user_id']];
        $now = $this->now();
        if ((int) $row['revoked'] > 0) {
            $this->refuse(expMcpAuthException::REVOKED, $prefix, $transport, $context);
        }
        if ($now >= (int) $row['expires']) {
            $this->refuse(expMcpAuthException::EXPIRED, $prefix, $transport, $context);
        }
        $user = eZUser::fetch((int) $row['user_id']);
        if (!$user instanceof eZUser) {
            $this->refuse(expMcpAuthException::USER_MISSING, $prefix, $transport, $context);
        }
        if (!$user->isEnabled(false)) {
            $this->refuse(expMcpAuthException::USER_DISABLED, $prefix, $transport, $context);
        }
        $policyProfiles = $this->policyProfiles($user, $prefix, $transport, $context);

        if ($now - (int) $row['last_used'] >= $this->lastUsedInterval()) {
            $this->db->query('UPDATE ' . self::TABLE . ' SET last_used = ' . (int) $now
                . ' WHERE id = ' . (int) $row['id']);
        }

        return new expMcpPrincipal(
            expMcpPrincipal::KIND_TOKEN,
            $transport,
            (int) $row['user_id'],
            (string) $user->attribute('login'),
            (int) $row['id'],
            $prefix,
            self::scopeList((string) $row['scopes']),
            $policyProfiles,
            $token
        );
    }

    /**
     * Revokes a token from now on. Revoking a revoked token keeps its first
     * revocation time.
     *
     * @return bool false when there is no such token
     */
    public function revoke(int $id): bool
    {
        if ($this->fetchStored('id = ' . (int) $id) === null) {
            return false;
        }
        $this->db->query('UPDATE ' . self::TABLE . ' SET revoked = ' . (int) $this->now()
            . ' WHERE id = ' . (int) $id . ' AND revoked = 0');
        return true;
    }

    /**
     * Replaces a token by a new one with the same user, name and scopes and
     * the original lifetime (capped at the maximum); the old token is revoked
     * in the same transaction.
     *
     * @return array{token:string,row:array}
     * @throws InvalidArgumentException when the token does not exist, is revoked, or its user cannot use tokens
     */
    public function rotate(int $id, int $createdBy = 0): array
    {
        $row = $this->fetchStored('id = ' . (int) $id);
        if ($row === null) {
            throw new InvalidArgumentException('There is no token with id ' . (int) $id . '.');
        }
        if ((int) $row['revoked'] > 0) {
            throw new InvalidArgumentException('Token ' . $row['prefix'] . ' is revoked and cannot be rotated.');
        }
        $this->assertUsableUser((int) $row['user_id']);

        $days = (int) ceil(max(0, (int) $row['expires'] - (int) $row['created']) / 86400);
        $days = max(1, min($days, $this->maxLifetimeDays()));

        return $this->store((int) $row['user_id'], (string) $row['name'], $days * 86400,
            self::scopeList((string) $row['scopes']), $createdBy, (int) $id);
    }

    /** @return array|null the row without hash */
    public function fetch(int $id): ?array
    {
        $row = $this->fetchStored('id = ' . (int) $id);
        return $row === null ? null : self::publicRow($row);
    }

    /** @return array|null the row without hash */
    public function fetchByPrefix(string $prefix): ?array
    {
        $row = $this->fetchStored('prefix = \'' . $this->db->escapeString($prefix) . '\'');
        return $row === null ? null : self::publicRow($row);
    }

    /** @return array[] rows without hash, newest first */
    public function listTokens(?int $userId = null): array
    {
        $sql = 'SELECT * FROM ' . self::TABLE
            . ($userId !== null ? ' WHERE user_id = ' . (int) $userId : '')
            . ' ORDER BY created DESC, id DESC';
        return array_map([self::class, 'publicRow'], $this->db->arrayQuery($sql) ?: []);
    }

    /**
     * Inserts a new row under a fresh prefix, retrying with another prefix
     * when the unique index refuses one, and revokes $revokeId in the same
     * transaction when it is not 0.
     */
    private function store(int $userId, string $name, int $lifetime, array $scopes, int $createdBy, int $revokeId): array
    {
        $now = $this->now();
        for ($attempt = 0; $attempt <= self::PREFIX_RETRIES; $attempt++) {
            $prefix = self::newPrefix();
            if ($this->prefixTaken($prefix)) {
                continue;
            }
            $token = self::formatToken($prefix, self::newSecret());

            $depth = (int) $this->db->transactionCounter();
            $this->db->begin();
            if (!$this->insert([
                'user_id' => $userId,
                'name' => $name,
                'prefix' => $prefix,
                'token_hash' => self::hashOf($token),
                'scopes' => implode(',', $scopes),
                'created' => $now,
                'expires' => $now + $lifetime,
                'last_used' => 0,
                'revoked' => 0,
                'created_by' => $createdBy,
            ])) {
                if ((int) $this->db->transactionCounter() > $depth) {
                    $this->db->rollback();
                }
                if ($this->prefixTaken($prefix)) {
                    continue;
                }
                throw new RuntimeException('The token could not be stored.');
            }
            $id = (int) $this->db->lastSerialID(self::TABLE, 'id');
            if ($revokeId > 0) {
                $this->db->query('UPDATE ' . self::TABLE . ' SET revoked = ' . (int) $now
                    . ' WHERE id = ' . (int) $revokeId . ' AND revoked = 0');
            }
            if (!$this->db->commit()) {
                throw new RuntimeException('The token could not be stored.');
            }

            $row = $this->fetchStored('id = ' . $id);
            if ($row === null) {
                throw new RuntimeException('The token could not be stored.');
            }
            return ['token' => $token, 'row' => self::publicRow($row)];
        }

        throw new RuntimeException('No free token prefix found after ' . (self::PREFIX_RETRIES + 1) . ' attempts.');
    }

    /**
     * One INSERT with the database's exceptions switched on, so a refusal of
     * the unique index comes back here instead of ending the request.
     */
    private function insert(array $fields): bool
    {
        $values = [];
        foreach ($fields as $column => $value) {
            $values[] = is_int($value) ? (string) $value : '\'' . $this->db->escapeString((string) $value) . '\'';
        }
        $sql = 'INSERT INTO ' . self::TABLE . ' (' . implode(', ', array_keys($fields)) . ') VALUES ('
            . implode(', ', $values) . ')';

        $canSwitch = method_exists($this->db, 'setErrorHandling');
        $previous = $canSwitch ? self::errorHandling($this->db) : null;
        if ($canSwitch) {
            $this->db->setErrorHandling(eZDB::ERROR_HANDLING_EXCEPTIONS);
        }
        try {
            return $this->db->query($sql) !== false;
        } catch (eZDBException $e) {
            return false;
        } finally {
            if ($canSwitch) {
                $this->db->setErrorHandling($previous);
            }
        }
    }

    private static function errorHandling($db): int
    {
        if (!$db instanceof eZDBInterface || !property_exists($db, 'errorHandling')) {
            return eZDB::ERROR_HANDLING_STANDARD;
        }
        return (int) (new ReflectionProperty(eZDBInterface::class, 'errorHandling'))->getValue($db);
    }

    private function prefixTaken(string $prefix): bool
    {
        return $this->fetchStored('prefix = \'' . $this->db->escapeString($prefix) . '\'') !== null;
    }

    /** @return array|null the stored row including the hash; never leaves this class */
    private function fetchStored(string $where): ?array
    {
        $rows = $this->db->arrayQuery('SELECT * FROM ' . self::TABLE . ' WHERE ' . $where, ['limit' => 1]);
        return is_array($rows) && isset($rows[0]) ? $rows[0] : null;
    }

    private static function publicRow(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'user_id' => (int) $row['user_id'],
            'name' => (string) $row['name'],
            'prefix' => (string) $row['prefix'],
            'scopes' => self::scopeList((string) $row['scopes']),
            'created' => (int) $row['created'],
            'expires' => (int) $row['expires'],
            'last_used' => (int) $row['last_used'],
            'revoked' => (int) $row['revoked'],
            'created_by' => (int) $row['created_by'],
        ];
    }

    /** @return string[] */
    private static function scopeList(string $scopes): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $scopes)), 'strlen'));
    }

    /**
     * Tells every failure listener about a refused sign-in. verify() uses it
     * for its own refusals; the HTTP gate for a wrong shared token. Never
     * pass a secret or a token value; $prefix is '' when there is none.
     */
    public static function reportFailure(string $reason, string $prefix, string $transport, array $context = []): void
    {
        foreach (self::$failureListeners as $listener) {
            try {
                $listener($reason, $prefix, $transport, $context);
            } catch (Throwable $e) {
                // A broken listener must not turn a refusal into an acceptance or hide the reason.
                if (class_exists('eZDebug')) {
                    eZDebug::writeError('Token failure listener failed: ' . get_class($e), __METHOD__);
                }
            }
        }
    }

    private function refuse(string $reason, string $prefix, string $transport, array $context): never
    {
        self::reportFailure($reason, $prefix, $transport, $context);
        throw new expMcpAuthException($reason, $prefix);
    }

    /**
     * The tool profiles the user's mcp/use policies allow: null for every
     * profile (an unlimited policy, or a policy without the limitation
     * Profile), else the union of the Profile values of all policies.
     *
     * @return string[]|null
     */
    private function policyProfiles(eZUser $user, string $prefix, string $transport, array $context): ?array
    {
        $access = self::uncachedAccess($user, 'mcp', 'use');
        $word = $access['accessWord'];
        if ($word === 'yes') {
            return null;
        }
        if ($word !== 'limited' || empty($access['policies'])) {
            $this->refuse(expMcpAuthException::NO_POLICY, $prefix, $transport, $context);
        }
        $profiles = [];
        foreach ((array) $access['policies'] as $policy) {
            if (!is_array($policy)) {
                $this->refuse(expMcpAuthException::NO_POLICY, $prefix, $transport, $context);
            }
            if (!isset($policy['Profile'])) {
                return null;
            }
            foreach ((array) $policy['Profile'] as $profile) {
                $profiles[(string) $profile] = (string) $profile;
            }
        }
        return array_values($profiles);
    }

    /**
     * The user's access to a module function, computed from the roles on
     * every call. eZUser::hasAccessTo() reads the per-user cache, which a
     * long-running stdio or HTTP process loads once, so a removed role would
     * not stop a token there.
     *
     * @return array{accessWord: string, policies?: array}
     */
    private static function uncachedAccess(eZUser $user, string $module, string $function): array
    {
        $accessArray = $user->generateAccessArray();
        $functionArray = $accessArray['*']['*'] ?? [];
        if (isset($accessArray[$module]['*'])) {
            $functionArray = array_merge_recursive($functionArray, $accessArray[$module]['*']);
        }
        if (isset($accessArray[$module][$function])) {
            $functionArray = array_merge_recursive($functionArray, $accessArray[$module][$function]);
        }
        if (!$functionArray) {
            return ['accessWord' => 'no'];
        }
        if (isset($functionArray['*']) && ($functionArray['*'] == '*' || in_array('*', (array) $functionArray['*']))) {
            return ['accessWord' => 'yes'];
        }
        return ['accessWord' => 'limited', 'policies' => $functionArray];
    }

    private function assertUsableUser(int $userId): void
    {
        $user = eZUser::fetch($userId);
        if (!$user instanceof eZUser) {
            throw new InvalidArgumentException('There is no user with id ' . $userId . '.');
        }
        if (!$user->isEnabled(false)) {
            throw new InvalidArgumentException('User ' . $userId . ' is disabled.');
        }
    }

    private function validName(string $name): string
    {
        $name = trim($name);
        $length = mb_strlen($name, 'UTF-8');
        if ($length < 1 || $length > self::NAME_MAX) {
            throw new InvalidArgumentException('The token name must have 1 to ' . self::NAME_MAX . ' characters.');
        }
        return $name;
    }

    /** @return string[] */
    private function validScopes(array $scopes): array
    {
        $valid = [];
        foreach ($scopes as $scope) {
            $scope = trim((string) $scope);
            if ($scope === '') {
                continue;
            }
            if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $scope) || !$this->ini->hasGroup('ToolProfile_' . $scope)) {
                throw new InvalidArgumentException('Unknown tool profile "' . $scope . '": a scope must name a [ToolProfile_<name>] block of expmcp.ini.');
            }
            $valid[$scope] = $scope;
        }
        $valid = array_values($valid);
        if (strlen(implode(',', $valid)) > self::SCOPES_MAX) {
            throw new InvalidArgumentException('The scopes are longer than ' . self::SCOPES_MAX . ' characters.');
        }
        return $valid;
    }

    private function now(): int
    {
        return (int) ($this->clock)();
    }

    private function defaultLifetimeDays(): int
    {
        return $this->intSetting('DefaultLifetimeDays', self::DEFAULT_LIFETIME_DAYS);
    }

    private function maxLifetimeDays(): int
    {
        return $this->intSetting('MaxLifetimeDays', self::MAX_LIFETIME_DAYS);
    }

    private function lastUsedInterval(): int
    {
        return $this->intSetting('LastUsedInterval', self::LAST_USED_INTERVAL);
    }

    /** A positive whole number from [TokenSettings], $default when missing or not positive. */
    private function intSetting(string $name, int $default): int
    {
        $value = expMcpSettings::value($this->ini, 'TokenSettings', $name, (string) $default);
        return ctype_digit((string) $value) && (int) $value > 0 ? (int) $value : $default;
    }

    /** @return array{prefix:string,secret:string}|null null when the value is not of token form */
    public static function parse(#[\SensitiveParameter] string $token): ?array
    {
        if (preg_match(self::PATTERN, $token, $m) !== 1) {
            return null;
        }
        return ['prefix' => $m[1], 'secret' => $m[2]];
    }

    /** @return string SHA-256 of the whole token as 64 hex characters */
    public static function hashOf(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    public static function newPrefix(): string
    {
        $prefix = '';
        $max = strlen(self::PREFIX_ALPHABET) - 1;
        for ($i = 0; $i < 8; $i++) {
            $prefix .= self::PREFIX_ALPHABET[random_int(0, $max)];
        }
        return $prefix;
    }

    /** @return string 32 random bytes as unpadded base64url (43 characters) */
    public static function newSecret(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function formatToken(string $prefix, string $secret): string
    {
        return 'expmcp_' . $prefix . '_' . $secret;
    }

    /**
     * @param int|null $days requested lifetime in days, null for the default
     * @return int lifetime in seconds
     * @throws InvalidArgumentException when outside 1..$max
     */
    public static function lifetimeSeconds(?int $days, int $default, int $max): int
    {
        $days ??= $default;
        if ($days < 1 || $days > $max) {
            throw new InvalidArgumentException('Lifetime must be between 1 and ' . $max . ' days.');
        }
        return $days * 86400;
    }
}
