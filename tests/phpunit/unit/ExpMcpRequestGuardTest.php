<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * A refused token sign-in on the web endpoint is counted against the budget of
 * an optional request guard in front of the site. Without a guard nothing happens.
 *
 *  RG-01 - one refused token consumes the budget once
 *  RG-02 - no guard, no effect
 *  RG-03 - stdio has no client address and is not counted
 *  RG-04 - a failing guard never breaks the sign-in answer
 *  RG-05 - the endpoint registers the listener
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
final class ExpMcpRequestGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        // Skipped without a kernel: the class is not loadable then.
        if (class_exists('expMcpRequestGuard')) {
            expMcpRequestGuard::setShieldResolver(null);
        }
    }

    private static function fake(?Throwable $throws = null): object
    {
        return new class($throws) {
            /** @var list<string> */
            public array $consumed = [];

            public function __construct(private readonly ?Throwable $throws)
            {
            }

            public function consume(string $budget): void
            {
                if ($this->throws !== null) {
                    throw $this->throws;
                }
                $this->consumed[] = $budget;
            }
        };
    }

    /** RG-01 */
    public function testConsumesTheBudgetOnceForARefusedToken(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $fake = self::fake();
        expMcpRequestGuard::setShieldResolver(static fn () => $fake);

        expMcpRequestGuard::failedSignIn('unknown', 'abcd1234', 'http');

        self::assertSame(['mcp-auth'], $fake->consumed);
        self::assertSame('mcp-auth', expMcpRequestGuard::BUDGET);
    }

    /** RG-02 */
    public function testDoesNothingWithoutAGuard(): void
    {
        ExpMcpInstallation::requireKernel($this);
        expMcpRequestGuard::setShieldResolver(static fn () => null);

        expMcpRequestGuard::failedSignIn('unknown', 'abcd1234', 'http');

        $this->addToAssertionCount(1);
    }

    /** RG-03 */
    public function testDoesNothingForStdio(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $fake = self::fake();
        expMcpRequestGuard::setShieldResolver(static fn () => $fake);

        expMcpRequestGuard::failedSignIn('unknown', 'abcd1234', 'stdio');

        self::assertSame([], $fake->consumed);
    }

    /** RG-04 */
    public function testAGuardThatThrowsDoesNotBreakTheSignIn(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $fake = self::fake(new RuntimeException('store unavailable'));
        expMcpRequestGuard::setShieldResolver(static fn () => $fake);

        expMcpRequestGuard::failedSignIn('unknown', 'abcd1234', 'http');

        $this->addToAssertionCount(1);
    }

    /** RG-05 */
    public function testTheEndpointRegistersTheListener(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/modules/mcp/endpoint.php');

        self::assertStringContainsString('expMcpRequestGuard::failedSignIn', $source);
    }
}
