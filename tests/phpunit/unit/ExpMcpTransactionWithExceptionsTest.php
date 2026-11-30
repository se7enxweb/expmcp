<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The write tools run their transactions with database exceptions: a failing
 * statement is rolled back and reported instead of ending the process.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */
final class ExpMcpTransactionWithExceptionsTest extends TestCase
{
    private const TOOL_FILES = [
        'expmcpclasswritetool.php' => 2,
        'expmcpcontentmetawritetool.php' => 3,
        'expmcpsectionwritetool.php' => 1,
        'expmcptrashtool.php' => 1,
        'expmcpurlwritetool.php' => 1,
    ];

    public function testReturnsWhatTheCallbackReturnsAndCommits(): void
    {
        $db = new expMcpTxProbeDb();
        $out = expMcpDatasetImportGuard::transactionWithExceptions($db, static fn () => 42);
        self::assertSame(42, $out);
        self::assertSame(1, $db->commits);
        self::assertSame(0, $db->rollbacks);
    }

    public function testRollsBackAndRethrowsWhenTheCallbackThrows(): void
    {
        $db = new expMcpTxProbeDb();
        try {
            expMcpDatasetImportGuard::transactionWithExceptions($db, static function (): void {
                throw new RuntimeException('boom');
            });
            self::fail('The exception must propagate.');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        self::assertSame(1, $db->rollbacks);
        self::assertSame(0, $db->commits);
    }

    public function testErrorHandlingIsExceptionsDuringAndRestoredAfter(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $db = new expMcpTxProbeDb();
        $seen = null;
        expMcpDatasetImportGuard::transactionWithExceptions($db, function () use ($db, &$seen): void {
            $seen = $db->mode;
        });
        self::assertSame(eZDB::ERROR_HANDLING_EXCEPTIONS, $seen);
        self::assertSame(eZDB::ERROR_HANDLING_STANDARD, $db->mode);

        try {
            expMcpDatasetImportGuard::transactionWithExceptions($db, static function (): void {
                throw new RuntimeException('x');
            });
        } catch (RuntimeException $e) {
        }
        self::assertSame(eZDB::ERROR_HANDLING_STANDARD, $db->mode);
    }

    public function testWriteToolMethodsUseTheGuardedTransaction(): void
    {
        $methods = [
            'expmcpclasswritetool.php' => ['renameGroup', 'deleteGroup'],
            'expmcpcontentmetawritetool.php' => ['restoreVersion', 'removeDrafts', 'relation'],
            'expmcpsectionwritetool.php' => [],
            'expmcptrashtool.php' => [],
            'expmcpurlwritetool.php' => ['removeElements'],
        ];
        foreach (self::TOOL_FILES as $file => $count) {
            $src = (string)file_get_contents(dirname(__DIR__, 3) . '/classes/tools/' . $file);
            self::assertSame($count, substr_count($src, 'transactionWithExceptions('), $file);
            foreach ($methods[$file] as $name) {
                if (preg_match('/function\s+' . $name . '\w*\s*\(/', $src, $m, PREG_OFFSET_CAPTURE) !== 1) {
                    continue;
                }
                $rest = substr($src, $m[0][1]);
                $end = preg_match('/\n    (?:public |protected |private )?(?:static )?function /', $rest, $n, PREG_OFFSET_CAPTURE, 10) === 1 ? $n[0][1] : strlen($rest);
                self::assertStringNotContainsString('->begin()', substr($rest, 0, $end), $file . '::' . $name);
            }
        }
    }
}

if (!class_exists('expMcpTxProbeDb', false)) {
    final class expMcpTxProbeDb
    {
        public int $mode = 1;
        public int $counter = 0;
        public int $commits = 0;
        public int $rollbacks = 0;
        protected $errorHandling = 1;

        public function setErrorHandling($mode)
        {
            $this->mode = (int)$mode;
            $this->errorHandling = (int)$mode;
        }

        public function transactionCounter()
        {
            return $this->counter;
        }

        public function begin()
        {
            $this->counter++;
            return true;
        }

        public function commit()
        {
            $this->counter = max(0, $this->counter - 1);
            $this->commits++;
            return true;
        }

        public function rollback()
        {
            $this->counter = 0;
            $this->rollbacks++;
            return true;
        }
    }
}
