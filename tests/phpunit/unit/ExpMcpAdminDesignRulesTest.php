<?php
/**
 * The admin pages of the expmcp extension (Setup > MCP: dashboard, tools, console, log, settings, self-test, dataset
 * export) against the administration's styling rules (doc/bc/6.0/admin4-styling.md), on the files alone; no
 * database, no kernel.
 *
 * - The templates carry no <style> block, no style="" attribute and no inline <script> body (template comments
 *   {* ... *} are not read), use the shared .a4-* components and the module prefix .a4-mcp-*, never the old private
 *   exp-mcp-* classes, and do not load their files with ezcss_require()/ezscript_require().
 * - expmcp.css and expmcp.js are loaded through design.ini [StylesheetSettings] BackendCSSFileList[] and
 *   [JavaScriptSettings] BackendJavaScriptList[], so the packer bundles them.
 * - expmcp.css takes colours, radii, fonts and font sizes from the --a4-* tokens only (system colours inside a
 *   forced-colors block aside), defines no custom property of its own and scopes every rule to an .a4-mcp- class.
 *   Every --a4-* token it uses exists in components.css.
 * - expmcp.js writes no inline style.
 * - The left menu: the views are in the Setup navigation part, so their left menu is the kernel's Setup menu, whose
 *   admin4 template ends with parts/left_width_control.tpl; the MCP link stands in the group "ai" of that menu, not
 *   under "More"; no admin4 menu template of the extension leaves the width switch out.
 * - Every string the templates translate is in the eng-US and ger-DE translations of the extension.
 *
 * The same checks as tests/tests/extension/expmcp/ExpMcpAdminStylingTest.php of the Exponential root, from inside the
 * extension; the checks that read the kernel (components.css, the Setup menu) are skipped when the extension does not
 * sit in an installation.
 *
 * Run: vendor/bin/phpunit --no-coverage --bootstrap extension/expmcp/tests/phpunit/bootstrap.php extension/expmcp/tests/phpunit/unit/ExpMcpAdminDesignRulesTest.php
 *
 * @copyright Copyright (C) 1998 - 2026 7x & Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package tests
 */

final class ExpMcpAdminDesignRulesTest extends PHPUnit\Framework\TestCase
{
    /**
     * Named colours a stylesheet could write instead of a token (the common ones; hex, rgb() and hsl() are caught apart)
     */
    const NAMED_COLOURS = array( 'white', 'black', 'red', 'green', 'blue', 'orange', 'gray', 'grey', 'silver', 'yellow', 'navy', 'maroon', 'purple', 'teal' );

    private $root;
    private $ext;

    protected function setUp(): void
    {
        $this->root = ExpMcpInstallation::root() ?? dirname( __DIR__, 5 );
        $this->ext = dirname( __DIR__, 3 );
        if ( !is_dir( $this->ext . '/design' ) )
        {
            $this->markTestSkipped( 'The expmcp extension is not installed.' );
        }
    }

    private function templates()
    {
        $files = array();
        foreach ( (array)glob( $this->ext . '/design/*/{templates,override/templates}', GLOB_BRACE | GLOB_ONLYDIR ) as $dir )
        {
            $it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
            foreach ( $it as $file )
            {
                if ( substr( $file->getFilename(), -4 ) === '.tpl' )
                {
                    $files[] = $file->getPathname();
                }
            }
        }
        sort( $files );
        $this->assertNotEmpty( $files, 'no template found in extension/expmcp/design' );
        return $files;
    }

    private function source( $file )
    {
        return preg_replace( '/\{\*.*?\*\}/s', '', file_get_contents( $file ) );
    }

    private function rel( $file )
    {
        return strpos( $file, $this->ext ) === 0 ? 'expmcp' . substr( $file, strlen( $this->ext ) ) : substr( $file, strlen( $this->root ) + 1 );
    }

    public function testTemplatesHaveNoInlineCssOrScript()
    {
        foreach ( $this->templates() as $file )
        {
            $src = $this->source( $file );
            $this->assertDoesNotMatchRegularExpression( '/<style\b/i', $src, $this->rel( $file ) . ' has a <style> block' );
            $this->assertDoesNotMatchRegularExpression( '/\sstyle\s*=/i', $src, $this->rel( $file ) . ' has a style="" attribute' );
            $this->assertSame( 0, preg_match_all( '/<script\b(?![^>]*\bsrc=)[^>]*>\s*\S/i', $src ), $this->rel( $file ) . ' has an inline <script> body' );
            $this->assertDoesNotMatchRegularExpression( '/ezcss_require|ezscript_require/', $src, $this->rel( $file ) . ' loads its files itself; they go through design.ini' );
        }
    }

