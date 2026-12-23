<?php
/**
 * No PHP file of the extension, its tests included, runs code from a string. The
 * package registries block a release on the API rule against eval, so a test that
 * needs a stand-in class requires one from tests/phpunit/stubs instead, or writes
 * the class to a temporary file and requires that.
 *
 * The pattern is the registries' own ([StandardsRules] Rules[eval] of
 * exp_package_registry); comments are left out, as the registries read code only.
 *
 * @copyright Copyright (C) 1998 - 2026 7x & Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tests
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ExpMcpNoEvalTest extends TestCase
{
    public function testNoPhpFileCallsEval(): void
    {
        $root  = dirname(__DIR__, 3);
        $found = [];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = substr((string)$file, strlen($root) + 1);
            if (!str_ends_with($path, '.php') || preg_match('{^(vendor|var|\.git)/}', $path)) {
                continue;
            }
            $code = '';
            foreach (token_get_all((string)file_get_contents((string)$file)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true)) {
                    continue;
                }
                $code .= is_array($token) ? $token[1] : $token;
            }
            if (preg_match('/(?<![\w>])eval\s*\(/', $code)) {
                $found[] = $path;
            }
        }
        self::assertSame([], $found, 'files that run code from a string');
    }
}
