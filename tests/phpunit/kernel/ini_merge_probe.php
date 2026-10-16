<?php
/**
 * Reads INI files with the real eZINI class and prints the merged values as
 * JSON. Started by ExpMcpIniResolveKernelTest in a process of its own: the
 * unit suite stubs eZINI, so the kernel class cannot be loaded next to it.
 *
 *   php ini_merge_probe.php <installation root> <file> [<file> ...]
 *
 * The files are read in the order given, as eZINI::parse() reads its input
 * files: no cache, no text codec, no override directories of its own.
 */

declare(strict_types=1);

if ($argc < 3) {
    fwrite(STDERR, "usage: php ini_merge_probe.php <installation root> <file> [<file> ...]\n");
    exit(2);
}

$root = rtrim($argv[1], '/');
if (!is_file($root . '/lib/ezutils/classes/ezini.php')) {
    fwrite(STDERR, "no kernel under {$root}\n");
    exit(2);
}

// Notices of the kernel (an unreadable file, an include loop) must not mix
// into the JSON on stdout.
ini_set('display_errors', 'stderr');
// The kernel may write its log under the working directory: the test's own
// temporary directory, which it removes afterwards.
chdir(dirname($argv[2]));
require $root . '/autoload.php';

$ini = new eZINI('probe.ini', false, false, false, false, false, false, false);
$ini->parse(array_slice($argv, 2), $argv[2], true, false);

echo json_encode($ini->groups(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