    public function testTemplatesUseTheSharedComponentsAndOnePrefix()
    {
        $page = 0;
        foreach ( $this->templates() as $file )
        {
            $src = $this->source( $file );
            $this->assertSame( 0, preg_match_all( '/(?<![\w-])exp-mcp-[a-z0-9-]+/', $src, $m ), $this->rel( $file ) . ' still uses private classes: ' . implode( ' ', array_unique( $m[0] ) ) );
            preg_match_all( '/class="([^"]*)"/', $src, $classes );
            foreach ( $classes[1] as $value )
            {
                $value = preg_replace( '/\{[^}]*\}/', ' ', $value );
                foreach ( preg_split( '/\s+/', trim( $value ) ) as $class )
                {
                    if ( $class === '' || strpos( $class, 'is-' ) === 0 || strpos( $class, 'a4-' ) === 0 )
                    {
                        continue;
                    }
                    // the frame classes of the classic admin design and the current tab of .a4-tabs
                    $this->assertContains( $class, array( 'context-block', 'box-header', 'box-ml', 'box-bc', 'box-content', 'context-title', 'current' ), $this->rel( $file ) . ': class "' . $class . '" is neither a component (.a4-*) nor a state (.is-*)' );
                }
            }
            $page += substr_count( $src, 'a4-page a4-mcp-page' );
        }
        $this->assertSame( 1, $page, 'the page scope (.a4-page .a4-mcp-page) is opened once, in mcp/parts/header.tpl' );
    }

    public function testFilesAreLoadedThroughDesignIni()
    {
        $ini = file_get_contents( $this->ext . '/settings/design.ini.append.php' );
        $this->assertMatchesRegularExpression( '/^\[StylesheetSettings\](?:(?!^\[)[\s\S])*^BackendCSSFileList\[\]=expmcp\.css\s*$/m', $ini );
        $this->assertMatchesRegularExpression( '/^\[JavaScriptSettings\](?:(?!^\[)[\s\S])*^BackendJavaScriptList\[\]=expmcp\.js\s*$/m', $ini );
        $this->assertFileExists( $this->ext . '/design/admin/stylesheets/expmcp.css' );
        $this->assertFileExists( $this->ext . '/design/admin/javascript/expmcp.js' );
    }

    public function testStylesheetTakesOnlyTokens()
    {
        $tokens = $this->componentTokens();
        foreach ( (array)glob( $this->ext . '/design/*/stylesheets/*.css' ) as $file )
        {
            $css = preg_replace( '#/\*.*?\*/#s', '', file_get_contents( $file ) );
            // system colours are the point of a forced-colors block
            $css = preg_replace( '/@media\s*\(forced-colors:\s*active\)\s*\{(?:[^{}]*\{[^{}]*\})*[^{}]*\}/', '', $css );
            $name = $this->rel( $file );
            $this->assertDoesNotMatchRegularExpression( '/#[0-9a-f]{3,8}\b/i', $css, $name . ' has a hex colour' );
            $this->assertDoesNotMatchRegularExpression( '/\b(rgba?|hsla?)\(/i', $css, $name . ' has an rgb()/hsl() colour' );
            $this->assertDoesNotMatchRegularExpression( '/:\s*[^;{}]*\b(' . implode( '|', self::NAMED_COLOURS ) . ')\b/i', $css, $name . ' has a named colour' );
            $this->assertDoesNotMatchRegularExpression( '/(^|[;{\s])--[\w-]+\s*:/', $css, $name . ' defines a custom property of its own' );
            preg_match_all( '/border-radius\s*:\s*([^;}]+)/', $css, $m );
            foreach ( $m[1] as $value )
            {
                $this->assertMatchesRegularExpression( '/^(var\(--a4-radius-s\)|0|50%)$/', trim( $value ), $name . ': radius ' . $value );
            }
            preg_match_all( '/font-size\s*:\s*([^;}]+)/', $css, $m );
            foreach ( $m[1] as $value )
            {
                $this->assertMatchesRegularExpression( '/^var\(--a4-text-[\w-]+\)$/', trim( $value ), $name . ': font size ' . $value );
            }
            preg_match_all( '/font-family\s*:\s*([^;}]+)/', $css, $m );
            foreach ( $m[1] as $value )
            {
                $this->assertMatchesRegularExpression( '/^var\(--a4-(mono|font)\)$/', trim( $value ), $name . ': font family ' . $value );
            }
            preg_match_all( '/var\((--[\w-]+)/', $css, $m );
            foreach ( array_unique( $m[1] ) as $token )
            {
                $this->assertTrue( $tokens === null || in_array( $token, $tokens, true ), $name . ' uses ' . $token . ', which components.css does not define' );
            }
            // every rule is scoped to the module (selectors of the rules outside @-blocks and inside @media/@container)
            preg_match_all( '/(?:^|[}])\s*([^{}@]+)\{/', preg_replace( '/@(media|container)[^{]*\{/', '}', $css ), $sel );
            $this->assertNotEmpty( $sel[1] );
            foreach ( $sel[1] as $selector )
            {
                foreach ( preg_split( '/,(?![^(]*\))/', $selector ) as $one )
                {
                    $this->assertStringContainsString( '.a4-mcp-', $one, $name . ': selector "' . trim( $one ) . '" is not scoped to .a4-mcp-' );
                }
            }
        }
    }

