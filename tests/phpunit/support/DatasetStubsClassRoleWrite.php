<?php
/**
 * Fixtures of the tests of exp_class_write (create, export, add_attribute
 * with fields) and exp_role_write (role_id, policy_id, limitations). No
 * kernel class is declared here: both tools keep their kernel calls in
 * protected methods, and the tests override those in subclasses. What this
 * file adds is a recording write guard, the security and settings objects,
 * and a small row object for the fake roles and classes.
 *
 * Guard calls are written as "guard:<call>" into ExpMcpFakeKernel::$log
 * (support/EzContentStubs.php), the tests' kernel overrides write
 * "kernel:<call>" there, so a test reads both what happened and in which
 * order.
 */

declare(strict_types=1);

if (!class_exists('expMcpClassRoleWriteFixture', false)) {
    final class expMcpClassRoleWriteFixture
    {
        public const SA = 'sa';

        /** @var list<array{action: string, details: array}> */
        public static array $audits = [];

        public static function reset(): void
        {
            ExpMcpFakeKernel::reset();
            self::$audits = [];
        }

        /**
         * The arguments of a tool constructor, write gate open, with the
         * recording guard; $roleWrite sets [Security] AllowRoleWrite.
         */
        public static function toolArgs(bool $roleWrite = true): array
        {
            $security = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA], 'AllowWrite' => 'true']]);
            $ini      = new eZINI('expmcp.ini', ['Security' => ['AllowedSiteAccesses' => [self::SA],
                                                                'AllowRoleWrite'      => $roleWrite ? 'true' : 'false']]);

            return [new expMcpSecurity($security, true, 'stdio'), new Psr\Log\NullLogger(), self::SA, $ini, self::guard()];
        }

        /** A write guard for account 42 ("agent", in group 12) that records instead of checking. */
        public static function guard(): expMcpWriteGuard
        {
            return new class extends expMcpWriteGuard {
                public function __construct()
                {
                }

                public function activate()
                {
                    ExpMcpFakeKernel::$log[] = 'guard:activate';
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
                    ExpMcpFakeKernel::$log[] = 'guard:assertPolicy(' . $module . '/' . $function . ')';

                    return ['accessWord' => 'yes'];
                }

                public function audit($action, array $details)
                {
                    ExpMcpFakeKernel::$log[] = 'guard:audit(' . $action . ')';
                    expMcpClassRoleWriteFixture::$audits[] = ['action' => $action, 'details' => $details];
                }

                public function invalidate(array $objectIds)
                {
                    ExpMcpFakeKernel::$log[] = 'guard:invalidate(' . implode(',', $objectIds) . ')';
                }
            };
        }

        /** A persistent-object look-alike over a row; store() records itself and allocates id 900 when none is set. */
        public static function row(array $row, string $kind = 'row'): object
        {
            return new class($row, $kind) {
                public function __construct(public array $row, private string $kind)
                {
                }

                public function attribute($name)
                {
                    return $this->row[$name] ?? null;
                }

                public function store(): void
                {
                    $this->row['id'] ??= 900;
                    ExpMcpFakeKernel::$log[] = 'kernel:' . $this->kind . '.store(' . $this->row['id'] . ')';
                }
            };
        }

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
    }
}
