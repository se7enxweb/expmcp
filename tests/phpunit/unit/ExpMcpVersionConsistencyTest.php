<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 *
 * The version stands in several files; a release that bumps only some of
 * them makes the admin page, the handshake and the package disagree.
 */
final class ExpMcpVersionConsistencyTest extends TestCase
{
    public function testEveryPlaceNamesTheVersionOfExtensionXml(): void
    {
        $root = dirname(__DIR__, 3);
        self::assertSame(1, preg_match('#<version>([0-9.]+)</version>#', (string)file_get_contents($root . '/extension.xml'), $m));
        $version = $m[1];

        $places = [
            'ezinfo.php'                            => "'Version'   => \"{$version}\"",
            'settings/expmcp.ini.append.php'        => "\nVersion={$version}\n",
            'classes/expmcpserverfactory.php'       => "'Version', '{$version}'",
            'classes/admin/expmcpadmin.php'         => "'Version', '{$version}'",
            'README.md'                             => "Version {$version}.",
            "doc/changelog/{$version}.md"           => "# expmcp {$version}",
        ];
        foreach ($places as $file => $needle) {
            self::assertFileExists($root . '/' . $file);
            self::assertStringContainsString($needle, (string)file_get_contents($root . '/' . $file), "{$file} does not name {$version}");
        }
    }
}
