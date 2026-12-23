<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The token management page as declared in the module, the settings and the
 * tab bar, read from the files.
 */
final class ExpMcpTokenAdminFilesTest extends TestCase
{
    private static function extensionDir(): string
    {
        return dirname(__DIR__, 3);
    }

    /**
     * @return array{0: array, 1: array}
     */
    private static function loadModule(): array
    {
        $file = self::extensionDir() . '/modules/mcp/module.php';
        return (static function (string $file): array {
            include $file;
            return [$ViewList, $FunctionList];
        })($file);
    }

    public function testModuleDeclaresTokens(): void
    {
        [$views, $functions] = self::loadModule();

        $this->assertArrayHasKey('tokens', $views);
        $this->assertSame('tokens.php', $views['tokens']['script']);
        $this->assertSame(['tokens'], $views['tokens']['functions']);
        $actions = $views['tokens']['single_post_actions'];
        foreach (['CreateButton', 'RotateButton', 'RevokeButton', 'CancelButton'] as $button) {
            $this->assertArrayHasKey($button, $actions, $button);
        }

        $this->assertArrayHasKey('tokens', $functions);
        $owner = $functions['tokens']['Owner'];
        $this->assertSame('Owner', $owner['name']);
        $values = [];
        foreach ($owner['values'] as $value) {
            $values[$value['Name']] = $value['value'];
        }
        $this->assertSame(['Self' => '1', 'Any' => '2'], $values);

        $docblock = (string) file_get_contents(self::extensionDir() . '/modules/mcp/module.php');
        $this->assertStringContainsString('mcp/tokens', $docblock);
    }

    public function testReauthRule(): void
    {
        $text = (string) file_get_contents(self::extensionDir() . '/settings/site.ini.append.php');
        $this->assertMatchesRegularExpression('/^\[ReauthSettings\]\s*$/m', $text);
        $this->assertMatchesRegularExpression('/^Groups\[\]=mcp\s*$/m', $text);
        $this->assertMatchesRegularExpression('/^\[ReauthGroup_mcp\]\s*$/m', $text);
        $this->assertMatchesRegularExpression('/^Enabled=true\s*$/m', $text);
        $this->assertMatchesRegularExpression('/^Rules\[\]=mcp\/tokens CreateButton RotateButton RevokeButton\s*$/m', $text);
    }

    public function testTabGuarded(): void
    {
        // The tabs are one list in the header (key, label, the mcp function that guards the tab, '' for none) and one
        // loop that shows a tab only when the function is '' or the user has access to it.
        $text = (string) file_get_contents(self::extensionDir() . '/design/admin/templates/mcp/parts/header.tpl');
        $audit = strpos($text, "hash( 'key', 'audit',");
        $tokens = strpos($text, "hash( 'key', 'tokens',");
        $this->assertNotFalse($audit);
        $this->assertNotFalse($tokens);
        $this->assertGreaterThan($audit, $tokens);

        $this->assertMatchesRegularExpression("/hash\\( 'key', 'audit', [^\\n]*'function', 'audit' \\)/", $text, 'the audit tab is not behind mcp/audit');
        $this->assertMatchesRegularExpression("/hash\\( 'key', 'tokens', [^\\n]*'function', 'tokens' \\)/", $text, 'the tokens tab is not behind mcp/tokens');
        $this->assertStringContainsString(
            "{if or( eq( \$mcp_tab.function, '' ), fetch( 'user', 'has_access_to', hash( 'module', 'mcp', 'function', \$mcp_tab.function ) ) )}",
            $text,
            'the tab loop does not check the guarding function'
        );
    }

    public function testViewOrder(): void
    {
        $file = self::extensionDir() . '/modules/mcp/tokens.php';
        $this->assertFileExists($file);
        $text = (string) file_get_contents($file);

        $guard = strpos($text, 'formTokenProtects(');
        $create = strpos($text, 'expMcpTokenAdmin::create(');
        $this->assertNotFalse($guard);
        $this->assertNotFalse($create);
        $this->assertLessThan($create, $guard, 'the form token check comes before create()');

        $nonceUse = strpos($text, 'removeSessionVariable( \'ExpMcpTokenNonce\' )');
        $this->assertNotFalse($nonceUse, 'the nonce is consumed');
        $this->assertLessThan($create, $nonceUse, 'the nonce is consumed before create()');

        $noStore = strpos($text, "header( 'Cache-Control: no-store' )");
        $this->assertNotFalse($noStore);
        $this->assertStringContainsString("header( 'Pragma: no-cache' )", $text);
        $fetch = strpos($text, '$tpl->fetch(');
        $this->assertNotFalse($fetch);
        $this->assertLessThan($fetch, $noStore, 'the no-store header is sent before the template');

        foreach (preg_split('/\R/', $text) as $line) {
            if (strpos($line, 'setSessionVariable(') === false) {
                continue;
            }
            $this->assertStringContainsString("'ExpMcpTokenNonce'", $line, 'only the nonce goes into the session');
            $this->assertDoesNotMatchRegularExpression('/\$\w*token\b|\[\'token\'\]/i', $line, 'the token never goes into the session');
        }
    }

