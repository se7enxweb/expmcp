<?php
/**
 * expMcpAuditStore without a database: a subclass captures the rows the
 * store would insert.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ExpMcpAuditStoreTest extends TestCase
{
    private function store(array $values = [], bool $fail = false): ExpMcpCapturingAuditStore
    {
        $ini = new eZINI('expmcp.ini', $values + [
            'Security' => ['WriteUserLogin' => 'mcp-writer'],
            'Privacy'  => ['RedactPersonalData' => 'true'],
        ]);
        $store = new ExpMcpCapturingAuditStore('site_a', $ini, null, static fn (): int => 1700000000, new expMcpRedactor());
        $store->fail = $fail;
        return $store;
    }

    private function tokenPrincipal(): expMcpPrincipal
    {
        return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 42, 'editor', 7, 'abcd1234');
    }

    public function testTokenPrincipalRowCarriesUserTokenTransportAndSiteaccess(): void
    {
        $store = $this->store();
        $correlation = $store->started('exp_content_write', ['action' => 'create', 'title' => 'T'], $this->tokenPrincipal());

        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $correlation);
        self::assertSame($correlation, $store->currentCorrelation());
        $row = $store->rows[0];
        self::assertSame(expMcpAuditStore::PHASE_STARTED, $row['phase']);
        self::assertSame(42, $row['user_id']);
        self::assertSame(7, $row['token_id']);
        self::assertSame('http', $row['transport']);
        self::assertSame('site_a', $row['siteaccess']);
        self::assertSame('exp_content_write', $row['tool']);
        self::assertSame('create', $row['action']);
        self::assertSame(1700000000, $row['created']);
        self::assertSame($correlation, $row['correlation']);
    }

    public function testLegacyRowCarriesTheWriteAccountAndNoToken(): void
    {
        $store = $this->store();
        $store->started('exp_content_write', [], null);
        $row = $store->rows[0];
        self::assertSame(14, $row['user_id']);
        self::assertSame(0, $row['token_id']);
        self::assertSame('stdio', $row['transport']);

        $store->started('exp_content_write', [], new expMcpPrincipal(expMcpPrincipal::KIND_LEGACY, 'stdio'));
        self::assertSame(14, $store->rows[1]['user_id']);
        self::assertSame(0, $store->rows[1]['token_id']);
    }

    public function testSecretArgumentIsRedacted(): void
    {
        $store = $this->store();
        $store->started('exp_user_write', ['password' => 'x'], null);
        $stored = json_decode($store->rows[0]['arguments'], true);
        self::assertArrayHasKey('password', $stored);
        self::assertNotSame('x', $stored['password']);
    }

    public function testEmailIsRedactedWithPersonalDataOn(): void
    {
        $store = $this->store();
        $store->started('exp_user_write', ['note' => 'mail jane@example.org'], null);
        self::assertStringNotContainsString('jane@example.org', $store->rows[0]['arguments']);
    }

    public function testLargeArgumentIsTruncatedWithinTheLimit(): void
    {
        $store = $this->store();
        $store->started('exp_content_write', ['body' => str_repeat('a', 20000)], null);
        $value = $store->rows[0]['arguments'];
        self::assertLessThanOrEqual(8192, strlen($value));
        $decoded = json_decode($value, true);
        self::assertTrue($decoded['truncated']);
        self::assertGreaterThan(20000, $decoded['bytes']);
        self::assertIsString($decoded['head']);
    }

    public function testConfiguredLimitIsHonoured(): void
    {
        $store = $this->store(['Audit' => ['MaxArgumentBytes' => '1000']]);
        $store->started('exp_content_write', ['body' => str_repeat("\u{00e9}\"", 3000)], null);
        self::assertLessThanOrEqual(1000, strlen($store->rows[0]['arguments']));
        self::assertNotNull(json_decode($store->rows[0]['arguments'], true));
    }

    public function testInvalidUtf8IsStored(): void
    {
        $store = $this->store();
        $store->started('exp_content_write', ['title' => "\xff"], null);
        self::assertCount(1, $store->rows);
        self::assertIsArray(json_decode($store->rows[0]['arguments'], true));
    }

    public function testSdkEntriesAreDropped(): void
    {
        $store = $this->store();
        $store->started('exp_content_write', ['_session' => 's', '_request' => 'r', 'a' => 1], null);
        $stored = json_decode($store->rows[0]['arguments'], true);
        self::assertSame(['a' => 1], $stored);
    }

    public function testFailingInsertMakesStartedThrowAndOthersReturnFalse(): void
    {
        $store = $this->store([], true);
        try {
            $store->started('exp_content_write', [], null);
            self::fail('expected exception');
        } catch (expMcpAuditUnavailableException $e) {
            self::assertInstanceOf(RuntimeException::class, $e);
        }
        self::assertFalse($store->finish(str_repeat('a', 32), expMcpAuditStore::PHASE_DONE, 'exp_content_write', []));
        self::assertFalse($store->refused('exp_content_write', [], 'no', null));
    }

    public function testNotedActionsGoIntoTheOutcomeRow(): void
    {
        $store = $this->store();
        $correlation = $store->started('exp_content_write', [], $this->tokenPrincipal());
        $store->noteAction('content.create', ['object_id' => 5]);
        $store->noteAction('content.publish', ['object_id' => 5]);
        $actions = $store->takeActions();
        self::assertCount(2, $actions);
        self::assertSame([], $store->takeActions());

        self::assertTrue($store->finish($correlation, expMcpAuditStore::PHASE_DONE, 'exp_content_write', $actions));
        $row = $store->rows[1];
        self::assertSame(expMcpAuditStore::PHASE_DONE, $row['phase']);
        self::assertSame('content.create,content.publish', $row['action']);
        self::assertSame($correlation, $row['correlation']);
        self::assertSame(42, $row['user_id']);
        self::assertStringContainsString('object_id', $row['outcome']);
    }

    public function testActionColumnIsCutAt255(): void
    {
        $store = $this->store();
        $actions = [];
        for ($i = 0; $i < 40; $i++) {
            $actions[] = ['action' => 'content.action_' . $i, 'details' => []];
        }
        self::assertTrue($store->finish(str_repeat('b', 32), expMcpAuditStore::PHASE_FAILED, 'exp_content_write', $actions, 'boom'));
        self::assertSame(255, strlen($store->rows[0]['action']));
        self::assertSame(expMcpAuditStore::PHASE_FAILED, $store->rows[0]['phase']);
        self::assertStringContainsString('boom', $store->rows[0]['outcome']);
    }

    public function testRefusedRowCarriesTheReason(): void
    {
        $store = $this->store();
        self::assertTrue($store->refused('exp_content_write', ['action' => 'delete'], 'not allowed', $this->tokenPrincipal()));
        $row = $store->rows[0];
        self::assertSame(expMcpAuditStore::PHASE_REFUSED, $row['phase']);
        self::assertSame('delete', $row['action']);
        self::assertStringContainsString('not allowed', $row['outcome']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $row['correlation']);
    }

    public function testAuthFailedRowCarriesReasonPrefixAndIds(): void
    {
        $store = new ExpMcpCountingAuditStore('site_a', new eZINI('expmcp.ini', []), null, static fn (): int => 1700000000);
        self::assertTrue($store->authFailed('revoked', 'abcd1234', 'http', ['user_id' => 42, 'token_id' => 7]));
        $row = $store->rows[0];
        self::assertSame(expMcpAuditStore::PHASE_AUTH_FAILED, $row['phase']);
        self::assertSame('revoked', $row['action']);
        self::assertSame(42, $row['user_id']);
        self::assertSame(7, $row['token_id']);
        self::assertSame('http', $row['transport']);
        self::assertSame(['reason' => 'revoked', 'prefix' => 'abcd1234'], json_decode($row['outcome'], true));
    }

    public function testAuthFailedAtTheCapStoresNothingAndWarnsOncePerMinute(): void
    {
        $now = 1700000000 - (1700000000 % 60);
        $store = new ExpMcpCountingAuditStore('site_a', new eZINI('expmcp.ini', ['Audit' => ['MaxAuthFailedPerMinute' => '3']]),
                                              null, static function () use (&$now): int { return $now; });
        $store->recent = 2;
        self::assertTrue($store->authFailed('unknown', 'p1', 'http'));
        self::assertSame($now - 60, $store->since);

        $store->recent = 3;
        self::assertFalse($store->authFailed('unknown', 'p2', 'http'));
        $now += 30;
        self::assertFalse($store->authFailed('unknown', 'p3', 'http'));
        self::assertCount(1, $store->rows);
        self::assertCount(1, $store->warnings);
        self::assertStringContainsString('over the cap were not recorded', $store->warnings[0]);

        $now += 30; // next minute
        self::assertFalse($store->authFailed('unknown', 'p4', 'http'));
        self::assertCount(2, $store->warnings);
    }

    public function testFailingAuthFailedInsertReturnsFalse(): void
    {
        $store = new ExpMcpCountingAuditStore('site_a', new eZINI('expmcp.ini', []), null, static fn (): int => 1700000000);
        $store->fail = true;
        self::assertFalse($store->authFailed('unknown', 'p', 'stdio'));
    }

    public function testServerRegistersTheListenerBeforeTheFirstVerify(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/bin/php/server.php');
        $listener = strpos($source, "addFailureListener( array( \$authAuditStore, 'authFailed' ) )");
        self::assertNotFalse($listener);
        self::assertLessThan(strpos($source, "->verify( \$token, 'stdio' )"), $listener);
        self::assertLessThan(strpos($source, "->verify( \$bearer, 'http' )"), $listener);
        // not inside the stdio-only branch
        self::assertLessThan(strpos($source, "if ( \$transportName === 'stdio' )"), $listener);
    }

    public function testCliSafeReplacesControlCharacters(): void
    {
        $out = expMcpAuditStore::cliSafe("a\x1b[31mb\rc\nd\x7fe\xc2\x9bf\x00g\tü");
        foreach (["\x1b", "\r", "\n", "\x7f", "\xc2\x9b", "\x00", "\t"] as $raw) {
            $this->assertStringNotContainsString($raw, $out);
        }
        $this->assertSame('a?[31mb?c?d?e?f?g?ü', $out);
    }

    public function testCliSafeReplacesInvalidUtf8(): void
    {
        $this->assertSame('a?b', expMcpAuditStore::cliSafe("a\x9bb"));
    }
}

final class ExpMcpCapturingAuditStore extends expMcpAuditStore
{
    public array $rows = [];
    public bool $fail = false;

    protected function insertRow(array $row): void
    {
        if ($this->fail) {
            throw new RuntimeException('table missing');
        }
        $this->rows[] = $row;
    }

    protected function writeAccountId(): int
    {
        return 14;
    }
}

final class ExpMcpCountingAuditStore extends expMcpAuditStore
{
    public array $rows = [];
    public array $warnings = [];
    public bool $fail = false;
    public int $recent = 0;
    public ?int $since = null;

    protected function insertRow(array $row): void
    {
        if ($this->fail) {
            throw new RuntimeException('table missing');
        }
        $this->rows[] = $row;
    }

    protected function countRecentAuthFailures(int $since): int
    {
        $this->since = $since;
        return $this->recent;
    }

    protected function warn(string $message, ?Throwable $e): void
    {
        $this->warnings[] = $message;
    }
}
