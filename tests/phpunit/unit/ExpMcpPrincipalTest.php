<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * The caller principal: the process-wide holder (current(), runWith()), the raw token kept out of toArray(), and the
 * values the role editor offers for the limitation Profile of mcp/use.
 */
final class ExpMcpPrincipalTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
    }

    private static function token(int $id): expMcpPrincipal
    {
        return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 14, 'admin', $id, 'ab12cd34', ['core'], null, 'expmcp_ab12cd34_secret');
    }

    public function testNothingIsCurrentOutsideRunWith(): void
    {
        self::assertNull(expMcpPrincipal::current());
    }

    public function testRunWithSetsThePrincipalReturnsTheResultAndRestores(): void
    {
        $principal = self::token(1);
        $result = expMcpPrincipal::runWith($principal, static function () use ($principal): string {
            self::assertSame($principal, expMcpPrincipal::current());
            return 'done';
        });

        self::assertSame('done', $result);
        self::assertNull(expMcpPrincipal::current());
    }

    public function testRunWithRestoresThePreviousPrincipalWhenTheCallableThrows(): void
    {
        $outer = self::token(1);
        $inner = self::token(2);

        expMcpPrincipal::runWith($outer, static function () use ($outer, $inner): void {
            try {
                expMcpPrincipal::runWith($inner, static function () use ($inner): void {
                    self::assertSame($inner, expMcpPrincipal::current());
                    throw new RuntimeException('tool failed');
                });
                self::fail('the exception was swallowed');
            } catch (RuntimeException $e) {
                self::assertSame('tool failed', $e->getMessage());
            }
            self::assertSame($outer, expMcpPrincipal::current());
        });

        self::assertNull(expMcpPrincipal::current());
    }

    public function testNestedRunWithRestoresEachLevel(): void
    {
        $outer = self::token(1);
        $inner = new expMcpPrincipal(expMcpPrincipal::KIND_LEGACY, 'stdio');

        $seen = expMcpPrincipal::runWith($outer, static function () use ($outer, $inner): array {
            $during = expMcpPrincipal::runWith($inner, static function (): string {
                return expMcpPrincipal::current()->callerKey();
            });
            return [$during, expMcpPrincipal::current()->callerKey()];
        });

        self::assertSame(['legacy', 'token:1'], $seen);
        self::assertNull(expMcpPrincipal::current());
    }

    public function testToArrayAndDebugOutputCarryNoRawToken(): void
    {
        $principal = self::token(3);
        self::assertArrayNotHasKey('rawToken', $principal->toArray());
        self::assertStringNotContainsString('secret', print_r($principal, true));
        self::assertSame('expmcp_ab12cd34_secret', $principal->rawToken());
    }

    public function testProfileLimitationValuesListEveryToolProfileBlock(): void
    {
        $ini = ExpMcpTestSupport::ini(['ToolProfile_extra' => ['Description' => 'test only', 'Tools' => ['exp_system_info']]]);
        $values = expMcpPrincipal::profileLimitationValues($ini);

        $expected = [];
        foreach (array_keys(ExpMcpTestSupport::shippedIni()) as $group) {
            if (str_starts_with((string) $group, 'ToolProfile_')) {
                $name = substr((string) $group, strlen('ToolProfile_'));
                $expected[$name] = ['id' => $name, 'name' => $name];
            }
        }
        $expected['extra'] = ['id' => 'extra', 'name' => 'extra'];
        ksort($expected);

        self::assertArrayHasKey('content', $expected, 'the shipped expmcp.ini has a content profile');
        self::assertSame(array_values($expected), $values);
    }

    public function testModuleDeclaresMcpUseWithAProfileLimitationTheRoleEditorCanInstantiate(): void
    {
        $functions = (static function (): array {
            include dirname(__DIR__, 3) . '/modules/mcp/module.php';
            return $FunctionList;
        })();

        self::assertArrayHasKey('use', $functions);
        $profile = $functions['use']['Profile'];
        self::assertSame('Profile', $profile['name']);
        self::assertSame(array(), $profile['values']);
        self::assertSame(array(), $profile['parameter']);
        // the kernel's role editor does exactly this: new <class>( array() ), then calls the function on the instance
        $object = new $profile['class'](array());
        self::assertTrue(is_callable(array($object, $profile['function'])));
    }
}
