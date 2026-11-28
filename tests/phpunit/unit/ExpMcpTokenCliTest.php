<?php
/**
 * The token command line scripts, read from the files: script shape, option
 * declarations and where the full token may be printed.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class ExpMcpTokenCliTest extends TestCase
{
    private const SCRIPTS = ['token_create.php', 'token_list.php', 'token_revoke.php', 'token_rotate.php'];

    private static function read(string $name): string
    {
        $file = dirname(__DIR__, 3) . '/bin/php/' . $name;
        self::assertFileExists($file);
        return (string) file_get_contents($file);
    }

    public function testScriptShape(): void
    {
        foreach (self::SCRIPTS as $name) {
            $text = self::read($name);
            self::assertStringContainsString('@description', $text, $name);

            $startup = strpos($text, '->startup(');
            $options = strpos($text, '->getOptions(');
            $init    = strpos($text, '->initialize(');
            self::assertNotFalse($startup, $name);
            self::assertNotFalse($options, $name);
            self::assertNotFalse($init, $name);
            self::assertLessThan($options, $startup, $name);
            self::assertLessThan($init, $options, $name);
            self::assertSame(1, substr_count($text, '->initialize('), $name);

            self::assertSame(1, preg_match("/->getOptions\\(\\s*'([^']*)'/", $text, $m), $name);
            self::assertStringNotContainsString('::', $m[1], $name);
            $value = in_array($name, ['token_create.php', 'token_list.php'], true) ? 'user' : 'prefix';
            self::assertStringContainsString('[' . $value . ':]', $m[1], $name);
            self::assertStringContainsString('--' . $value . '=', $text, $name);

            self::assertStringContainsString('usedSiteAccess()', $text, $name);
            self::assertStringContainsString('eZDB::instance()->DB', $text, $name);
            self::assertStringContainsString("'PASS", $text, $name);
            self::assertStringContainsString("'FAIL", $text, $name);
        }
        $create = self::read('token_create.php');
        self::assertStringContainsString("'[user:][name:][scopes:][days:][output:]'", $create);
        self::assertStringContainsString('expMcpTokenAdmin::create(', $create);
        self::assertStringContainsString('expMcpTokenAdmin::writeTokenFile(', $create);
        self::assertStringContainsString("'transport' => 'cli'", $create);
        self::assertStringContainsString("'os_user' => get_current_user()", $create);
        $list = self::read('token_list.php');
        self::assertStringContainsString("'[user:][json]'", $list);
        self::assertStringContainsString('expMcpTokenAdmin::present(', $list);
        self::assertStringNotContainsString('hash', strtolower(preg_replace('/^\s*\*.*$/m', '', $list)));
        $revoke = self::read('token_revoke.php');
        self::assertStringContainsString("'[prefix:]'", $revoke);
        self::assertStringContainsString('expMcpTokenAdmin::revoke(', $revoke);
        $rotate = self::read('token_rotate.php');
        self::assertStringContainsString("'[prefix:][output:]'", $rotate);
        self::assertStringContainsString('expMcpTokenAdmin::rotate(', $rotate);
        self::assertStringContainsString('expMcpTokenAdmin::writeTokenFile(', $rotate);
        foreach (['token_revoke.php' => $revoke, 'token_rotate.php' => $rotate] as $name => $text) {
            self::assertStringContainsString('fetchByPrefix(', $text, $name);
            self::assertStringContainsString("'transport' => 'cli'", $text, $name);
            self::assertStringContainsString("'os_user' => get_current_user()", $text, $name);
            self::assertStringContainsString('expMcpTokenAdmin::SCOPE_ANY, 0', $text, $name);
        }
    }

    public function testUnknownPrefixFails(): void
    {
        foreach (['token_revoke.php', 'token_rotate.php'] as $name) {
            $text = self::read($name);
            self::assertSame(1, preg_match('/if \( !is_array\( \$row \) \)\n\{\n(.*?)\n\}/s', $text, $m), $name);
            self::assertStringContainsString("'FAIL there is no token with prefix", $m[1], $name);
            self::assertStringContainsString('$script->shutdown( 1 );', $m[1], $name);
        }
    }

    public function testRotatedTokenPrintedOnlyWithoutOutput(): void
    {
        $text = self::read('token_rotate.php');
        self::assertSame(1, substr_count($text, "\$answer['token']"));
        $uses = array_values(preg_grep('/\$token\b/', explode("\n", $text)));
        self::assertCount(3, $uses, implode("\n", $uses));
        self::assertStringContainsString("if ( \$output === '' )\n{\n    \$cli->output( \$token );\n}", $text);
        self::assertStringContainsString('expMcpTokenAdmin::writeTokenFile( $output, $token )', $text);
        self::assertDoesNotMatchRegularExpression('/\b(echo|print|printf|var_dump|print_r)\b/', $text);
    }

    public function testTokenPrintedOnlyWithoutOutput(): void
    {
        $text = self::read('token_create.php');
        // The full token is read once and used in exactly two places: the file or the one line.
        self::assertSame(1, substr_count($text, "\$answer['token']"));
        $uses = array_values(preg_grep('/\$token\b/', explode("\n", $text)));
        self::assertCount(3, $uses, implode("\n", $uses));
        self::assertStringContainsString("\$token = (string) \$answer['token'];", $uses[0]);
        self::assertStringContainsString("if ( \$output === '' )\n{\n    \$cli->output( \$token );\n}", $text);
        self::assertStringContainsString('expMcpTokenAdmin::writeTokenFile( $output, $token )', $text);
        self::assertDoesNotMatchRegularExpression('/\b(echo|print|printf|var_dump|print_r)\b/', $text);
    }
}
