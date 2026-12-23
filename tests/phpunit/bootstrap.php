<?php
/**
 * PHPUnit bootstrap for expmcp.
 *
 *   vendor/bin/phpunit --no-coverage \
 *       --bootstrap extension/expmcp/tests/phpunit/bootstrap.php \
 *       extension/expmcp/tests/phpunit/unit/
 *
 * Without kernel and without MCP library: the tool classes are included, and
 * what they would read from the installation is provided by the stubs in
 * support/. The server factory is not loaded but read as source
 * (ExpMcpRedactionCoverageTest); the tests that build it load it through
 * ExpMcpTestSupport::load() when mcp/sdk is installed.
 *
 * The protocol against a running installation is still checked by
 * tests/probe_stdio.php with tests/acceptance-cases.json.
 */

declare(strict_types=1);

foreach (glob(__DIR__ . '/support/*.php') ?: [] as $support) {
    require_once $support;
}

$ezmcp = dirname(__DIR__, 2);

require_once $ezmcp . '/classes/expmcpbootstrap.php';
require_once $ezmcp . '/classes/expmcpsecurity.php';
require_once $ezmcp . '/classes/expmcpredactor.php';
require_once $ezmcp . '/classes/expmcplogger.php';
require_once $ezmcp . '/classes/expmcpschema.php';
require_once $ezmcp . '/classes/expmcpauthexception.php';
require_once $ezmcp . '/classes/expmcpprincipal.php';
require_once $ezmcp . '/classes/expmcppolicy.php';
require_once $ezmcp . '/classes/expmcptokenservice.php';
require_once $ezmcp . '/classes/expmcpauditunavailableexception.php';
require_once $ezmcp . '/classes/expmcpauditstore.php';
require_once $ezmcp . '/classes/expmcprequestguard.php';
require_once $ezmcp . '/classes/tools/expmcptoolbase.php';

foreach (glob($ezmcp . '/classes/tools/*.php') ?: [] as $tool) {
    require_once $tool;
}

// The dataset engine (classes/dataset/**), kernel-free in its class
// declarations. Files are found by a scan, so a class added later is picked
// up without touching this file. An autoloader built from the same scan
// resolves parents and interfaces whatever the order; the files are then
// loaded eagerly in a fixed order -- files declaring interfaces first, then
// abstract classes, then the rest, each group sorted by path -- so the
// tests see the same set of declared classes on every machine. A file whose
// parent or interface is neither in the dataset tree nor already declared
// (a kernel class without a stub) is left to the autoloader.
(static function (string $datasetDir): void {
    if (!is_dir($datasetDir)) {
        return;
    }

    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($datasetDir, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
    sort($files, SORT_STRING);

    $declared = [];   // class name (lower case) => file
    $rank     = [];   // file => 0 interface, 1 abstract, 2 other
    $needs    = [];   // file => parent and interface names it refers to
    foreach ($files as $file) {
        $source = (string) file_get_contents($file);
        $rank[$file]  = 2;
        $needs[$file] = [];
        if (preg_match_all('/^\s*(?:final\s+|abstract\s+|readonly\s+)*(class|interface|trait)\s+(\w+)([^{]*)/mi', $source, $m, PREG_SET_ORDER)) {
            foreach ($m as [$all, $kind, $name, $tail]) {
                $declared[strtolower($name)] = $file;
                if (strtolower($kind) === 'interface') {
                    $rank[$file] = 0;
                } elseif ($rank[$file] > 1 && preg_match('/\babstract\s+class\b/i', $all)) {
                    $rank[$file] = 1;
                }
                if (preg_match_all('/\b(?:extends|implements)\s+([\w\s,\\\\]+)/i', $tail, $refs)) {
                    foreach ($refs[1] as $list) {
                        foreach (preg_split('/\s*,\s*/', trim($list)) as $ref) {
                            $needs[$file][] = ltrim($ref, '\\');
                        }
                    }
                }
            }
        }
    }

    spl_autoload_register(static function (string $class) use ($declared): void {
        $file = $declared[strtolower($class)] ?? null;
        if ($file !== null) {
            require_once $file;
        }
    });

    usort($files, static fn (string $a, string $b): int => [$rank[$a], $a] <=> [$rank[$b], $b]);
    foreach ($files as $file) {
        foreach ($needs[$file] as $ref) {
            if (!isset($declared[strtolower($ref)]) && !class_exists($ref, false) && !interface_exists($ref, false)) {
                continue 2;
            }
        }
        require_once $file;
    }
})($ezmcp . '/classes/dataset');
