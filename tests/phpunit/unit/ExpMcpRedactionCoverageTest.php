<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * No tool returns output past the redaction.
 *
 * Redaction sits in `expMcpToolBase::guard()`. That only holds as long as
 *   1. every registered handler does nothing but call a tool's `run*` method
 *      and return its result, and
 *   2. every public method of a tool starts with `return $this->guard(`.
 * This test checks both on the source code. Whoever registers a tool
 * differently or writes a method without `guard()` gets a failing test —
 * instead of a tool that works and returns secrets unredacted.
 *
 * Plus 3.: `guard()` really redacts (not merely that it is called).
 */
final class ExpMcpRedactionCoverageTest extends TestCase
{
    private static function expMcpDir(): string
    {
        return dirname(__DIR__, 3);
    }

    /** Source without comments, so that a commented-out guard() does not count. */
    private static function code(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /** @return array<string, ReflectionClass> */
    private static function toolClasses(): array
    {
        $classes = [];
        foreach (get_declared_classes() as $class) {
            $ref = new ReflectionClass($class);
            if ($ref->isSubclassOf('expMcpToolBase') && !$ref->isAnonymous()
                && str_starts_with((string) $ref->getFileName(), self::expMcpDir() . '/classes/tools/')) {
                $classes[$class] = $ref;
            }
        }

        return $classes;
    }

    public function testEveryToolFileIsLoaded(): void
    {
        $loaded = array_map(static fn (ReflectionClass $r) => $r->getFileName(), self::toolClasses());

        foreach (glob(self::expMcpDir() . '/classes/tools/*.php') ?: [] as $file) {
            if (basename($file) === 'expmcptoolbase.php') {
                continue;
            }
            self::assertContains(realpath($file), array_map('realpath', $loaded), basename($file) . ' declares no expMcpToolBase subclass');
        }
    }

    public function testEveryPublicToolMethodReturnsThroughGuard(): void
    {
        $checked = 0;

        foreach (self::toolClasses() as $class => $ref) {
            foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->isStatic() || $method->isConstructor() || $method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }

                $lines = file((string) $method->getFileName());
                $body  = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));
                $body  = self::code('<?php ' . $body);

                // A setter that returns nothing hands nothing to the client.
                if (!preg_match('/\breturn\b/', $body) && (string) $method->getReturnType() !== 'mixed') {
                    continue;
                }

