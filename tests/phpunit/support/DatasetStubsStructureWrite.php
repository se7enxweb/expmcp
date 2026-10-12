<?php
/**
 * Fixtures of the tests of exp_section_write, exp_state_write and the
 * fixed-id create of exp_content_write. No kernel class is declared here:
 * the tools keep every kernel call in protected methods, and the tests
 * override those in subclasses. What this file adds is a recording write
 * guard and the security/settings objects, built on demand (the write
 * guard class is loaded after the support files).
 *
 * Guard calls are written as "guard:<call>" into ExpMcpFakeKernel::$log
 * (support/EzContentStubs.php), the tests' kernel overrides write
 * "kernel:<call>" there, so a test reads both what happened and in which
 * order.
 */

declare(strict_types=1);

if (!class_exists('expMcpStructureWriteFixture', false)) {
    final class expMcpStructureWriteFixture
    {
        public const SA = 'sa';

        /** module/function pairs assertPolicy() refuses. */
        public static array $deniedPolicies = [];

        public static function reset(): void
        {
            ExpMcpFakeKernel::reset();
            self::$deniedPolicies = [];
            self::$audits         = [];
        }

        public static function security(bool $open): expMcpSecurity
        {
            $ini = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA], 'AllowWrite' => $open ? 'true' : 'false']]);

            return new expMcpSecurity($ini, $open, 'stdio');
        }

        public static function ini(): eZINI
        {
            return new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);
        }

        /**
         * The arguments of a tool constructor: write gate open with the
         * recording guard, or closed without a guard.
         *
         * @return array
         */
        public static function toolArgs(bool $open = true): array
        {
            return [self::security($open), new Psr\Log\NullLogger(), self::SA, self::ini(), $open ? self::guard() : null];
        }

        /**
         * A write guard for account 42 ("agent") that records instead of
         * checking; assertPolicy() refuses what $deniedPolicies lists, with
         * the message of the real guard.
         */
        public static function guard(): expMcpWriteGuard
        {
            return new class extends expMcpWriteGuard {
                public function __construct()
                {
                }

                private function note(string $entry): void
                {
                    ExpMcpFakeKernel::$log[] = 'guard:' . $entry;
                }

                public function activate()
                {
                    $this->note('activate');
                }

                public function userId()
                {
                    return 42;
                }

                public function login()
                {
                    return 'agent';
                }

                public function ownIdentity()
                {
                    return [12, 42];
                }

                public function assertPolicy($module, $function)
                {
                    $this->note('assertPolicy(' . $module . '/' . $function . ')');
                    if (in_array($module . '/' . $function, expMcpStructureWriteFixture::$deniedPolicies, true)) {
                        throw new RuntimeException("The write account 'agent' has no '{$module}/{$function}' policy.");
                    }

                    return ['accessWord' => 'yes'];
                }

                public function assertCan(eZContentObject $object, $function, $language = null)
                {
                    $this->note('assertCan(' . $object->attribute('id') . ',' . $function . ')');
                }

                public function assertCanCreate(eZContentObjectTreeNode $parentNode, eZContentClass $class, $language = null)
                {
                    $this->note('assertCanCreate(' . $parentNode->attribute('node_id') . ',' . $language . ')');
                }

                public function audit($action, array $details)
                {
                    $this->note('audit(' . $action . ')');
                    expMcpStructureWriteFixture::$audits[] = ['action' => $action, 'details' => $details];
                }

                public function invalidate(array $objectIds)
                {
                    $this->note('invalidate(' . implode(',', $objectIds) . ')');
                }
            };
        }

        /** @var list<array{action: string, details: array}> */
        public static array $audits = [];

        /** Index of the first log entry that starts with $prefix, or null. */
        public static function at(string $prefix): ?int
        {
            foreach (ExpMcpFakeKernel::$log as $i => $entry) {
                if (str_starts_with($entry, $prefix)) {
                    return $i;
                }
            }

            return null;
        }

        /** @return list<string> the kernel entries of the log */
        public static function kernelCalls(): array
        {
            return ExpMcpFakeKernel::mutated();
        }
    }
}
