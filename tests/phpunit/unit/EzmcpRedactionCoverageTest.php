<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Kein Werkzeug gibt an der Schwärzung vorbei aus (#756).
 *
 * Die Schwärzung sitzt in `ezmcpToolBase::guard()`. Das hält nur, solange
 *   1. jeder registrierte Handler nichts anderes tut, als eine `run*`-Methode
 *      eines Werkzeugs aufzurufen und deren Ergebnis zurückzugeben, und
 *   2. jede öffentliche Methode eines Werkzeugs mit `return $this->guard(`
 *      beginnt.
 * Beides prüft dieser Test am Quelltext. Wer ein Werkzeug anders registriert
 * oder eine Methode ohne `guard()` schreibt, bekommt ihn rot — statt eines
 * Werkzeugs, das Geheimnisse ungeschwärzt ausgibt und dabei funktioniert.
 *
 * Dazu 3.: `guard()` schwärzt wirklich (nicht nur, dass es aufgerufen wird).
 */
final class EzmcpRedactionCoverageTest extends TestCase
{
    private static function ezmcpDir(): string
    {
        return dirname(__DIR__, 3);
    }

    /** Quelltext ohne Kommentare, damit ein auskommentiertes guard() nicht zählt. */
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
            if ($ref->isSubclassOf('ezmcpToolBase') && !$ref->isAnonymous()
                && str_starts_with((string) $ref->getFileName(), self::ezmcpDir() . '/classes/tools/')) {
                $classes[$class] = $ref;
            }
        }

        return $classes;
    }

    public function testEveryToolFileIsLoaded(): void
    {
        $loaded = array_map(static fn (ReflectionClass $r) => $r->getFileName(), self::toolClasses());

        foreach (glob(self::ezmcpDir() . '/classes/tools/*.php') ?: [] as $file) {
            if (basename($file) === 'ezmcptoolbase.php') {
                continue;
            }
            self::assertContains(realpath($file), array_map('realpath', $loaded), basename($file) . ' declares no ezmcpToolBase subclass');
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

                // Der erste return des Rumpfs muss guard() sein; was davor
                // steht, darf rechnen, aber nichts zurückgeben.
                self::assertMatchesRegularExpression(
                    '/^(?:(?!\breturn\b).)*\breturn\s+\$this->guard\s*\(/s',
                    $body,
                    "{$class}::{$method->getName()} returns without \$this->guard() — its output would bypass ezmcpRedactor"
                );
                $checked++;
            }
        }

        self::assertGreaterThanOrEqual(18, $checked, 'fewer run methods than registered tools — did the scan break?');
    }

    public function testEveryRegisteredHandlerOnlyCallsARunMethod(): void
    {
        $source = self::code((string) file_get_contents(self::ezmcpDir() . '/classes/ezmcpserverfactory.php'));

        // Variable → Klasse, aus "$x = new ezmcpFooTool(".
        preg_match_all('/\$(\w+)\s*=\s*new\s+(ezmcp\w+Tool)\s*\(/', $source, $assignments, PREG_SET_ORDER);
        $classOf = [];
        foreach ($assignments as [, $var, $class]) {
            $classOf[$var] = $class;
        }

        $chunks = preg_split('/->withTool\s*\(/', $source) ?: [];
        array_shift($chunks);

        $names = [];
        foreach ($chunks as $chunk) {
            $handler = substr($chunk, 0, (int) strpos($chunk, 'name:'));
            self::assertMatchesRegularExpression(
                '/^\s*static\s+function\s*\([^{]*\)\s*use\s*\(\s*\$(\w+)\s*\)\s*\{\s*return\s+\$\1->(run\w*)\s*\([^;]*\)\s*;\s*\}\s*,\s*$/s',
                $handler,
                "a registered handler does more than return a tool's run method:\n{$handler}"
            );
            preg_match('/use\s*\(\s*\$(\w+)\s*\).*?->(run\w*)\s*\(/s', $handler, $m);
            [, $var, $method] = $m;

            self::assertArrayHasKey($var, $classOf, "\${$var} is not a tool created in the factory");
            self::assertTrue(is_subclass_of($classOf[$var], 'ezmcpToolBase'), "{$classOf[$var]} does not extend ezmcpToolBase");
            self::assertTrue(method_exists($classOf[$var], $method), "{$classOf[$var]}::{$method} does not exist");

            preg_match("/name:\s*'([^']+)'/", $chunk, $n);
            $names[] = $n[1] ?? '?';
        }

        $contract = json_decode((string) file_get_contents(self::ezmcpDir() . '/tests/acceptance-cases.json'), true);
        $expected = array_keys($contract['tools']);
        sort($expected);
        sort($names);
        self::assertSame($expected, $names, 'registered tools differ from the tool contract');
    }

    public function testEveryClassIsLoadedByTheServerAndTheAutoloadMap(): void
    {
        $server   = (string) file_get_contents(self::ezmcpDir() . '/bin/php/ezmcp_server.php');
        $autoload = (string) file_get_contents(self::ezmcpDir() . '/autoloads/ezmcp_autoloads.php');

        foreach (array_merge(glob(self::ezmcpDir() . '/classes/*.php') ?: [], glob(self::ezmcpDir() . '/classes/tools/*.php') ?: []) as $file) {
            $relative = substr($file, strlen(self::ezmcpDir()) + 1);
            self::assertStringContainsString("'{$relative}'", $server, "{$relative} is not required by bin/php/ezmcp_server.php");
            self::assertStringContainsString("extension/ezmcp/{$relative}'", $autoload, "{$relative} is missing from autoloads/ezmcp_autoloads.php");
        }
    }

    public function testGuardRedactsWhatTheToolReturns(): void
    {
        $ini  = new eZINI('ezmcp.ini', ['Security' => ['AllowedSiteAccesses' => ['sa']]]);
        $tool = new class (new ezmcpSecurity($ini, false), new Psr\Log\NullLogger(), 'sa', $ini) extends ezmcpToolBase {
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
