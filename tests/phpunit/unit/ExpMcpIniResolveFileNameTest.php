<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * `exp_ini_resolve` takes a bare INI file name. The kernel joins it to
 * settings/ and every extension's settings/ directory, so a name with a path
 * in it would read any INI-shaped file the PHP process can open
 * ("../.git/config", "../../../etc/...").
 */
final class ExpMcpIniResolveFileNameTest extends TestCase
{
    private const SA = 'testsa';

    protected function setUp(): void
    {
        eZINI::reset();
    }

    protected function tearDown(): void
    {
        eZINI::reset();
    }

    /** @return iterable<string, array{string}> */
    public static function refusedNames(): iterable
    {
        yield 'parent directory' => ['../.git/config'];
        yield 'deep traversal'   => ['../../../../etc/php.ini'];
        yield 'sub directory'    => ['override/site.ini'];
        yield 'backslash'        => ['..\\site.ini'];
        yield 'absolute'         => ['/etc/php.ini'];
        yield 'nul byte'         => ["site.ini\0.png"];
        yield 'not an ini'       => ['.env'];
        yield 'dots only'        => ['...ini'];
        yield 'empty'            => [''];
    }

    #[DataProvider('refusedNames')]
    public function testANameWithAPathIsRefusedBeforeAnythingIsRead(string $name): void
    {
        // What the file would yield if it were read: a refused name must not get this far.
        eZINI::$fixtures[$name] = [
            'values'     => ['core' => ['bare' => 'false']],
            'placements' => ['core' => ['bare' => ['/outside/settings']]],
            'files'      => ['/outside/settings'],
        ];

        $out = $this->tool()->run($name);

        $this->assertStringContainsString('is not an INI file name', $out['error'] ?? '');
        $this->assertArrayNotHasKey('searched', $out);
        $this->assertArrayNotHasKey('blocks', $out);
        $this->assertSame(0, eZINI::$inputFileCalls);
    }

    public function testThePatternIsInTheInputSchema(): void
    {
        $this->assertSame(
            '^[A-Za-z0-9_-][A-Za-z0-9_.-]*\.ini$',
            expMcpIniResolveTool::inputSchema()['properties']['file']['pattern'] ?? null
        );
    }

    private function tool(): expMcpIniResolveTool
    {
        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);

        return new expMcpIniResolveTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);
    }
}
