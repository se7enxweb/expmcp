<?php
/**
 * Finds the Exponential installation this extension sits in, for the tests
 * that read or run kernel code (eZDB, eZDir, the ezfind sources, the root
 * vendor/autoload.php). Outside an installation -- the standalone package
 * with only its own vendor/ -- those tests are skipped with a reason instead
 * of failing; inside the installation they run as before.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ExpMcpInstallation
{
    public const SKIP_REASON = 'needs an Exponential kernel: run the suite from the installation root this extension sits in, or set EXPMCP_KERNEL_ROOT';

    /**
     * The installation root (working directory or the directory two levels
     * above this extension), or null when neither carries a kernel.
     */
    public static function root(): ?string
    {
        foreach ([(string) getenv('EXPMCP_KERNEL_ROOT'), (string) getcwd(), dirname(__DIR__, 5)] as $candidate) {
            if (is_file($candidate . '/autoload.php')
                && is_file($candidate . '/lib/ezutils/classes/ezini.php')
                && is_dir($candidate . '/kernel/classes')
            ) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Skips the calling test when no installation is found.
     */
    public static function requireKernel(TestCase $case): void
    {
        if (self::root() === null) {
            $case->markTestSkipped(self::SKIP_REASON);
        }
    }

    /**
     * Skips the calling test when the installation has no eZ Find: expmcp's
     * search tools are optional and the kernel does not ship the extension.
     */
    public static function requireEzfind(TestCase $case): void
    {
        self::requireKernel($case);
        if (!is_file(self::root() . '/extension/ezfind/search/plugins/ezsolr/ezsolr.php')) {
            $case->markTestSkipped('needs the eZ Find extension (se7enxweb/ezfind) in this installation');
        }
    }

    public const EZFIND_SKIP_REASON = 'needs an ezfind with the search fixes of expmcp (eZSolr::searchError() keeps Solr\'s message, the collapse filter takes collapse=disabled); this installation\'s ezfind has not got them';

    /**
     * Skips the calling test unless the installation's ezfind carries the
     * changes exp_search relies on: eZSolr::search() reports Solr's own error
     * through searchError(), and the child document collapse filter can be
     * switched off. An ezfind without them (an older release) is not an
     * error of this extension.
     */
    public static function requireEzfindSearchFixes(TestCase $case): void
    {
        self::requireEzfind($case);
        $ezfind = self::root() . '/extension/ezfind';
        $solr   = (string) @file_get_contents($ezfind . '/search/plugins/ezsolr/ezsolr.php');
        $filter = (string) @file_get_contents($ezfind . '/classes/extendedattributefilters/ezfindcollapsechilddocsextendedattributefilter.php');
        if (!str_contains($solr, 'function searchError(') || !str_contains($filter, "'collapse'")) {
            $case->markTestSkipped(self::EZFIND_SKIP_REASON);
        }
    }
}