                // The first return of the body must be guard(); what comes
                // before may compute, but must not return anything.
                self::assertMatchesRegularExpression(
                    '/^(?:(?!\breturn\b).)*\breturn\s+\$this->guard\s*\(/s',
                    $body,
                    "{$class}::{$method->getName()} returns without \$this->guard() — its output would bypass expMcpRedactor"
                );
                $checked++;
            }
        }

        self::assertGreaterThanOrEqual(18, $checked, 'fewer run methods than registered tools — did the scan break?');
    }

    public function testEveryRegisteredHandlerOnlyCallsARunMethod(): void
    {
        $source = self::code((string) file_get_contents(self::expMcpDir() . '/classes/expmcpserverfactory.php'));

        // Variable → class, from "$x = new expMcpFooTool(".
        preg_match_all('/\$(\w+)\s*=\s*new\s+(expMcp\w+Tool)\s*\(/', $source, $assignments, PREG_SET_ORDER);
        $classOf = [];
        foreach ($assignments as [, $var, $class]) {
            $classOf[$var] = $class;
        }

        // Tools are registered through addTool(), which calls addTool() of
        // the builder once for the name and, with [Compatibility]
        // LegacyToolNames, once more for the old ez_* name. Both pass
        // $make(...) with the identity function or with deprecatedAnswer(),
        // which puts the unchanged result first and appends a fixed note.
        $addTool = substr($source, (int) strpos($source, 'private function addTool('));
        $addTool = substr($addTool, 0, (int) strpos($addTool, 'private static function deprecatedAnswer('));
        self::assertSame(2, preg_match_all('/\$builder->addTool\s*\(\s*\$make\s*\(/', $addTool), 'addTool() registers something other than $make(...)');
        self::assertSame(2, preg_match_all('/\$builder->addTool\s*\(/', $source), 'the builder\'s addTool() is called outside addTool()');
        // The generated service tools are registered with Builder::add() and
        // an expMcpServiceToolHandler around $call, whose handler may only
        // pass the arguments to invokeRead() or invokeWrite(), both of which
        // return through guard().
        self::assertSame(1, preg_match_all('/->add\s*\(/', $source), 'add() is called outside the service registration');
        self::assertSame(1, preg_match_all('/->add\s*\(\s*\$toolDefinition\s*,\s*new\s+expMcpServiceToolHandler\s*\(\s*\$call\s*,/', $source), 'the service tools are registered with something other than expMcpServiceToolHandler( $call, ... )');
        self::assertMatchesRegularExpression(
            '/\$call\s*=\s*\$definition\[\'write\'\]\s*\?\s*static\s+function\s*\(\s*array\s+\$values\s*\)\s*use\s*\(\s*\$tool\s*,\s*\$definition\s*\)\s*\{\s*return\s+\$tool->invokeWrite\s*\(\s*\$definition\s*,\s*\$values\s*\)\s*;\s*\}\s*:\s*static\s+function\s*\(\s*array\s+\$values\s*\)\s*use\s*\(\s*\$tool\s*,\s*\$definition\s*\)\s*\{\s*return\s+\$tool->invokeRead\s*\(\s*\$definition\s*,\s*\$values\s*\)\s*;\s*\}\s*;/s',
            $source,
            'the service tool handler does more than call invokeRead()/invokeWrite()'
        );

        $chunks = preg_split('/\$this->addTool\s*\(/', $source) ?: [];
        array_shift($chunks);

        $names = [];
        foreach ($chunks as $chunk) {
            $handler = substr($chunk, 0, (int) strpos($chunk, 'name:'));
            self::assertMatchesRegularExpression(
                '/^\s*\$builder\s*,\s*static\s+fn\s*\(\s*Closure\s+\$answer\s*\)\s*=>\s*static\s+function\s*\([^{]*\)\s*use\s*\(\s*\$(\w+)\s*,\s*\$answer\s*\)\s*\{\s*return\s+\$answer\s*\(\s*\$\1->(run\w*)\s*\([^;]*\)\s*\)\s*;\s*\}\s*,\s*$/s',
                $handler,
                "a registered handler does more than return a tool's run method:\n{$handler}"
            );
            preg_match('/use\s*\(\s*\$(\w+)\s*,\s*\$answer\s*\).*?->(run\w*)\s*\(/s', $handler, $m);
            [, $var, $method] = $m;

            self::assertArrayHasKey($var, $classOf, "\${$var} is not a tool created in the factory");
            self::assertTrue(is_subclass_of($classOf[$var], 'expMcpToolBase'), "{$classOf[$var]} does not extend expMcpToolBase");
            self::assertTrue(method_exists($classOf[$var], $method), "{$classOf[$var]}::{$method} does not exist");

            preg_match("/name:\s*'([^']+)'/", $chunk, $n);
            $names[] = $n[1] ?? '?';
        }

        $contract = json_decode((string) file_get_contents(self::expMcpDir() . '/tests/acceptance-cases.json'), true);
        $expected = array_keys($contract['tools']);
        sort($expected);
        sort($names);
        self::assertSame($expected, $names, 'registered tools differ from the tool contract');
    }

    public function testEveryClassIsLoadedByTheServerAndTheAutoloadMap(): void
    {
        $server   = (string) file_get_contents(self::expMcpDir() . '/bin/php/server.php');
        $autoload = (string) file_get_contents(self::expMcpDir() . '/autoloads/expmcp_autoloads.php');

        // Not needed by the server process: the in-process bridge runs inside
        // a web request, and the audit branch is loaded by expAudit through
        // the autoload map, by the name audit.ini gives it. The web endpoint and
        // its database session store, and the request guard report run only in the view mcp/endpoint.
        $notInServer = ['classes/expmcpbridge.php', 'classes/expmcpauditbranch.php',
                        'classes/expmcpendpoint.php', 'classes/expmcpsessionstore.php',
                        'classes/expmcprequestguard.php'];
        $toolsGlob   = str_contains($server, "glob( \$rootDir . '/extension/expmcp/classes/tools/expmcp*tool.php' )");

        foreach (array_merge(glob(self::expMcpDir() . '/classes/*.php') ?: [], glob(self::expMcpDir() . '/classes/tools/*.php') ?: []) as $file) {
            $relative = substr($file, strlen(self::expMcpDir()) + 1);
            $byGlob   = $toolsGlob && preg_match('#^classes/tools/expmcp\w*tool\.php$#', $relative);
            if (!in_array($relative, $notInServer, true) && !$byGlob) {
                self::assertTrue(
                    str_contains($server, "'{$relative}'") || str_contains($server, "'/extension/expmcp/{$relative}'"),
                    "{$relative} is not required by bin/php/server.php"
                );
            }
            self::assertStringContainsString("extension/expmcp/{$relative}'", $autoload, "{$relative} is missing from autoloads/expmcp_autoloads.php");
        }
    }

    public function testGuardRedactsWhatTheToolReturns(): void
    {
        $ini  = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $tool = new class (new expMcpSecurity($ini, false), new Psr\Log\NullLogger(), 'sa', $ini) extends expMcpToolBase {
            public function run(): mixed
            {
                return $this->guard(static fn () => [
                    'ApiKey' => 'Q7mW2xK9pL4vN8rT3zA1',
                    'line'   => 'GET https://u:H6jW1eY5uI0oZq8@host/x',
                ]);
            }
        };

        $json = (string) json_encode($tool->run());

        self::assertStringNotContainsString('Q7mW2x', $json);
        self::assertStringNotContainsString('H6jW1e', $json);
    }
}
