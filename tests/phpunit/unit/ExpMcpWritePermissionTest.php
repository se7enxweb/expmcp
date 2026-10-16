<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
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
        self::assertStringContainsString('isEnabled()', self::method('classes/expmcpwriteguard.php', 'activate'));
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
