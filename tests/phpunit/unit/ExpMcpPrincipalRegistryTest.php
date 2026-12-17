<?php

declare(strict_types=1);

use Mcp\Server\Capability\Registry;
use Mcp\Schema\Tool;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * The registry decorator: a tool outside the caller's set is neither listed
 * nor callable, and looks like a name that was never registered.
 */
final class ExpMcpPrincipalRegistryTest extends TestCase
{
    protected function setUp(): void
    {
        if (!ExpMcpTestSupport::stubIniAvailable()) {
            self::markTestSkipped('needs the eZINI stub of support/EzKernelStubs.php');
        }
        ExpMcpTestSupport::load();
        if (!class_exists(\Mcp\Server\Server::class)) {
            self::markTestSkipped('mcp/sdk is not loadable here');
        }
        require_once dirname(__DIR__, 3) . '/classes/expmcpprincipal.php';
        require_once dirname(__DIR__, 3) . '/classes/expmcpprincipalregistry.php';
    }

    protected function tearDown(): void
    {
        $this->setCurrent(null);
    }

    private function setCurrent(?expMcpPrincipal $p): void
    {
        $property = new ReflectionProperty(expMcpPrincipal::class, 'current');
        $property->setValue(null, $p);
    }

    /** @param string[] $names */
    private static function innerRegistry(array $names): Registry
    {
        $registry = new Registry(null, new Psr\Log\NullLogger());
        foreach ($names as $name) {
            $registry->registerTool(
                new Tool(name: $name, title: null, inputSchema: ['type' => 'object', 'properties' => new stdClass()], description: $name, annotations: null),
                static fn() => 'ok'
            );
        }

        return $registry;
    }

    private function decorated(Registry $inner, array $writeNames = [], ?array &$asked = null): expMcpPrincipalRegistry
    {
        $decider = expMcpPrincipal::profileDecider(ExpMcpTestSupport::ini());
        $asked   = [];

        return new expMcpPrincipalRegistry($inner, $writeNames, static function (string $name, bool $isWrite) use ($decider, &$asked): bool {
            $asked[] = $name;
            $p = expMcpPrincipal::current();

            return $p === null || $p->allowsTool($name, $isWrite, true, $decider);
        });
    }

    /** @return string[] names of the tools of a page, whether it is keyed or a list */
    private static function names(array $tools): array
    {
        return array_map(static fn(Tool $t): string => $t->name, array_values($tools));
    }

    private static function scoped(array $scopes): expMcpPrincipal
    {
        return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', 14, 'admin', 1, 'ab12cd34', $scopes, null);
    }

    public function testPublishesListChangesFollowsTheInnerRegistry(): void
    {
        foreach ([true, false] as $publishes) {
            $inner = $this->createStub(\Mcp\Server\Capability\RegistryInterface::class);
            $inner->method('publishesListChanges')->willReturn($publishes);
            $registry = new expMcpPrincipalRegistry($inner, [], static fn(): bool => true);

            self::assertSame($publishes, $registry->publishesListChanges());
        }
    }

    public function testToolOutsideTheSetGivesTheErrorOfAnUnregisteredName(): void
    {
        $inner = self::innerRegistry(['exp_system_info', 'exp_role_write']);
        $this->setCurrent(self::scoped(['core']));
        $decorated = $this->decorated($inner, ['exp_role_write']);

        $build = static fn(\Mcp\Server\Capability\RegistryInterface $registry) => \Mcp\Server\Server::builder()
            ->setServerInfo('t', '1')
            ->setRegistry($registry)
            ->build();
        $answers = ExpMcpTestSupport::exchange($build($decorated), [
            ExpMcpTestSupport::initialize(1, '2025-11-25'),
            ExpMcpTestSupport::call(2, 'exp_role_write'),
            ExpMcpTestSupport::call(3, 'exp_never_registered'),
        ]);

        self::assertArrayHasKey('error', $answers[2]);
        self::assertArrayHasKey('error', $answers[3]);
        self::assertSame($answers[3]['error']['code'], $answers[2]['error']['code']);
        self::assertSame(array_keys($answers[3]['error']), array_keys($answers[2]['error']));
        self::assertSame(
            str_replace('exp_never_registered', 'X', $answers[3]['error']['message']),
            str_replace('exp_role_write', 'X', $answers[2]['error']['message'])
        );
        self::assertSame($answers[3]['error']['data'] ?? null, $answers[2]['error']['data'] ?? null);
        self::assertFalse($decorated->hasTool('exp_role_write'));
        $this->expectException(\Mcp\Server\Exception\ToolNotFoundException::class);
        $decorated->getTool('exp_role_write');
    }

    public function testWorkflowWriteToolIsUnregisteredForATokenOutsideItsProfile(): void
    {
        $names = ['exp_workflow_instance', 'exp_workflow_instance_write'];
        $decorated = $this->decorated(self::innerRegistry($names), ['exp_workflow_instance_write']);

        $this->setCurrent(self::scoped(['core']));
        self::assertFalse($decorated->hasTool('exp_workflow_instance_write'));
        self::assertFalse($decorated->hasTool('exp_workflow_instance'));

        $this->setCurrent(self::scoped(['content']));
        self::assertTrue($decorated->hasTool('exp_workflow_instance_write'));
        self::assertTrue($decorated->hasTool('exp_workflow_instance'));
    }

