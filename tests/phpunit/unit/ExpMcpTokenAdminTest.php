<?php
/**
 * expMcpTokenAdmin: ownership, profiles, re-authentication mode,
 * validation, presentation, nonces, the create/rotate/revoke sequence
 * against a fake service and recorder, and the token file.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/admin/expmcptokenadmin.php';

final class ExpMcpTokenAdminTest extends TestCase
{
    private const NOW = 1800000000;
    private const TOKEN = 'expmcp_abcd1234_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

    // --- 2.1 ownerScope / canManage -------------------------------------

    public function testOwnerScope(): void
    {
        self::assertSame('any', expMcpTokenAdmin::ownerScope(['accessWord' => 'yes']));
        self::assertSame('self', expMcpTokenAdmin::ownerScope(['accessWord' => 'limited', 'policies' => [['Owner' => ['1']]]]));
        self::assertSame('any', expMcpTokenAdmin::ownerScope(['accessWord' => 'limited', 'policies' => [['Owner' => ['1', '2']]]]));
        self::assertSame('any', expMcpTokenAdmin::ownerScope(['accessWord' => 'limited', 'policies' => [['Owner' => ['1']], ['Owner' => ['2']]]]));
        self::assertSame('none', expMcpTokenAdmin::ownerScope(['accessWord' => 'no']));
        self::assertSame('none', expMcpTokenAdmin::ownerScope([]));
    }

    public function testSelfManagesOnlyOwnTokens(): void
    {
        self::assertTrue(expMcpTokenAdmin::canManage('self', 14, 14));
        self::assertFalse(expMcpTokenAdmin::canManage('self', 14, 15));
        self::assertTrue(expMcpTokenAdmin::canManage('any', 14, 15));
        self::assertFalse(expMcpTokenAdmin::canManage('none', 14, 14));
    }

    // --- 2.1 profilesFromAccess -----------------------------------------

    public function testProfilesFromAccess(): void
    {
        self::assertNull(expMcpTokenAdmin::profilesFromAccess(['accessWord' => 'yes']));
        self::assertSame(['core', 'write'], expMcpTokenAdmin::profilesFromAccess(['accessWord' => 'limited',
            'policies' => [['Profile' => ['core']], ['Profile' => ['write', 'core']]]]));
        self::assertNull(expMcpTokenAdmin::profilesFromAccess(['accessWord' => 'limited',
            'policies' => [['Profile' => ['core']], ['SiteAccess' => ['x']]]]));
    }

    public function testProfilesFromAccessNoThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        expMcpTokenAdmin::profilesFromAccess(['accessWord' => 'no']);
    }

    // --- 2.1 reauthMode / confirmed -------------------------------------

    private static function reauth(bool $on, bool $groupOn, array $groups = []): array
    {
        return ['enabled' => $on, 'groups' => ['mcp' => ['enabled' => $groupOn, 'rules' => [], 'user_groups' => $groups]]];
    }

    public function testReauthMode(): void
    {
        self::assertSame('password', expMcpTokenAdmin::reauthMode(null, [12]));
        self::assertSame('kernel', expMcpTokenAdmin::reauthMode(self::reauth(true, true), [12]));
        self::assertSame('kernel', expMcpTokenAdmin::reauthMode(self::reauth(true, true, [12, 13]), [4, 12]));
        self::assertSame('password', expMcpTokenAdmin::reauthMode(self::reauth(true, true, [13]), [12]));
        self::assertSame('password', expMcpTokenAdmin::reauthMode(self::reauth(false, true), [12]));
        self::assertSame('password', expMcpTokenAdmin::reauthMode(self::reauth(true, false), [12]));
        self::assertSame('password', expMcpTokenAdmin::reauthMode(['enabled' => true, 'groups' => []], [12]));
    }

    public function testConfirmed(): void
    {
        self::assertTrue(expMcpTokenAdmin::confirmed('kernel', true, null));
        self::assertFalse(expMcpTokenAdmin::confirmed('kernel', false, true));
        self::assertFalse(expMcpTokenAdmin::confirmed('kernel', null, null));
        self::assertTrue(expMcpTokenAdmin::confirmed('password', null, true));
        self::assertFalse(expMcpTokenAdmin::confirmed('password', true, false));
        self::assertFalse(expMcpTokenAdmin::confirmed('password', null, null));
        self::assertFalse(expMcpTokenAdmin::confirmed('', true, true));
        self::assertFalse(expMcpTokenAdmin::confirmed('other', true, true));
    }

    // --- 2.2 validateCreate ---------------------------------------------

    private static function context(array $over = []): array
    {
        return $over + [
            'user_id' => 14, 'user_exists' => true, 'user_enabled' => true, 'user_can_use' => true,
            'profiles' => ['core', 'write'], 'allowed_profiles' => null,
            'default_days' => 90, 'max_days' => 365,
        ];
    }

    private static function errors(array $input, array $context = []): array
    {
        return expMcpTokenAdmin::validateCreate($input + ['name' => 'agent'], self::context($context))['errors'];
    }

    public function testValidInputGivesValues(): void
    {
        $r = expMcpTokenAdmin::validateCreate(['name' => '  agent ', 'scopes' => 'core, write,core', 'days' => '30'], self::context());
        self::assertSame([], $r['errors']);
        self::assertSame(['name' => 'agent', 'scopes' => ['core', 'write'], 'days' => 30], $r['values']);
        $r = expMcpTokenAdmin::validateCreate(['name' => 'a', 'scopes' => ['write']], self::context());
        self::assertSame(['write'], $r['values']['scopes']);
    }

    public function testNameRules(): void
    {
        self::assertNotEmpty(self::errors(['name' => '   ']));
        self::assertNotEmpty(self::errors(['name' => str_repeat('a', 101)]));
        self::assertSame([], self::errors(['name' => str_repeat('ä', 100)]));
        self::assertNotEmpty(self::errors(['name' => "agent\x07x"]));
    }

    public function testUnknownProfileIsNamed(): void
    {
        $e = self::errors(['scopes' => 'core,nope']);
        self::assertCount(1, $e);
        self::assertStringContainsString('nope', $e[0]);
    }

    public function testProfileOutsideAllowedIsNamed(): void
    {
        $e = self::errors(['scopes' => 'write'], ['allowed_profiles' => ['core']]);
        self::assertCount(1, $e);
        self::assertStringContainsString('write', $e[0]);
        self::assertSame([], self::errors(['scopes' => 'core'], ['allowed_profiles' => ['core']]));
    }

    public function testDaysAboveMaximumNamesTheMaximum(): void
    {
        $e = self::errors(['days' => '366']);
        self::assertCount(1, $e);
        self::assertStringContainsString('365', $e[0]);
        self::assertNotEmpty(self::errors(['days' => '0']));
        self::assertNotEmpty(self::errors(['days' => 'ten']));
    }

    public function testEmptyDaysGiveTheDefault(): void
    {
        $r = expMcpTokenAdmin::validateCreate(['name' => 'a', 'days' => ''], self::context(['default_days' => 30]));
        self::assertSame([], $r['errors']);
        self::assertSame(30, $r['values']['days']);
    }

    public function testUserChecks(): void
    {
        self::assertNotEmpty(self::errors([], ['user_exists' => false]));
        self::assertNotEmpty(self::errors([], ['user_enabled' => false]));
        $e = self::errors([], ['user_can_use' => false]);
        self::assertCount(1, $e);
        self::assertStringContainsString('may not use the MCP server', $e[0]);
    }

    // --- 2.2 present ----------------------------------------------------

    private static function row(array $over = []): array
    {
        return $over + ['id' => 3, 'user_id' => 14, 'name' => 'agent', 'prefix' => 'abcd1234', 'scopes' => ['core'],
            'created' => self::NOW - 100, 'expires' => self::NOW + 100, 'last_used' => 0, 'revoked' => 0, 'created_by' => 14];
    }

    public function testPresentDropsHashAndUnknownKeys(): void
    {
        $p = expMcpTokenAdmin::present(self::row(['token_hash' => str_repeat('a', 64), 'secret' => 'x', 'user_login' => 'anna']), self::NOW);
        self::assertArrayNotHasKey('token_hash', $p);
        self::assertArrayNotHasKey('secret', $p);
        self::assertSame('anna', $p['user_login']);
        self::assertSame('abcd1234', $p['prefix']);
        self::assertStringNotContainsString(str_repeat('a', 64), json_encode($p));
    }

    public function testStatuses(): void
    {
        self::assertSame('active', expMcpTokenAdmin::present(self::row(), self::NOW)['status']);
        self::assertSame('expired', expMcpTokenAdmin::present(self::row(['expires' => self::NOW - 1]), self::NOW)['status']);
        self::assertSame('revoked', expMcpTokenAdmin::present(self::row(['revoked' => self::NOW - 5, 'expires' => self::NOW - 1]), self::NOW)['status']);
    }

    // --- 2.2 nonce ------------------------------------------------------

    public function testNonce(): void
    {
        $n = expMcpTokenAdmin::newNonce();
        self::assertMatchesRegularExpression('/\A[a-f0-9]{32,}\z/', $n);
        self::assertNotSame($n, expMcpTokenAdmin::newNonce());
        self::assertTrue(expMcpTokenAdmin::nonceMatches($n, $n));
        self::assertFalse(expMcpTokenAdmin::nonceMatches($n, $n . 'x'));
        self::assertFalse(expMcpTokenAdmin::nonceMatches(null, $n));
        self::assertFalse(expMcpTokenAdmin::nonceMatches('', ''));
        self::assertFalse(expMcpTokenAdmin::nonceMatches($n, null));
    }

    // --- 2.3 orchestration ----------------------------------------------

    private function fakes(?array $row = null, ?Throwable $throw = null): array
    {
        $service = new class($row, $throw, self::TOKEN) {
            public array $calls = [];
            public function __construct(private ?array $row, private ?Throwable $throw, private string $token) {}
            public function create(int $userId, string $name, ?int $days = null, array $scopes = [], int $createdBy = 0): array
            {
                $this->calls[] = ['create', $userId, $name, $days, $scopes, $createdBy];
                if ($this->throw) { throw $this->throw; }
                return ['token' => $this->token, 'row' => ['id' => 9, 'user_id' => $userId, 'name' => $name, 'prefix' => 'abcd1234',
                    'scopes' => $scopes, 'created' => 1, 'expires' => 2, 'last_used' => 0, 'revoked' => 0, 'created_by' => $createdBy]];
            }
            public function rotate(int $id, int $createdBy = 0): array
            {
                $this->calls[] = ['rotate', $id, $createdBy];
                if ($this->throw) { throw $this->throw; }
                return ['token' => $this->token, 'row' => ['id' => 10, 'user_id' => 14, 'name' => 'agent', 'prefix' => 'abcd1234',
                    'scopes' => [], 'created' => 1, 'expires' => 2, 'last_used' => 0, 'revoked' => 0, 'created_by' => $createdBy]];
            }
            public function revoke(int $id): bool
            {
                $this->calls[] = ['revoke', $id];
                if ($this->throw) { throw $this->throw; }
                return true;
            }
            public function fetch(int $id): ?array
            {
                $this->calls[] = ['fetch', $id];
                return $this->row;
            }
        };
        $recorder = new class {
            public array $records = [];
            public function record(string $action, array $facts): void { $this->records[] = [$action, $facts]; }
        };
        return [$service, $recorder];
    }

    private static function changes(object $service): array
    {
        return array_values(array_filter($service->calls, static fn($c) => $c[0] !== 'fetch'));
    }

    public function testValidCreateCallsServiceOnceAndRecordsPrefixOnly(): void
    {
        [$service, $recorder] = $this->fakes();
        $r = expMcpTokenAdmin::create($service, $recorder, ['name' => 'agent', 'scopes' => 'core', 'days' => '30'],
            self::context(), 'any', 7);
        self::assertTrue($r['ok']);
        self::assertSame(self::TOKEN, $r['token']);
        self::assertSame([['create', 14, 'agent', 30, ['core'], 7]], $service->calls);
        self::assertCount(1, $recorder->records);
        [$action, $facts] = $recorder->records[0];
        self::assertSame('token.create', $action);
        self::assertSame('done', $facts['outcome']);
        self::assertSame('abcd1234', $facts['prefix']);
        self::assertSame(7, $facts['actor']);
        self::assertSame(14, $facts['token_user']);
        self::assertStringNotContainsString(self::TOKEN, json_encode($facts));
        self::assertStringNotContainsString('AAAAAAAAAA', json_encode($facts));
    }

    public function testInvalidCreateTouchesNothing(): void
    {
        [$service, $recorder] = $this->fakes();
        $r = expMcpTokenAdmin::create($service, $recorder, ['name' => ''], self::context(), 'any', 7);
        self::assertFalse($r['ok']);
        self::assertNotEmpty($r['errors']);
        self::assertNull($r['token']);
        self::assertSame([], $service->calls);
        self::assertSame([], $recorder->records);
    }

    public function testCreateForAnotherUserUnderSelfIsRefused(): void
    {
        [$service, $recorder] = $this->fakes();
        $r = expMcpTokenAdmin::create($service, $recorder, ['name' => 'a'], self::context(), 'self', 7);
        self::assertFalse($r['ok']);
        self::assertSame([], $service->calls);
        self::assertSame([], $recorder->records);
    }

    public function testServiceRefusalIsRecordedWithItsMessage(): void
    {
        [$service, $recorder] = $this->fakes(null, new InvalidArgumentException('User 14 is disabled.'));
        $r = expMcpTokenAdmin::create($service, $recorder, ['name' => 'a'], self::context(), 'any', 7);
        self::assertFalse($r['ok']);
        self::assertSame(['User 14 is disabled.'], $r['errors']);
        self::assertCount(1, $recorder->records);
        self::assertSame('token.create', $recorder->records[0][0]);
        self::assertSame('refused', $recorder->records[0][1]['outcome']);
        self::assertSame('User 14 is disabled.', $recorder->records[0][1]['reason']);
    }

    public function testRotateOfRevokedOrExpiredIsRefusedBeforeTheService(): void
    {
        foreach ([['revoked' => self::NOW - 10], ['expires' => self::NOW - 10]] as $over) {
            [$service, $recorder] = $this->fakes(self::row($over));
            $r = expMcpTokenAdmin::rotate($service, $recorder, 3, 'any', 7, self::NOW);
            self::assertFalse($r['ok']);
            self::assertNull($r['token']);
            self::assertSame([], self::changes($service));
        }
    }

    public function testRotateOfActiveToken(): void
    {
        [$service, $recorder] = $this->fakes(self::row());
        $r = expMcpTokenAdmin::rotate($service, $recorder, 3, 'any', 7, self::NOW);
        self::assertTrue($r['ok']);
        self::assertSame(self::TOKEN, $r['token']);
        self::assertSame([['rotate', 3, 7]], self::changes($service));
        self::assertSame('token.rotate', $recorder->records[0][0]);
        self::assertSame('done', $recorder->records[0][1]['outcome']);
        self::assertStringNotContainsString(self::TOKEN, json_encode($recorder->records));
    }

    public function testRotateOrRevokeOfAnotherUsersTokenUnderSelf(): void
    {
        [$service, $recorder] = $this->fakes(self::row(['user_id' => 15]));
        self::assertFalse(expMcpTokenAdmin::rotate($service, $recorder, 3, 'self', 14, self::NOW)['ok']);
        self::assertFalse(expMcpTokenAdmin::revoke($service, $recorder, 3, 'self', 14, self::NOW)['ok']);
        self::assertSame([], self::changes($service));
        self::assertSame([], $recorder->records);
    }

    public function testUnknownTokenIsRefused(): void
    {
        [$service, $recorder] = $this->fakes(null);
        self::assertFalse(expMcpTokenAdmin::revoke($service, $recorder, 3, 'any', 7, self::NOW)['ok']);
        self::assertSame([], self::changes($service));
    }

    public function testRevokeTwiceKeepsTheOriginalTime(): void
    {
        [$service, $recorder] = $this->fakes(self::row(['revoked' => self::NOW - 500]));
        $r = expMcpTokenAdmin::revoke($service, $recorder, 3, 'any', 7, self::NOW);
        self::assertSame([], self::changes($service));
        self::assertSame(self::NOW - 500, $r['row']['revoked']);
        self::assertSame([], $recorder->records);
    }

    public function testRevokeOfActiveToken(): void
    {
        [$service, $recorder] = $this->fakes(self::row());
        $r = expMcpTokenAdmin::revoke($service, $recorder, 3, 'any', 7, self::NOW);
        self::assertTrue($r['ok']);
        self::assertSame([['revoke', 3]], self::changes($service));
        self::assertSame('token.revoke', $recorder->records[0][0]);
        self::assertSame('abcd1234', $recorder->records[0][1]['prefix']);
    }

    // --- 2.3 writeTokenFile ---------------------------------------------

    public function testWriteTokenFileMode0600AndNoOverwrite(): void
    {
        $dir = sys_get_temp_dir() . '/expmcp-token-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = $dir . '/token';
        try {
            expMcpTokenAdmin::writeTokenFile($file, self::TOKEN);
            clearstatcache();
            self::assertSame(0600, fileperms($file) & 0777);
            self::assertSame(self::TOKEN . "\n", file_get_contents($file));
            try {
                expMcpTokenAdmin::writeTokenFile($file, 'other');
                self::fail('An existing file must not be overwritten.');
            } catch (RuntimeException $e) {
                self::assertSame(self::TOKEN . "\n", file_get_contents($file));
            }
        } finally {
            @unlink($file);
            @rmdir($dir);
        }
    }
}
