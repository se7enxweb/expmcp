<?php
/**
 * PHPUnit-Bootstrap für ezmcp (#756).
 *
 *   vendor/bin/phpunit --no-coverage \
 *       --bootstrap extension/ezmcp/tests/phpunit/bootstrap.php \
 *       extension/ezmcp/tests/phpunit/unit/
 *
 * Ohne Kernel und ohne MCP-Bibliothek: die Werkzeugklassen werden eingebunden,
 * was sie aus der Installation lesen würden, stellen die Attrappen in
 * support/ nach. Die Server-Fabrik wird nicht geladen, sondern gelesen
 * (EzmcpRedactionCoverageTest) — sie braucht php-mcp/server.
 *
 * Das Protokoll gegen eine laufende Installation prüft weiterhin
 * tests/probe_stdio.php mit tests/acceptance-cases.json.
 */

declare(strict_types=1);

foreach (glob(__DIR__ . '/support/*.php') ?: [] as $support) {
    require_once $support;
}

$ezmcp = dirname(__DIR__, 2);

require_once $ezmcp . '/classes/ezmcpbootstrap.php';
require_once $ezmcp . '/classes/ezmcpsecurity.php';
require_once $ezmcp . '/classes/ezmcpredactor.php';
require_once $ezmcp . '/classes/ezmcplogger.php';
require_once $ezmcp . '/classes/tools/ezmcptoolbase.php';

foreach (glob($ezmcp . '/classes/tools/*.php') ?: [] as $tool) {
    require_once $tool;
}
