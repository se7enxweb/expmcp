<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Die Rechteprüfungen der Schreibwerkzeuge, soweit sie ohne Kernel laufen:
 * Entscheidungen als reine Funktionen, die Verdrahtung am Quelltext.
 *
 *  - eigenes Schreibkonto (und seine Gruppen) werden nicht umgehängt,
 *  - Löschen folgt subtreeRemovalInformation() und MaxNodesRemoveSubtree,
 *  - ein Service ist nur lesend, wenn er es zeigt,
 *  - die Admin-Ansichten handeln nur bei wirklich aktivem ezformtoken,
 *  - Richtlinien, die der Kernel kennt (kein user/setting).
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

    /** Der Rumpf einer Methode, ohne Kommentare. */
    private static function method(string $relative, string $name): string
    {
        $code = self::source($relative);
        $start = strpos($code, 'function ' . $name . '(');
        self::assertNotFalse($start, "{$name}() fehlt in {$relative}");
        $end = preg_match('/\n    (?:public|protected|private)(?: static)? function /', $code, $m, PREG_OFFSET_CAPTURE, $start + 1)
            ? $m[0][1]
            : strlen($code);

        return substr($code, $start, $end - $start);
    }

    /** Ein Wächter ohne Kernel: Konto 42 in den Gruppen 12 und 4. */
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

    // ── eigenes Konto ──────────────────────────────────────────────────────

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

    public function testUserToolGuardsItsOwnAccountBeforeChangingGroups(): void
    {
        foreach (['assignGroup', 'removeGroup'] as $name) {
            $body = self::method('classes/tools/expmcpusertool.php', $name);
            $guardAt = strpos($body, 'assertNotWriteAccount(');
            $rightAt = strpos($body, 'assertLocationRight(');
            $actAt = strpos($body, $name === 'assignGroup' ? 'addAssignment(' : 'removeNodes(');
            self::assertNotFalse($guardAt, "{$name}: eigenes Konto nicht geprüft");
            self::assertNotFalse($rightAt, "{$name}: edit/manage_locations nicht geprüft");
            self::assertLessThan($actAt, $guardAt, $name);
            self::assertLessThan($actAt, $rightAt, $name);
        }

        $remove = self::method('classes/tools/expmcpusertool.php', 'removeGroup');
        self::assertStringContainsString('canRemoveLocation()', $remove);
        self::assertStringNotContainsString("assertCan( \$object, 'remove' )", $remove);
    }

    public function testLocationToolGuardsTheWriteAccount(): void
    {
        foreach (['move', 'addLocation', 'removeLocation', 'swap'] as $name) {
            self::assertStringContainsString('assertNotWriteAccount(', self::method('classes/tools/expmcplocationwritetool.php', $name), $name);
        }
    }

    public function testPriorityNeedsEditOnTheParent(): void
    {
        $body = self::method('classes/tools/expmcplocationwritetool.php', 'setPriority');
        self::assertStringContainsString("assertCanNode( \$parentNode, 'edit' )", $body);
        self::assertStringNotContainsString("assertCanNode( \$node, 'edit' )", $body);
    }

    // ── Sprache ────────────────────────────────────────────────────────────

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

    // ── URL-Aliase ─────────────────────────────────────────────────────────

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

    // ── Löschen ────────────────────────────────────────────────────────────

    private static function item(array $over = []): array
    {
        return $over + ['node_name' => 'Ordner', 'can_remove' => true, 'can_remove_subtree' => true, 'child_count' => 3];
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
        yield 'nichts' => [['delete_list' => []], 'nothing'];
        yield 'kein Recht' => [['delete_list' => [self::item(['can_remove' => false])]], "may not remove 'Ordner'"];
        yield 'Teilbaum' => [['delete_list' => [self::item(['can_remove_subtree' => false])]], 'every node below'];
        yield 'zu groß' => [['delete_list' => [self::item(['child_count' => 101])]], 'MaxNodesRemoveSubtree (100)'];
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
        yield 'lesendes Verb' => ['getByRemoteId', [], false];
        yield 'list' => ['list', [], false];
        yield 'is' => ['isEnabled', [], false];
        yield 'info' => ['info', [], false];
        yield 'snake' => ['fetch_children', [], false];
        yield 'unbekanntes Verb' => ['bookmark', [], true];
        yield 'is als Wortanfang' => ['issue', [], true];
        yield 'information' => ['information', [], true];
        yield 'erklärt lesend' => ['bookmark', ['write' => false], false];
        yield 'read => true' => ['bookmark', ['read' => true], false];
        yield 'write => 0 ist keine Erklärung' => ['bookmark', ['write' => 0], true];
        yield 'erklärt schreibend' => ['getToken', ['write' => true], true];
        yield 'schreibendes Verb schlägt Erklärung' => ['deleteAll', ['write' => false], true];
        yield 'schreibendes Verb' => ['setPriority', [], true];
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

    // ── Formular-Token ─────────────────────────────────────────────────────

    public function testFormTokenActive(): void
    {
        $listeners = ['request/input@ezxFormToken::input', 'response/output@ezxFormToken::output'];
        self::assertTrue(expMcpWriteGuard::formTokenActive(['ezfind', 'ezformtoken'], $listeners, true));
        self::assertFalse(expMcpWriteGuard::formTokenActive(['ezfind'], $listeners, true), 'Extension inaktiv');
        self::assertFalse(expMcpWriteGuard::formTokenActive(['ezformtoken'], [], true), 'kein Listener');
        self::assertFalse(expMcpWriteGuard::formTokenActive(['ezformtoken'], $listeners, false), 'abgeschaltet');
    }

    public function testAdminViewsDoNotTrustTheClassAlone(): void
    {
        foreach (['console', 'selftest', 'settings'] as $view) {
            $code = self::source("modules/mcp/{$view}.php");
            self::assertStringNotContainsString("class_exists( 'ezxFormToken' )", $code, $view);
            self::assertStringContainsString('expMcpWriteGuard::formTokenProtects()', $code, $view);
        }
    }

    // ── Richtlinien ────────────────────────────────────────────────────────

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