    public function testTemplateSafety(): void
    {
        $file = self::extensionDir() . '/design/admin/templates/mcp/tokens.tpl';
        $this->assertFileExists($file);
        $text = (string) file_get_contents($file);

        $this->assertStringNotContainsString('token_hash', $text);
        $this->assertStringContainsString('data-exp-mcp-copy', $text);
        $this->assertSame(0, preg_match('/\{\$t\.name(?!\|wash)/', $text), 'every $t.name goes through |wash');
        $this->assertGreaterThan(0, preg_match_all('/\{\$t\.name\|wash/', $text));

        $open = "{if eq( \$reauth_mode, 'password' )}";
        $offset = 0;
        $found = 0;
        while (($pos = strpos($text, 'McpTokenPassword', $offset)) !== false) {
            $before = substr($text, 0, $pos);
            $opened = strrpos($before, $open);
            $this->assertNotFalse($opened, 'the password field is only rendered in password mode');
            $this->assertStringNotContainsString('{/if}', substr($before, $opened), 'the password field sits inside the password-mode block');
            $offset = $pos + 1;
            $found++;
        }
        $this->assertGreaterThan(0, $found);

        // The token is printed only from $new_token.
        $this->assertSame(0, preg_match('/\$\w*\.token\b/', $text));
        $this->assertStringContainsString('{$new_token|wash}', $text);
    }

    public function testRotateAndRevokeAreGuarded(): void
    {
        [$views] = self::loadModule();
        $this->assertSame('Revoke', $views['tokens']['unordered_params']['revoke'] ?? null);
        $this->assertSame('Rotate', $views['tokens']['unordered_params']['rotate'] ?? null);

        $text = (string) file_get_contents(self::extensionDir() . '/modules/mcp/tokens.php');
        foreach (['Rotate' => 'expMcpTokenAdmin::rotate(', 'Revoke' => 'expMcpTokenAdmin::revoke('] as $action => $call) {
            $branch = strpos($text, "isCurrentAction( '" . $action . "' )");
            $this->assertNotFalse($branch, $action . ' button is handled');
            $callPos = strpos($text, $call, $branch);
            $this->assertNotFalse($callPos, $call);
            $segment = substr($text, $branch, $callPos - $branch);
            foreach (['formTokenProtects(', 'canManage(', 'confirmed('] as $check) {
                $this->assertStringContainsString($check, $segment, $action . ': ' . $check . ' before the call');
            }
            $this->assertStringContainsString("'token.reauth_refused'", $segment, $action . ': refused re-authentication is recorded');
        }
        $rotate = strpos($text, "isCurrentAction( 'Rotate' )");
        $rotateCall = strpos($text, 'expMcpTokenAdmin::rotate(', $rotate);
        $this->assertStringContainsString('nonceMatches(', substr($text, $rotate, $rotateCall - $rotate), 'rotate needs the nonce');
        $this->assertStringContainsString("isCurrentAction( 'Cancel' )", $text);
        $this->assertStringContainsString('design:mcp/token_confirm.tpl', $text);
    }

    public function testConfirmTemplate(): void
    {
        $file = self::extensionDir() . '/design/admin/templates/mcp/token_confirm.tpl';
        $this->assertFileExists($file);
        $text = (string) file_get_contents($file);
        $this->assertStringContainsString('name="TokenID"', $text);
        foreach (['RevokeButton', 'RotateButton', 'CancelButton'] as $button) {
            $this->assertStringContainsString('name="' . $button . '"', $text);
        }
        $this->assertStringNotContainsString('token_hash', $text);
        $open = "{if eq( \$reauth_mode, 'password' )}";
        $pos = strpos($text, 'McpTokenPassword');
        $this->assertNotFalse($pos);
        $before = substr($text, 0, $pos);
        $opened = strrpos($before, $open);
        $this->assertNotFalse($opened, 'the password field is only rendered in password mode');
        $this->assertStringNotContainsString('{/if}', substr($before, $opened));

        $list = (string) file_get_contents(self::extensionDir() . '/design/admin/templates/mcp/tokens.tpl');
        $this->assertStringContainsString('/(revoke)/', $list);
        $this->assertStringContainsString('/(rotate)/', $list);
    }
}
