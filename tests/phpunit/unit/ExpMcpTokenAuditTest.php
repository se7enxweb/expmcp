<?php
/**
 * expMcpTokenAudit: store rows for done and refused token management
 * actions, the argument allowlist without token or hash, a failing store,
 * and the token actions in the audit taxonomy branch.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

if (!interface_exists('expAuditTaxonomyBranch', false)) {
    interface expAuditTaxonomyBranch
    {
        public function events();
    }
}

require_once dirname(__DIR__, 3) . '/classes/expmcpauditbranch.php';
require_once dirname(__DIR__, 3) . '/classes/admin/expmcptokenaudit.php';

if (!class_exists('ExpMcpTokenAuditFakeStore', false)) {
    final class ExpMcpTokenAuditFakeStore
    {
        public array $calls = [];
        public bool $throw = false;

        public function started(string $tool, array $arguments, ?expMcpPrincipal $p): string
        {
            $this->calls[] = ['started', $tool, $arguments, $p];
            if ($this->throw) {
                throw new RuntimeException('database gone');
            }
            return 'corr1';
        }

        public function finish(string $correlation, string $phase, string $tool, array $actions, string $error = ''): bool
        {
            $this->calls[] = ['finish', $correlation, $phase, $tool, $actions];
            return true;
        }

        public function refused(string $tool, array $arguments, string $reason, ?expMcpPrincipal $p): bool
        {
            $this->calls[] = ['refused', $tool, $arguments, $reason, $p];
            return true;
        }
    }
}

final class ExpMcpTokenAuditTest extends TestCase
{
    private const TOKEN = 'expmcp_abcd1234_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
    private const HASH = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    private string $logFile;

    protected function setUp(): void
    {
        // The logger reads its directory and file permissions from site.ini.
        eZINI::$fixtures['site.ini'] = ['values' => ['FileSettings' => [
            'StorageDirPermissions' => '0750',
            'LogFilePermissions'    => '0640',
        ]]];
        $this->logFile = sys_get_temp_dir() . '/expmcp-token-audit-' . bin2hex(random_bytes(4)) . '/expmcp.log';
    }

    protected function tearDown(): void
    {
        foreach (glob(dirname($this->logFile) . "/*") ?: [] as $file) {
            unlink($file);
        }
        if (is_dir(dirname($this->logFile))) {
            rmdir(dirname($this->logFile));
        }
    }

    /** @var array<int, array{0: string, 1: array}> */
    private array $events = [];

    private function logger(): expMcpLogger
    {
        return new expMcpLogger($this->logFile);
    }

    private function audit(object $store): expMcpTokenAudit
    {
        return new expMcpTokenAudit($store, $this->logger(), function (string $name, array $data): void {
            $this->events[] = [$name, $data];
        });
    }

    public function testRowShape(): void
    {
        $store = new ExpMcpTokenAuditFakeStore();
        $this->audit($store)->record('token.create', [
            'outcome' => 'done', 'actor' => 14, 'transport' => 'admin', 'token_user' => 22,
            'prefix' => 'abcd1234', 'token_id' => 5, 'name' => 'agent', 'scopes' => ['core'], 'days' => 30,
        ]);

        self::assertCount(2, $store->calls);
        [$kind, $tool, $args, $p] = $store->calls[0];
        self::assertSame('started', $kind);
        self::assertSame('token_admin', $tool);
        self::assertSame('token.create', $args['action']);
        self::assertSame('abcd1234', $args['prefix']);
        self::assertSame(22, $args['token_user']);
        self::assertArrayNotHasKey('outcome', $args);
        self::assertArrayNotHasKey('actor', $args);
        self::assertInstanceOf(expMcpPrincipal::class, $p);
        self::assertFalse($p->isToken());
        self::assertSame('admin', $p->transport());
        self::assertSame(14, $p->userId());
        self::assertSame(['finish', 'corr1', 'done', 'token_admin', ['token.create']], $store->calls[1]);
        self::assertStringContainsString('AUDIT token.create', (string)file_get_contents($this->logFile));
        self::assertSame('system.mcp.token.create', $this->events[0][0]);
        self::assertSame('done', $this->events[0][1]['x']['outcome']);
    }

    public function testRefusedRow(): void
    {
        $store = new ExpMcpTokenAuditFakeStore();
        $this->audit($store)->record('token.reauth_refused', [
            'outcome' => 'refused', 'reason' => 'Wrong password', 'actor' => 0, 'transport' => 'cli',
            'token_id' => 5, 'prefix' => 'abcd1234', 'os_user' => 'deploy',
        ]);

        self::assertCount(1, $store->calls);
        [$kind, $tool, $args, $reason, $p] = $store->calls[0];
        self::assertSame('refused', $kind);
        self::assertSame('token_admin', $tool);
        self::assertSame('Wrong password', $reason);
        self::assertSame('token.reauth_refused', $args['action']);
        self::assertSame('deploy', $args['os_user']);
        self::assertSame('cli', $p->transport());
        self::assertSame(0, $p->userId());
    }

    public function testNoTokenOrHashInArguments(): void
    {
        $store = new ExpMcpTokenAuditFakeStore();
        $this->audit($store)->record('token.rotate', [
            'outcome' => 'done', 'actor' => 14, 'transport' => 'admin', 'prefix' => 'abcd1234',
            'name' => self::TOKEN, 'scopes' => ['core', self::HASH, 'x ' . self::TOKEN],
            'token' => self::TOKEN, 'token_hash' => self::HASH, 'days' => self::HASH,
        ]);

        $json = json_encode($store->calls[0][2]);
        self::assertStringNotContainsString(self::TOKEN, $json);
        self::assertStringNotContainsString(self::HASH, $json);
        self::assertSame(['core'], $store->calls[0][2]['scopes']);
        self::assertArrayNotHasKey('name', $store->calls[0][2]);
        $log = (string)file_get_contents($this->logFile);
        self::assertStringNotContainsString(self::TOKEN, $log);
        self::assertStringNotContainsString(self::HASH, $log);
    }

    public function testRotateKeepsSuccessorTokenInArguments(): void
    {
        $store = new ExpMcpTokenAuditFakeStore();
        $this->audit($store)->record('token.rotate', [
            'outcome' => 'done', 'actor' => 14, 'transport' => 'admin', 'prefix' => 'abcd1234', 'token_id' => 5,
            'new_prefix' => 'wxyz5678', 'new_token_id' => 6,
        ]);

        $args = $store->calls[0][2];
        self::assertSame('wxyz5678', $args['new_prefix']);
        self::assertSame(6, $args['new_token_id']);
    }

    public function testStoreFailureIsLogged(): void
    {
        $store = new ExpMcpTokenAuditFakeStore();
        $store->throw = true;
        $this->audit($store)->record('token.revoke', [
            'outcome' => 'done', 'actor' => 14, 'transport' => 'admin', 'prefix' => 'abcd1234',
        ]);

        $log = (string)file_get_contents($this->logFile);
        self::assertStringContainsString('ERROR', $log);
        self::assertStringContainsString('token.revoke', $log);
    }

    public function testHashInsideNameAndUppercaseHashAreDropped(): void
    {
        $store = new ExpMcpTokenAuditFakeStore();
        $this->audit($store)->record('token.create', [
            'outcome' => 'done', 'actor' => 14, 'transport' => 'admin',
            'name' => 'agent ' . self::HASH . ' x', 'prefix' => strtoupper(self::HASH),
        ]);

        $args = $store->calls[0][2];
        self::assertArrayNotHasKey('name', $args);
        self::assertArrayNotHasKey('prefix', $args);
        self::assertStringNotContainsStringIgnoringCase(self::HASH, (string)file_get_contents($this->logFile));
    }

    public function testReasonIsCleaned(): void
    {
        $store = new ExpMcpTokenAuditFakeStore();
        $this->audit($store)->record('token.revoke', [
            'outcome' => 'refused', 'actor' => 14, 'transport' => 'admin',
            'reason' => 'Unknown token ' . self::TOKEN,
        ]);

        self::assertSame('[redacted]', $store->calls[0][3]);
    }

    public function testThrowingEventDoesNotEscape(): void
    {
        $store = new ExpMcpTokenAuditFakeStore();
        $audit = new expMcpTokenAudit($store, $this->logger(), static function (): void {
            throw new RuntimeException('event sink down');
        });
        $audit->record('token.create', ['outcome' => 'done', 'actor' => 14, 'transport' => 'admin']);

        self::assertCount(2, $store->calls);
        self::assertStringContainsString('expAudit event failed', (string)file_get_contents($this->logFile));
    }

    public function testThrowingLoggerDoesNotEscape(): void
    {
        $logger = new class extends Psr\Log\AbstractLogger {
            public function log($level, $message, array $context = []): void
            {
                throw new RuntimeException('disk full');
            }
        };
        $store = new ExpMcpTokenAuditFakeStore();
        $store->throw = true;
        (new expMcpTokenAudit($store, $logger, static function (): void {
            throw new RuntimeException('x');
        }))->record('token.create', ['outcome' => 'done', 'actor' => 14]);

        self::assertCount(1, $store->calls);
    }

    public function testBranchListsTokenActions(): void
    {
        foreach (['token.create', 'token.rotate', 'token.revoke', 'token.reauth_refused'] as $action) {
            self::assertContains($action, expMcpAuditBranch::ACTIONS);
        }
    }
}
