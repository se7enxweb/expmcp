<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Several tests of this suite skip themselves when the MCP SDK or a PSR-17
 * implementation cannot be loaded. A broken vendor/ would turn all of them
 * into silent skips; this test turns that case into a failure.
 */
final class ExpMcpSdkPresenceTest extends TestCase
{
    public function testTheSdkServerIsInstalled(): void
    {
        self::assertTrue(class_exists(\Mcp\Server\Server::class), 'mcp/sdk is missing from vendor/: composer install');
        self::assertTrue(class_exists(\Mcp\Server\Transport\StreamableHttpTransport::class));
    }

    public function testAPsr17FactoryIsInstalled(): void
    {
        self::assertTrue(class_exists(\GuzzleHttp\Psr7\HttpFactory::class), 'guzzlehttp/psr7 is missing from vendor/');
        $factory = new \GuzzleHttp\Psr7\HttpFactory();
        self::assertInstanceOf(\Psr\Http\Message\ResponseFactoryInterface::class, $factory);
        self::assertInstanceOf(\Psr\Http\Message\StreamFactoryInterface::class, $factory);
        self::assertInstanceOf(\Psr\Http\Message\ServerRequestFactoryInterface::class, $factory);
    }

    public function testTheExtensionClassesThatNeedTheSdkLoad(): void
    {
        ExpMcpTestSupport::load();

        foreach (['expMcpServerFactory', 'expMcpHttpTransport', 'expMcpHttpGate', 'expMcpPresenter'] as $class) {
            self::assertTrue(class_exists($class, false), "{$class} was not loaded");
        }
    }

    public function testTheKernelStubsTheSuiteSkipsWithoutAreLoaded(): void
    {
        self::assertTrue(ExpMcpTestSupport::stubIniAvailable(), 'support/EzKernelStubs.php was not loaded');
    }
}
