<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * The permission checks of the write tools, as far as they run without the
 * kernel: decisions as pure functions, the wiring read from the source. That
 * the checks run before the change and stop it is shown on the running tool
 * by ExpMcpWriteToolBehaviourTest.
 *
 *  - the write account itself (and its groups) is not moved,
 *  - deleting follows subtreeRemovalInformation() and MaxNodesRemoveSubtree,
 *  - a service is read-only only when it shows it is,
 *  - the admin views act only when ezformtoken is really active,
 *  - policies the kernel knows (no user/setting).
 */
final class ExpMcpWritePermissionTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        $dir = dirname(__DIR__, 3) . '/classes';
        if (!class_exists('expMcpWriteGuard')) {
            require_once $dir . '/expmcpwriteguard.php';
        }
        foreach (['expmcpsecurity', 'expmcpprincipal'] as $class) {
            if (!class_exists($class === 'expmcpsecurity' ? 'expMcpSecurity' : 'expMcpPrincipal')) {
                require_once $dir . '/' . $class . '.php';
            }
        }
        require_once dirname(__DIR__) . '/support/EzContentStubs.php';
        if (!class_exists('expMcpServiceCatalog')) {
            require_once $dir . '/expmcpservicecatalog.php';
        }
    }

    private static function source(string $relative): string
    {
        $out = '';
        foreach (token_get_all((string)file_get_contents(dirname(__DIR__, 3) . '/' . $relative)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /** The body of a method, without comments. */
    private static function method(string $relative, string $name): string
    {
        $code = self::source($relative);
        $start = strpos($code, 'function ' . $name . '(');
        self::assertNotFalse($start, "{$name}() is missing in {$relative}");
        $end = preg_match('/\n    (?:public|protected|private)(?: static)? function /', $code, $m, PREG_OFFSET_CAPTURE, $start + 1)
            ? $m[0][1]
            : strlen($code);

        return substr($code, $start, $end - $start);
    }

    /** A guard without the kernel: account 42 in the groups 12 and 4. */
    private static function guard(): expMcpWriteGuard
    {
        return new class extends expMcpWriteGuard {
            public function __construct()
            {
            }

            public function userId()
            {
                return 42;
            }

            public function ownIdentity()
            {
                return [12, 4, 42];
            }

            public function login()
            {
                return 'agent';
            }
        };
    }

    // ── the guard acts as the current caller ───────────────────────────────

    private const WRITER = 7;
    private const TOKEN_USER = 9;

    private function callerFixture(string $transport = 'stdio', array $security = []): array
    {
        ExpMcpFakeKernel::reset();
        ExpMcpFakeKernel::$users = [
            'writer'    => ['contentobject_id' => self::WRITER, 'login' => 'writer', 'groups' => [3]],
            'tokenuser' => ['contentobject_id' => self::TOKEN_USER, 'login' => 'tokenuser', 'groups' => [5, 6]],
        ];
        $ini = new eZINI('expmcp.ini', ['Security' => $security + ['AllowWrite' => 'true', 'AllowHttpWrite' => 'true', 'WriteUserLogin' => 'writer']]);
        $logger = new class extends Psr\Log\AbstractLogger {
            public array $records = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = [(string)$message, $context];
            }
        };

        return [new expMcpWriteGuard(new expMcpSecurity($ini, true, $transport), $logger), $logger];
    }

    private static function tokenPrincipal(): expMcpPrincipal
    {
        return new expMcpPrincipal(expMcpPrincipal::KIND_TOKEN, 'http', self::TOKEN_USER, 'tokenuser', 3, 'ab12cd34');
    }

    public function testWriteAsTheTokensUser(): void
    {
        [$guard] = $this->callerFixture();
        self::assertSame('writer', $guard->login());
        self::assertSame(self::WRITER, $guard->userId());

        expMcpPrincipal::runWith(self::tokenPrincipal(), function () use ($guard): void {
            self::assertSame('tokenuser', $guard->login());
            self::assertSame(self::TOKEN_USER, $guard->userId());
            self::assertSame(self::TOKEN_USER, (int)$guard->user()->attribute('contentobject_id'));
            self::assertSame([5, 6, self::TOKEN_USER], $guard->ownIdentity());
        });
        // The token user is a fresh instance per call and is installed on each one.
        self::assertSame(self::WRITER, ExpMcpFakeKernel::$loggedIn[0]);
        self::assertSame([self::TOKEN_USER], array_values(array_unique(array_slice(ExpMcpFakeKernel::$loggedIn, 1))));
    }

    public function testGuardSwitchesBackToTheWriteAccountForALegacyPrincipal(): void
    {
        [$guard] = $this->callerFixture();
        expMcpPrincipal::runWith(self::tokenPrincipal(), fn () => $guard->userId());
        self::assertSame(self::TOKEN_USER, ExpMcpFakeKernel::$loggedIn[0]);

        $legacy = new expMcpPrincipal(expMcpPrincipal::KIND_LEGACY, 'stdio');
        expMcpPrincipal::runWith($legacy, function () use ($guard): void {
            self::assertSame('writer', $guard->login());
            self::assertSame(self::WRITER, $guard->userId());
            self::assertSame([3, self::WRITER], $guard->ownIdentity());
        });
        self::assertSame([self::TOKEN_USER, self::WRITER], ExpMcpFakeKernel::$loggedIn);

        // Same user again: the kernel is not told twice, and an unchanged
        // caller costs no lookup.
        $guard->userId();
        $guard->userId();
        self::assertCount(2, ExpMcpFakeKernel::$loggedIn);
    }

    public function testSessionFreeModeSwitchesThroughGlobals(): void
    {
        self::assertSame('globals', expMcpWriteGuard::switchMode(true));
        self::assertSame('session', expMcpWriteGuard::switchMode(false));

        if (!class_exists('eZSession', false)) {
            eval('class eZSession { public static bool $started = false; public static function start() { self::$started = true; return true; } public static function hasStarted() { return self::$started; } }');
        }
        [$guard] = $this->callerFixture('http');
        $hadGlobal = array_key_exists('eZUserGlobalInstance_', $GLOBALS);
        $before    = $GLOBALS['eZUserGlobalInstance_'] ?? null;
        $cookie    = new stdClass();
        $GLOBALS['eZUserGlobalInstance_'] = $cookie;
        try {
            expMcpWriteGuard::sessionFree(true);
            try {
                expMcpPrincipal::runWith(self::tokenPrincipal(), function () use ($guard): void {
                    self::assertSame(self::TOKEN_USER, $guard->userId());
                    self::assertSame(self::TOKEN_USER, (int)$GLOBALS['eZUserGlobalInstance_']->attribute('contentobject_id'));
                    self::assertSame(self::TOKEN_USER, (int)$GLOBALS['eZUserGlobalInstance_' . self::TOKEN_USER]->attribute('contentobject_id'));
                });
            } finally {
                expMcpWriteGuard::sessionFree(false);
            }
            self::assertSame([], ExpMcpFakeKernel::$loggedIn, 'no switch through the session');
            self::assertFalse(eZSession::hasStarted());
            self::assertSame($cookie, $GLOBALS['eZUserGlobalInstance_'], 'the previous user is back');
            self::assertArrayNotHasKey('eZUserGlobalInstance_' . self::TOKEN_USER, $GLOBALS);
        } finally {
            if ($hadGlobal) {
                $GLOBALS['eZUserGlobalInstance_'] = $before;
            } else {
                unset($GLOBALS['eZUserGlobalInstance_']);
            }
        }
    }

    public function testWriteRefusedByTheUsersOwnPolicies(): void
    {
        [$guard] = $this->callerFixture();
        // Allowed for the write account, refused for the token user: the
        // answer depends on the user the kernel currently has.
        $object = new class (['id' => 55, 'class_identifier' => 'article']) extends eZContentObject {
            public function checkAccess($function, $classId = false, $parentClassId = false, $returnAccessList = false, $language = false)
            {
                return eZUser::currentUserID() === 7 ? 1 : 0;
            }
        };

        $guard->assertCan($object, 'edit');
        try {
            expMcpPrincipal::runWith(self::tokenPrincipal(), fn () => $guard->assertCan($object, 'edit'));
            self::fail('The policy check must refuse.');
        } catch (RuntimeException $e) {
            self::assertSame("The write account 'tokenuser' has no 'edit' permission on object 55 (article).", $e->getMessage());
        }
    }

    public function testTokenUserIsFetchedAfreshSoChangesApplyAtOnce(): void
    {
        [$guard] = $this->callerFixture();
        $object = new class (['id' => 55, 'class_identifier' => 'article']) extends eZContentObject {
            public function checkAccess($function, $classId = false, $parentClassId = false, $returnAccessList = false, $language = false)
            {
                return eZUser::currentUserID() === 9 && !in_array(5, ExpMcpFakeKernel::$users['tokenuser']['groups'], true) ? 0 : 1;
            }
        };
        $token = self::tokenPrincipal();

        expMcpPrincipal::runWith($token, fn () => $guard->assertCan($object, 'edit'));
        ExpMcpFakeKernel::$users['tokenuser']['groups'] = [6];
        self::assertSame([6, self::TOKEN_USER], expMcpPrincipal::runWith($token, fn () => $guard->ownIdentity()));
        $this->expectException(RuntimeException::class);
        expMcpPrincipal::runWith($token, fn () => $guard->assertCan($object, 'edit'));
    }

    public function testTokenUserMustExist(): void
    {
        [$guard] = $this->callerFixture();
        unset(ExpMcpFakeKernel::$users['tokenuser']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("The write account 'tokenuser' does not exist.");
        expMcpPrincipal::runWith(self::tokenPrincipal(), fn () => $guard->activate());
    }

    public function testActivationRefusesACallerThatMayNotWrite(): void
    {
        [$guard] = $this->callerFixture('http');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('may not write');
        expMcpPrincipal::runWith(new expMcpPrincipal(expMcpPrincipal::KIND_SHARED, 'http'), fn () => $guard->activate());
    }

    public function testTokenUserCannotRemoveTheirOwnRoles(): void
    {
        [$guard] = $this->callerFixture();
        expMcpPrincipal::runWith(self::tokenPrincipal(), function () use ($guard): void {
            self::assertTrue($guard->isWriteAccount(self::TOKEN_USER));
            self::assertFalse($guard->isWriteAccount(self::WRITER));
            // The write account is just another user for a token caller.
            $guard->assertNotWriteAccount(self::WRITER, 'moves');
            try {
                $guard->assertNotWriteAccount(self::TOKEN_USER, 'changes the groups of');
                self::fail('The token user is refused.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString("Object 9 is the write account 'tokenuser' itself", $e->getMessage());
            }
            try {
                $guard->assertNotWriteAccount(5, 'moves', true);
                self::fail('A group above the token user is refused.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString("'tokenuser' or a group above it", $e->getMessage());
            }
        });
    }

    public function testTokenUserMustExistAndBeEnabled(): void
    {
        [$guard] = $this->callerFixture();
        ExpMcpFakeKernel::$users['tokenuser']['enabled'] = false;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("The write account 'tokenuser' is disabled.");
        expMcpPrincipal::runWith(self::tokenPrincipal(), fn () => $guard->activate());
    }

    public function testAuditCarriesTheTokenPrefix(): void
    {
        // Declared up front so the guard's class_exists( 'expAudit' ) does
        // not start the kernel autoloader inside the test.
        self::defineAuditStub();
        [$guard, $logger] = $this->callerFixture();
        $guard->audit('content.edit', ['object_id' => 1]);
        expMcpPrincipal::runWith(self::tokenPrincipal(), fn () => $guard->audit('content.edit', ['object_id' => 2]));

        self::assertSame('', $logger->records[0][1]['token_prefix']);
        self::assertSame('writer', $logger->records[0][1]['account']);
        self::assertSame('ab12cd34', $logger->records[1][1]['token_prefix']);
        self::assertSame('tokenuser', $logger->records[1][1]['account']);
    }

    /** Declares a recording expAudit stub unless the class is already loaded. */
    private static function defineAuditStub(): void
    {
        if (!class_exists('expAudit', false)) {
            eval('class expAudit { public static array $events = []; public static function event($name, $data = array()) { self::$events[] = [$name, $data]; return null; } }');
        }
    }

    private static function auditStore(): expMcpAuditStore
    {
        $ini = new eZINI('expmcp.ini', ['Security' => ['WriteUserLogin' => 'writer']]);
        return new class('site_a', $ini, null, static fn (): int => 1700000000) extends expMcpAuditStore {
            protected function insertRow(array $row): void
            {
            }

            protected function writeAccountId(): int
            {
                return 14;
            }
        };
    }

    public function testAuditReportsEachActionToTheStore(): void
    {
        self::defineAuditStub();
        [$guard] = $this->callerFixture();
        $store = self::auditStore();
        $guard->setAuditStore($store);
        $store->started('exp_content_write', [], null);

        $guard->audit('content.edit', ['object_id' => 1]);
        $guard->audit('content.publish', ['object_id' => 1]);

        $actions = $store->takeActions();
        self::assertSame(['content.edit', 'content.publish'], array_column($actions, 'action'));
        self::assertSame(1, $actions[0]['details']['object_id']);
    }

    public function testAuditWithoutStoreStillLogs(): void
    {
        self::defineAuditStub();
        [$guard, $logger] = $this->callerFixture();
        $guard->audit('content.edit', ['object_id' => 1]);

        self::assertSame('AUDIT content.edit', $logger->records[0][0]);
    }

    /**
     * In its own process: an earlier test of the suite may already have autoloaded the kernel expAudit,
     * and then the recording stub can no longer be defined.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testKernelEventCarriesTheCorrelationOfTheCall(): void
    {
        self::defineAuditStub();
        if (!property_exists('expAudit', 'events')) {
            self::markTestSkipped('The kernel expAudit class is loaded; the recording stub cannot be used.');
        }
        [$guard] = $this->callerFixture();
        $store = self::auditStore();
        $guard->setAuditStore($store);
        $correlation = $store->started('exp_content_write', [], null);

        expAudit::$events = [];
        $guard->audit('content.edit', ['object_id' => 1]);

        self::assertCount(1, expAudit::$events);
        self::assertSame($correlation, expAudit::$events[0][1]['x']['correlation']);
        self::assertSame($store->currentCorrelation(), expAudit::$events[0][1]['x']['correlation']);
    }

    // ── the write gate is decided per caller, not only per server ──────────

    public static function callerGate(): array
    {
        $legacy = new expMcpPrincipal(expMcpPrincipal::KIND_LEGACY, 'http');
        $shared = new expMcpPrincipal(expMcpPrincipal::KIND_SHARED, 'http');

        return [
            'http without principal' => ['http', null, false],
            'http legacy'            => ['http', $legacy, false],
            'http shared token'      => ['http', $shared, false],
            'http agent token'       => ['http', self::tokenPrincipal(), true],
            'stdio without principal' => ['stdio', null, true],
            'stdio legacy'           => ['stdio', new expMcpPrincipal(expMcpPrincipal::KIND_LEGACY, 'stdio'), true],
        ];
    }

    #[DataProvider('callerGate')]
    public function testCallerMayWriteDecidesPerCaller(string $transport, ?expMcpPrincipal $principal, bool $expected): void
    {
        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowWrite' => 'true', 'AllowHttpWrite' => 'true']]);
        $security = new expMcpSecurity($ini, true, $transport);
        self::assertTrue($security->writeEnabled(), 'the server itself has writes on');

        $decide = fn () => $security->callerMayWrite();
        self::assertSame($expected, $principal === null ? $decide() : expMcpPrincipal::runWith($principal, $decide));
    }

    public function testClosedServerGateStaysClosedForEveryCaller(): void
    {
        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowWrite' => 'true']]);
        $security = new expMcpSecurity($ini, true, 'http');
        self::assertFalse(expMcpPrincipal::runWith(self::tokenPrincipal(), fn () => $security->callerMayWrite()));
    }

    /**
     * A tool that switches to the write account itself (assertWritable(),
     * the export actor, the native service path) must not do it for a shared
     * or legacy caller although the server has writes registered.
     */
    public function testToolsSwitchToTheWriteAccountOnlyForAMayWriteCaller(): void
    {
        [$guard] = $this->callerFixture('http');
        $ini = new eZINI('expmcp.ini', ['Security' => ['AllowWrite' => 'true', 'AllowHttpWrite' => 'true']]);
        $tool = new class (new expMcpSecurity($ini, true, 'http'), null, 'sa', $ini, $guard) extends expMcpToolBase {
            public function writable(): bool
            {
                try {
                    $this->assertWritable('x');

                    return true;
                } catch (RuntimeException $e) {
                    return false;
                }
            }
        };
        $shared = new expMcpPrincipal(expMcpPrincipal::KIND_SHARED, 'http');

        self::assertFalse($tool->writable());
        self::assertFalse(expMcpPrincipal::runWith($shared, fn () => $tool->writable()));
        self::assertTrue(expMcpPrincipal::runWith(self::tokenPrincipal(), fn () => $tool->writable()));
    }

    public function testEveryWriteGateDecisionOfAToolIsPerCaller(): void
    {
        foreach (['classes/tools/expmcpservicetool.php', 'classes/tools/expmcpdatasettool.php', 'classes/tools/expmcpcontentjobtool.php', 'classes/tools/expmcptoolbase.php'] as $file) {
            self::assertStringNotContainsString('->writeEnabled()', self::source($file), $file);
        }
        self::assertStringContainsString('callerMayWrite()', self::method('classes/tools/expmcpservicetool.php', 'callNative'));
        self::assertStringContainsString('callerGuard()', self::method('classes/tools/expmcpdatasettool.php', 'exportActor'));
        self::assertStringContainsString('callerGuard()', self::method('classes/tools/expmcpdatasettool.php', 'exportPolicyRefusal'));
    }

    // ── the write account itself ───────────────────────────────────────────

    public function testInIdentity(): void
    {
        self::assertTrue(expMcpWriteGuard::inIdentity(42, [12, 42]));
        self::assertTrue(expMcpWriteGuard::inIdentity('42', ['42']));
        self::assertFalse(expMcpWriteGuard::inIdentity(43, [12, 42]));
        self::assertFalse(expMcpWriteGuard::inIdentity(0, [0]));
        self::assertFalse(expMcpWriteGuard::inIdentity(null, [12]));
    }

    public function testWriteAccountIsRefused(): void
    {
        $guard = self::guard();
        self::assertTrue($guard->isWriteAccount(42));
        self::assertFalse($guard->isWriteAccount(12));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Object 42 is the write account 'agent' itself");
        $guard->assertNotWriteAccount(42, 'changes the groups of');
    }

    public function testOtherAccountPasses(): void
    {
        self::guard()->assertNotWriteAccount(43, 'moves', true);
        self::guard()->assertNotWriteAccount(12, 'changes the groups of');
        $this->addToAssertionCount(1);
    }

    public function testGroupsOfTheWriteAccountAreRefusedWhenAsked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('or a group above it');
        self::guard()->assertNotWriteAccount(12, 'moves', true);
    }

    /**
     * That the account is refused BEFORE a group changes is run in
     * ExpMcpWriteToolBehaviourTest; what stays here is the choice of right.
     */
    public function testUserToolChecksTheLocationRightsOfTheAccount(): void
    {
        foreach (['assignGroup', 'removeGroup'] as $name) {
            self::assertStringContainsString('assertLocationRight(', self::method('classes/tools/expmcpusertool.php', $name), $name);
        }

        $remove = self::method('classes/tools/expmcpusertool.php', 'removeGroup');
        self::assertStringContainsString('canRemoveLocation()', $remove);
        self::assertStringNotContainsString("assertCan( \$object, 'remove' )", $remove);
    }

    public function testPriorityNeedsEditOnTheParent(): void
    {
        $body = self::method('classes/tools/expmcplocationwritetool.php', 'setPriority');
        self::assertStringContainsString("assertCanNode( \$parentNode, 'edit' )", $body);
        self::assertStringNotContainsString("assertCanNode( \$node, 'edit' )", $body);
    }

    // ── language ───────────────────────────────────────────────────────────

    public function testCheckLanguage(): void
    {
        self::assertFalse(expMcpWriteGuard::checkLanguage(null));
        self::assertFalse(expMcpWriteGuard::checkLanguage(''));
        self::assertFalse(expMcpWriteGuard::checkLanguage(false));
        self::assertSame('ger-DE', expMcpWriteGuard::checkLanguage('ger-DE'));
    }

    public function testActivationRequiresAnEnabledAccount(): void
    {
        self::assertStringContainsString('isEnabled()', self::method('classes/expmcpwriteguard.php', 'fetchWriteUser'));
    }

    // ── URL aliases ────────────────────────────────────────────────────────

    public function testForcedAliasChecksTheOldTargetsBeforeRemoving(): void
    {
        $body = self::method('classes/tools/expmcpurlwritetool.php', 'aliasAdd');
        $check = strpos($body, 'assertMayRemoveAliasTo(');
        $remove = strpos($body, 'removeElements(');
        self::assertNotFalse($check);
        self::assertLessThan($remove, $check);

        $remove = self::method('classes/tools/expmcpurlwritetool.php', 'aliasRemove');
        self::assertStringContainsString('assertMayRemoveAliasTo(', $remove);
    }

    // ── deleting ───────────────────────────────────────────────────────────

    private static function item(array $over = []): array
    {
        return $over + ['node_name' => 'Folder', 'can_remove' => true, 'can_remove_subtree' => true, 'child_count' => 3];
    }

    public function testRemovalAllowed(): void
    {
        self::assertNull(expMcpContentWriteTool::removalRefusal(
            ['delete_list' => [self::item()], 'has_pending_object' => false], 100));
        self::assertNull(expMcpContentWriteTool::removalRefusal(
            ['delete_list' => [self::item(['child_count' => 100])]], 100));
    }

    /** @return iterable<string, array{array, string}> */
    public static function refusals(): iterable
    {
        yield 'pending' => [['delete_list' => [self::item()], 'has_pending_object' => true], 'pending'];
        yield 'nothing' => [['delete_list' => []], 'nothing'];
        yield 'no right' => [['delete_list' => [self::item(['can_remove' => false])]], "may not remove 'Folder'"];
        yield 'subtree' => [['delete_list' => [self::item(['can_remove_subtree' => false])]], 'every node below'];
        yield 'too large' => [['delete_list' => [self::item(['child_count' => 101])]], 'MaxNodesRemoveSubtree (100)'];
    }

    #[DataProvider('refusals')]
    public function testRemovalRefused(array $info, string $expected): void
    {
        self::assertStringContainsString($expected, (string)expMcpContentWriteTool::removalRefusal($info, 100));
    }

    public function testDeleteAsksTheKernelBeforeRemoving(): void
    {
        $body = self::method('classes/tools/expmcpcontentwritetool.php', 'delete');
        self::assertLessThan(strpos($body, 'removeSubtrees('), strpos($body, 'subtreeRemovalInformation('));
        self::assertStringContainsString('removalRefusal(', $body);
    }

    // ── Services ───────────────────────────────────────────────────────────

    /** @return iterable<string, array{string, array, bool}> */
    public static function services(): iterable
    {
        yield 'reading verb' => ['getByRemoteId', [], false];
        yield 'list' => ['list', [], false];
        yield 'is' => ['isEnabled', [], false];
        yield 'info' => ['info', [], false];
        yield 'snake' => ['fetch_children', [], false];
        yield 'unknown verb' => ['bookmark', [], true];
        yield 'is as word start' => ['issue', [], true];
        yield 'information' => ['information', [], true];
        yield 'declared read-only' => ['bookmark', ['write' => false], false];
        yield 'read => true' => ['bookmark', ['read' => true], false];
        yield 'write => 0 is no declaration' => ['bookmark', ['write' => 0], true];
        yield 'declared write' => ['getToken', ['write' => true], true];
        yield 'writing verb beats declaration' => ['deleteAll', ['write' => false], true];
        yield 'writing verb' => ['setPriority', [], true];
    }

    #[DataProvider('services')]
    public function testServiceIsWrite(string $method, array $decl, bool $write): void
    {
        self::assertSame($write, expMcpServiceCatalog::isWrite($method, $decl));
    }

    public function testNativeFunctionsRunAsTheWriteAccountWithAudit(): void
    {
        $body = self::method('classes/tools/expmcpservicetool.php', 'callNative');
        self::assertStringContainsString('expMcpIdentity::runAs(', $body);
        self::assertStringContainsString('->login()', $body);
        self::assertStringContainsString("audit( 'service.native'", $body);
        self::assertStringNotContainsString('asServiceUser(', $body);
    }

    // ── form token ─────────────────────────────────────────────────────────

    public function testFormTokenActive(): void
    {
        $listeners = ['request/input@ezxFormToken::input', 'response/output@ezxFormToken::output'];
        self::assertTrue(expMcpWriteGuard::formTokenActive(['ezfind', 'ezformtoken'], $listeners, true));
        self::assertFalse(expMcpWriteGuard::formTokenActive(['ezfind'], $listeners, true), 'extension inactive');
        self::assertFalse(expMcpWriteGuard::formTokenActive(['ezformtoken'], [], true), 'no listener');
        self::assertFalse(expMcpWriteGuard::formTokenActive(['ezformtoken'], $listeners, false), 'switched off');
    }

    public function testAdminViewsDoNotTrustTheClassAlone(): void
    {
        foreach (['console', 'selftest', 'settings'] as $view) {
            $code = self::source("modules/mcp/{$view}.php");
            self::assertStringNotContainsString("class_exists( 'ezxFormToken' )", $code, $view);
            self::assertStringContainsString('expMcpWriteGuard::formTokenProtects()', $code, $view);
        }
    }

    // ── policies ───────────────────────────────────────────────────────────

    public function testPoliciesExistInTheKernel(): void
    {
        $user = self::source('classes/tools/expmcpusertool.php');
        self::assertStringNotContainsString("assertPolicy( 'user', 'setting' )", $user);
        self::assertStringContainsString("assertPolicy( 'setup', 'administrate' )", $user);
        self::assertStringContainsString("assertPolicy( 'user', 'preferences' )", $user);

        self::assertStringContainsString("assertPolicy( 'setup', 'setup' )",
            self::method('classes/tools/expmcpmaintenancetool.php', 'runAutoloadRegen'));
    }
}
