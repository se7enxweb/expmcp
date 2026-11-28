<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Form, hash and lifetime of agent tokens, without a database.
 */
final class ExpMcpTokenFormatTest extends TestCase
{
    private const SECRET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQ';

    public function testNewTokenHasDocumentedForm(): void
    {
        $a = expMcpTokenService::formatToken(expMcpTokenService::newPrefix(), expMcpTokenService::newSecret());
        $b = expMcpTokenService::formatToken(expMcpTokenService::newPrefix(), expMcpTokenService::newSecret());
        $this->assertMatchesRegularExpression('/^expmcp_[a-z0-9]{8}_[A-Za-z0-9_-]{43}$/', $a);
        $this->assertNotSame($a, $b);
        $parsed = expMcpTokenService::parse($a);
        $this->assertNotNull($parsed);
        $this->assertSame($a, expMcpTokenService::formatToken($parsed['prefix'], $parsed['secret']));
    }

    /** @return array<string,array{string}> */
    public static function malformed(): array
    {
        return [
            'short pieces' => ['expmcp_ABC_x'],
            'wrong start' => ['token_abcdefgh_' . self::SECRET],
            'prefix 7' => ['expmcp_abcdefg_' . self::SECRET],
            'prefix 9' => ['expmcp_abcdefghi_' . self::SECRET],
            'no start' => ['abcdefgh_' . self::SECRET],
            'trailing newline' => ["expmcp_abcdefgh_" . self::SECRET . "\n"],
            'empty' => [''],
        ];
    }

    /** @dataProvider malformed */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformed')]
    public function testMalformedIsNotAToken(string $value): void
    {
        $this->assertNull(expMcpTokenService::parse($value));
    }

    public function testHashIsSha256Hex(): void
    {
        $this->assertSame(
            'bde1c2e7bab3ff6a4491ba166e46fa7ef55eb8493677949f721ad5c719569cc8',
            expMcpTokenService::hashOf('expmcp_abcdefgh_' . self::SECRET)
        );
    }

    public function testLifetime(): void
    {
        $this->assertSame(90 * 86400, expMcpTokenService::lifetimeSeconds(null, 90, 365));
        $this->assertSame(365 * 86400, expMcpTokenService::lifetimeSeconds(365, 90, 365));
    }

    public function testLifetimeAboveMaximumThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('365');
        expMcpTokenService::lifetimeSeconds(366, 90, 365);
    }

    public function testLifetimeZeroThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        expMcpTokenService::lifetimeSeconds(0, 90, 365);
    }
}