    public function testListIsFilteredForAScopeAndCompleteForLegacy(): void
    {
        $names = ['exp_system_info', 'exp_ini_resolve', 'exp_role_write', 'exp_trash_write'];
        $inner = self::innerRegistry($names);
        $decorated = $this->decorated($inner, ['exp_role_write', 'exp_trash_write']);

        $this->setCurrent(self::scoped(['core']));
        $expected = array_values(array_filter($names, static fn($n) => (new expMcpToolSelection(ExpMcpTestSupport::ini(), 'core'))->decide($n)['active']));
        self::assertNotSame([], $expected);
        self::assertLessThan(count($names), count($expected));
        self::assertSame($expected, self::names($decorated->getTools()->references));
        self::assertSame($expected, self::names($decorated->getTools(10)->references));

        $this->setCurrent(new expMcpPrincipal(expMcpPrincipal::KIND_LEGACY, 'stdio'));
        self::assertSame($names, self::names($decorated->getTools()->references));
        $this->setCurrent(null);
        self::assertSame($names, self::names($decorated->getTools()->references));
        self::assertTrue($decorated->hasTool('exp_role_write'));
    }

    public function testPagingOverTheFilteredListReturnsEachAllowedToolOnce(): void
    {
        $names = [];
        for ($i = 0; $i < 37; $i++) {
            $names[] = ($i % 3 === 0 ? 'exp_blocked_' : 'exp_ok_') . $i;
        }
        $inner     = self::innerRegistry($names);
        $decorated = new expMcpPrincipalRegistry($inner, [], static fn(string $n, bool $w): bool => str_starts_with($n, 'exp_ok_'));
        $allowed   = array_values(array_filter($names, static fn($n) => str_starts_with($n, 'exp_ok_')));

        $seen   = [];
        $cursor = null;
        $pages  = 0;
        do {
            $page   = $decorated->getTools(10, $cursor);
            $seen   = array_merge($seen, self::names($page->references));
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < 10);

        self::assertSame($allowed, $seen);
        self::assertSame(3, $pages);
    }

    public function testCursorHasTheFormatOfTheSdkRegistry(): void
    {
        $names     = [];
        for ($i = 0; $i < 25; $i++) {
            $names[] = 'exp_ok_' . $i;
        }
        $inner     = self::innerRegistry($names);
        $decorated = new expMcpPrincipalRegistry($inner, [], static fn(string $n, bool $w): bool => true);

        $own = $decorated->getTools(10);
        self::assertSame($inner->getTools(10)->nextCursor, $own->nextCursor);
        self::assertSame($inner->getTools(10, $own->nextCursor)->nextCursor, $decorated->getTools(10, $own->nextCursor)->nextCursor);
        self::assertSame(self::names($inner->getTools(10, $own->nextCursor)->references), self::names($decorated->getTools(10, $own->nextCursor)->references));
        $this->expectException(\Mcp\Server\Exception\InvalidCursorException::class);
        $decorated->getTools(10, 'not-a-cursor');
    }

    public function testTheWriteFlagIsPassedForWriteToolsOnly(): void
    {
        $inner = self::innerRegistry(['exp_system_info', 'exp_role_write']);
        $flags = [];
        $decorated = new expMcpPrincipalRegistry($inner, ['exp_role_write'], static function (string $n, bool $w) use (&$flags): bool {
            $flags[$n] = $w;

            return true;
        });
        $decorated->getTools();
        $decorated->getTool('exp_role_write');
        self::assertSame(['exp_system_info' => false, 'exp_role_write' => true], $flags);
    }

    public function testScopeAllIsBoundedByTheRegistry(): void
    {
        $inner = self::innerRegistry(['exp_system_info', 'exp_ini_resolve']);
        $this->setCurrent(self::scoped(['all']));
        $decorated = $this->decorated($inner, [], $asked);

        self::assertSame(['exp_system_info', 'exp_ini_resolve'], self::names($decorated->getTools()->references));
        self::assertSame(['exp_system_info', 'exp_ini_resolve'], $asked, 'only registered tools are asked');
        self::assertFalse($decorated->hasTool('exp_not_registered'));
        self::assertNotContains('exp_not_registered', $asked, 'hasTool asks the registry first');
    }

    public function testSharedTokenCallingAWriteToolGetsUnknownToolAndOneRefusal(): void
    {
        $inner  = self::innerRegistry(['exp_system_info', 'exp_content_write']);
        $hidden = [];
        $registry = new expMcpPrincipalRegistry($inner, ['exp_content_write'], static function (string $name, bool $isWrite): bool {
            return !$isWrite;
        }, static function (string $name) use (&$hidden): void {
            $hidden[] = $name;
        });
        $this->setCurrent(new expMcpPrincipal(expMcpPrincipal::KIND_SHARED, 'http'));

        $registry->getTool('exp_system_info');
        self::assertSame([], $hidden, 'a read tool is not reported');
        self::assertFalse($registry->hasTool('exp_content_write'));
        self::assertSame([], $hidden, 'asking is not calling');

        try {
            $registry->getTool('exp_content_write');
            self::fail('the hidden write tool was returned');
        } catch (\Mcp\Server\Exception\ToolNotFoundException $e) {
        }
        self::assertSame(['exp_content_write'], $hidden);
    }
}
