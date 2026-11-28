<?php

declare(strict_types=1);

use Mcp\Exception\SessionStoreException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * A session table that cannot be read is not "no such session": exists()
 * throws, so the SDK answers 503 and the client retries instead of opening a
 * new session after a 404.
 */
final class ExpMcpSessionStoreFailureTest extends TestCase
{
    protected function setUp(): void
    {
        ExpMcpTestSupport::load();
        if (!interface_exists(\Mcp\Server\Session\SessionStoreInterface::class)) {
            self::markTestSkipped('mcp/sdk is not loadable here');
        }
        require_once dirname(__DIR__, 3) . '/classes/expmcpsessionstore.php';
    }

    /** @param array|false $rows what arrayQuery() answers */
    private static function store(array|false $rows): expMcpDatabaseSessionStore
    {
        $db = new class($rows) {
            public function __construct(private array|false $rows) {}
            public function arrayQuery(string $sql, array $params = []): array|false { return $this->rows; }
            public function escapeString(string $s): string { return addslashes($s); }
        };

        return new expMcpDatabaseSessionStore(7, 3600, $db, static fn(): int => 1000);
    }

    public function testExistsThrowsWhenTheDatabaseFails(): void
    {
        $this->expectException(SessionStoreException::class);
        self::store(false)->exists(Uuid::v4());
    }

    public function testExistsIsFalseForAnUnknownSession(): void
    {
        self::assertFalse(self::store([])->exists(Uuid::v4()));
    }

    public function testExistsIsTrueForAStoredSession(): void
    {
        self::assertTrue(self::store([['data' => '{}']])->exists(Uuid::v4()));
    }

    public function testReadStaysFalseWhenTheDatabaseFails(): void
    {
        self::assertFalse(self::store(false)->read(Uuid::v4()));
    }
}
