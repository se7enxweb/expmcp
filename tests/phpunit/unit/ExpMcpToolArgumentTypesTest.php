<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * mcp/sdk 0.10 hands a tool parameter a \stdClass wherever the parameter has
 * no type or is typed mixed, object or \stdClass; an array parameter always
 * receives arrays. The tools read their arguments as arrays, so every
 * registered closure must declare a type that keeps it that way.
 */
final class ExpMcpToolArgumentTypesTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists('expMcpServerFactory', false)) {
            self::markTestSkipped('mcp/sdk is not loadable here');
        }
    }

    public function testEveryToolClosureParameterIsTyped(): void
    {
        $ini      = ExpMcpTestSupport::ini(['Security' => ['AllowedSiteAccesses' => ['sa'], 'AllowWrite' => 'true', 'WriteUserLogin' => 'w']]);
        $security = new expMcpSecurity($ini, true, 'stdio');
        $factory  = new expMcpServerFactory($ini, new Psr\Log\NullLogger(), $security, 'sa', 'all');
        $factory->build();

        $closures = 0;
        foreach (array_keys($factory->registry()->getTools()->references) as $name) {
            $handler = $factory->registry()->getTool($name)->handler;
            if (!$handler instanceof Closure) {
                continue;
            }
            $closures++;
            foreach ((new ReflectionFunction($handler))->getParameters() as $parameter) {
                $type = $parameter->getType();
                self::assertNotNull($type, "{$name}: parameter \${$parameter->getName()} has no type");
                $members = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
                foreach ($members as $member) {
                    self::assertTrue($member instanceof ReflectionNamedType, "{$name}: \${$parameter->getName()} has a complex type");
                    self::assertNotContains(
                        strtolower($member->getName()),
                        ['mixed', 'object', 'stdclass'],
                        "{$name}: \${$parameter->getName()} would receive a \\stdClass"
                    );
                }
            }
        }
        self::assertGreaterThan(30, $closures, 'the guard saw the registered closures');
    }

    public function testServiceHandlerPassesArrays(): void
    {
        ExpMcpTestSupport::load();
        if (!class_exists('expMcpServiceToolHandler', false)) {
            self::markTestSkipped('expMcpServiceToolHandler is not loadable here');
        }
        $received = null;
        $handler  = new expMcpServiceToolHandler(
            static function (array $values) use (&$received) {
                $received = $values;

                return 'ok';
            },
            ['a']
        );
        $gateway = (new ReflectionClass(Mcp\Server\ClientGateway::class))->newInstanceWithoutConstructor();

        $handler->execute(['a' => (object)['b' => (object)['c' => 1]]], $gateway);

        self::assertSame([['b' => ['c' => 1]]], $received);
    }
}
