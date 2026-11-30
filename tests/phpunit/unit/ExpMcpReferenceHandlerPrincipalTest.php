<?php

declare(strict_types=1);

use Mcp\Server\Capability\Registry\ReferenceHandlerInterface;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Schema\Tool;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * The caller's token is verified again before every tool call.
 */
final class ExpMcpReferenceHandlerPrincipalTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists('expMcpPrincipal') || !class_exists(ToolReference::class)) {
            self::markTestSkipped('needs the MCP SDK');
        }
    }

    private static function principal(string $kind, string $login): expMcpPrincipal
    {
        return new expMcpPrincipal($kind, 'stdio', 14, $login, 1, 'ab12cd34', ['all'], null);
    }

    private static function reference(): ToolReference
    {
        $tool = new Tool(name: 't', title: null, inputSchema: ['type' => 'object', 'properties' => new stdClass()], description: 't', annotations: null);
        return new ToolReference($tool, static fn () => null);
    }

    /** @return array{0: expMcpReferenceHandler, 1: object} */
    private function handler(?callable $verify, ?callable $permit = null): array
    {
        $state = new stdClass();
        $state->runs = 0;
        $state->seen = null;
        $inner = new class($state) implements ReferenceHandlerInterface {
            public function __construct(private object $state) {}
            public function handle(\Mcp\Server\Capability\Registry\ElementReference $reference, array $arguments): mixed
            {
                $this->state->runs++;
                $this->state->seen = expMcpPrincipal::current();
                return ['ok' => true];
            }
        };
        return [new expMcpReferenceHandler(new Psr\Log\NullLogger(), $inner, $verify, $permit), $state];
    }

    public function testRevokedTokenStopsTheSecondCall(): void
    {
        $token = self::principal(expMcpPrincipal::KIND_TOKEN, 'editor');
        $calls = 0;
        [$handler, $state] = $this->handler(static function (expMcpPrincipal $p) use ($token, &$calls) {
            if (++$calls > 1) {
                throw new expMcpAuthException('revoked');
            }
            return $token;
        });

        $first = expMcpPrincipal::runWith($token, fn () => $handler->handle(self::reference(), []));
        self::assertFalse($first->isError);
        self::assertSame(1, $state->runs);

        $second = expMcpPrincipal::runWith($token, fn () => $handler->handle(self::reference(), []));
        self::assertTrue($second->isError);
        self::assertStringContainsString('revoked', $second->content[0]->text);
        self::assertSame(1, $state->runs, 'the tool did not run');
    }

    public function testFreshPrincipalIsCurrentInsideTheTool(): void
    {
        $old = self::principal(expMcpPrincipal::KIND_TOKEN, 'editor');
        $fresh = new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'stdio', 14, 'editor', 1, 'ab12cd34', ['all'], ['reader']);
        [$handler, $state] = $this->handler(static fn (expMcpPrincipal $p) => $fresh);

        expMcpPrincipal::runWith($old, fn () => $handler->handle(self::reference(), []));
        self::assertSame($fresh, $state->seen);
        self::assertNull(expMcpPrincipal::current());
    }

    public function testLegacyPrincipalNeverCallsTheVerifier(): void
    {
        $called = false;
        [$handler, $state] = $this->handler(static function (expMcpPrincipal $p) use (&$called) {
            $called = true;
            throw new expMcpAuthException('revoked');
        });
        $legacy = self::principal(expMcpPrincipal::KIND_LEGACY, '');

        $result = expMcpPrincipal::runWith($legacy, fn () => $handler->handle(self::reference(), []));
        self::assertFalse($result->isError);
        self::assertFalse($called);
        self::assertSame(1, $state->runs);

        $none = $handler->handle(self::reference(), []);
        self::assertFalse($none->isError);
        self::assertFalse($called);
    }

    public function testVerifierReceivesTheRawToken(): void
    {
        $token = new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'stdio', 14, 'editor', 1, 'ab12cd34', ['all'], null, 'exp_secret_raw');
        $got = null;
        [$handler] = $this->handler(static function (expMcpPrincipal $p) use (&$got, $token) {
            $got = $p->rawToken();
            return $token;
        });
        expMcpPrincipal::runWith($token, fn () => $handler->handle(self::reference(), []));
        self::assertSame('exp_secret_raw', $got);
    }

    public function testToolExcludedForTheFreshPrincipalDoesNotRun(): void
    {
        $old = self::principal(expMcpPrincipal::KIND_TOKEN, 'editor');
        $fresh = new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'stdio', 14, 'editor', 1, 'ab12cd34', ['all'], ['x']);
        [$handler, $state] = $this->handler(
            static fn (expMcpPrincipal $p) => $fresh,
            static fn (expMcpPrincipal $p, string $name): bool => $p->allowsTool($name, false, false, static fn (string $profile, string $tool): bool => false)
        );

        $result = expMcpPrincipal::runWith($old, fn () => $handler->handle(self::reference(), []));
        self::assertTrue($result->isError);
        self::assertSame(0, $state->runs);
    }

    public function testTokenPrincipalWithoutVerifierFailsClosed(): void
    {
        [$handler, $state] = $this->handler(null);
        $token = self::principal(expMcpPrincipal::KIND_TOKEN, 'editor');

        $result = expMcpPrincipal::runWith($token, fn () => $handler->handle(self::reference(), []));
        self::assertTrue($result->isError);
        self::assertSame(0, $state->runs);
    }

    public function testAuthExceptionIsAClientMistake(): void
    {
        self::assertTrue(expMcpReferenceHandler::isClientMistake(new expMcpAuthException('revoked')));
    }
}