    public function testScriptWritesNoInlineStyle()
    {
        $js = file_get_contents( $this->ext . '/design/admin/javascript/expmcp.js' );
        $this->assertDoesNotMatchRegularExpression( '/\.style\.|setAttribute\(\s*[\'"]style/', $js );
    }

    public function testLeftMenuIsTheSetupMenuWithItsWidthSwitch()
    {
        $module = file_get_contents( $this->ext . '/modules/mcp/module.php' );
        preg_match_all( "/'default_navigation_part'\s*=>\s*'([^']+)'/", $module, $m );
        $this->assertNotEmpty( $m[1] );
        $this->assertSame( array( 'ezsetupnavigationpart' ), array_values( array_unique( $m[1] ) ), 'every view of mcp is in the Setup navigation part' );

        // the kernel's Setup menu, when the extension sits in an installation
        $menu = $this->root . '/design/admin4/templates/parts/setup/menu.tpl';
        if ( is_file( $menu ) )
        {
            $this->assertStringContainsString( "design:parts/left_width_control.tpl", file_get_contents( $menu ) );
        }
        foreach ( (array)glob( $this->ext . '/design/admin4*/templates/parts/*/menu.tpl' ) as $own )
        {
            $this->assertStringContainsString( "design:parts/left_width_control.tpl", file_get_contents( $own ), $this->rel( $own ) );
        }

        $ini = file_get_contents( $this->ext . '/settings/menu.ini.append.php' );
        $this->assertMatchesRegularExpression( '/^\[Leftmenu_setup\](?:(?!^\[)[\s\S])*^GroupLinks_ai\[\]=mcp\s*$/m', $ini, 'the MCP link stands in the group "ai" of the Setup menu' );
        if ( is_file( $this->root . '/settings/menu.ini' ) )
        {
            $this->assertMatchesRegularExpression( '/^Groups\[\]=ai\s*$/m', file_get_contents( $this->root . '/settings/menu.ini' ), 'the Setup menu has the group "ai"' );
        }
    }

    public function testEveryTemplateStringIsTranslated()
    {
        $sources = array();
        foreach ( $this->templates() as $file )
        {
            preg_match_all( "/'((?:[^'\\\\]|\\\\.)*)'\|i18n\(\s*'([^']+)'/", $this->source( $file ), $m, PREG_SET_ORDER );
            foreach ( $m as $hit )
            {
                $sources[$hit[2] . "\0" . stripslashes( $hit[1] )] = true;
            }
        }
        $this->assertNotEmpty( $sources );
        foreach ( array( 'eng-US', 'ger-DE' ) as $locale )
        {
            $known = array();
            $xml = simplexml_load_file( $this->ext . '/translations/' . $locale . '/translation.ts' );
            $this->assertNotFalse( $xml, $locale );
            foreach ( $xml->context as $context )
            {
                foreach ( $context->message as $message )
                {
                    $known[(string)$context->name . "\0" . (string)$message->source] = true;
                }
            }
            $missing = array();
            foreach ( array_keys( $sources ) as $key )
            {
                if ( !isset( $known[$key] ) )
                {
                    $missing[] = str_replace( "\0", ': ', $key );
                }
            }
            $this->assertSame( array(), $missing, $locale . ' lacks strings' );
        }
    }

    private function componentTokens()
    {
        $file = $this->root . '/design/admin4/stylesheets/components.css';
        if ( !is_file( $file ) )
        {
            return null;
        }
        $css = file_get_contents( $file );
        preg_match_all( '/(--a4-[\w-]+)\s*:/', $css, $m );
        return array_values( array_unique( $m[1] ) );
    }
}
