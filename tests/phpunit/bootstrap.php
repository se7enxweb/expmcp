<?php
/**
 * PHPUnit-Bootstrap für expmcp (#756).
 *
 *   vendor/bin/phpunit --no-coverage \
 *       --bootstrap extension/expmcp/tests/phpunit/bootstrap.php \
 *       extension/expmcp/tests/phpunit/unit/
 *
 * Ohne Kernel und ohne MCP-Bibliothek: die Werkzeugklassen werden eingebunden,
 * was sie aus der Installation lesen würden, stellen die Attrappen in
 * support/ nach. Die Server-Fabrik wird nicht geladen, sondern gelesen
 * (ExpMcpRedactionCoverageTest); the tests that build it load it through
 * ExpMcpTestSupport::load() when mcp/sdk is installed.
 *
 * Das Protokoll gegen eine laufende Installation prüft weiterhin
 * tests/probe_stdio.php mit tests/acceptance-cases.json.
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
require_once $ezmcp . '/classes/tools/expmcptoolbase.php';

foreach (glob($ezmcp . '/classes/tools/*.php') ?: [] as $tool) {
    require_once $tool;
}
