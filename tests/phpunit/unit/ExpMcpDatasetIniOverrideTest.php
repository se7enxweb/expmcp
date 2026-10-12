<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * INI override proposal of a remap import.
 */
final class ExpMcpDatasetIniOverrideTest extends TestCase
{
    private function refs(): array
    {
        return [
            'refs' => [
                ['node_id' => 600, 'origin' => 'content.ini/NodeSettings/RootNode@site'],
                ['node_id' => 603, 'origin' => 'override.ini/full_article/Match[node]@site'],
                ['node_id' => 601, 'origin' => 'site.ini/SiteSettings/IndexPage@site', 'kind' => 'path'],
                ['node_id' => 2, 'origin' => 'content.ini/NodeSettings/MediaRootNode@site'],
                ['node_id' => 600, 'origin' => 'menu.ini/MenuContentSettings/TopIdentifierList@site_admin'],
                ['node_id' => 601, 'origin' => 'menu.ini/MenuContentSettings/TopIdentifierList@site_admin'],
                ['node_id' => 604, 'origin' => 'content.ini/NodeSettings/UserRootNode@site'],
                ['node_id' => 600, 'origin' => 'not an origin'],
            ],
            'unresolved' => [['origin' => 'site.ini/SiteSettings/DefaultPage@site', 'kind' => 'url-alias']],
        ];
    }

    public function testRemapProposal(): void
    {
        $remap = new expMcpDatasetRemap(['node' => [600 => 60, 601 => 61, 603 => 63, 604 => 604]], 'remap');
        $out = (new expMcpDatasetIniOverride($this->refs(), $remap))->build();

        self::assertSame(['settings/siteaccess/site/content.ini.append.php',
                          'settings/siteaccess/site/override.ini.append.php',
                          'settings/siteaccess/site/site.ini.append.php',
                          'settings/siteaccess/site_admin/menu.ini.append.php'], array_keys($out['files']));

        $content = $out['files']['settings/siteaccess/site/content.ini.append.php'];
        self::assertStringContainsString("[NodeSettings]\n# was node 600\nRootNode=60\n", $content);
        self::assertStringContainsString('# MediaRootNode: node 2 is not part of the import; check this value by hand', $content);
        self::assertStringNotContainsString('MediaRootNode=', $content);
        self::assertStringNotContainsString('UserRootNode', $content, 'an unchanged id produces no line');
        self::assertStringStartsWith("# settings/siteaccess/site/content.ini.append.php\n<?php /* #?ini charset=\"utf-8\"?\n", $content);
        self::assertStringEndsWith("*/ ?>\n", $content);

        self::assertStringContainsString("[full_article]\n# was node 603\nMatch[node]=63\n", $out['files']['settings/siteaccess/site/override.ini.append.php']);
        self::assertStringContainsString('IndexPage=/content/view/full/61', $out['files']['settings/siteaccess/site/site.ini.append.php']);

        $menu = $out['files']['settings/siteaccess/site_admin/menu.ini.append.php'];
        self::assertStringContainsString('# TopIdentifierList holds several node ids; adapt the value by hand:', $menu);
        self::assertStringContainsString('#   node 600 is now 60', $menu);
        self::assertStringNotContainsString("\nTopIdentifierList=", $menu);

        self::assertSame(5, $out['changed']);
        self::assertSame(1, $out['unchanged']);
        self::assertSame([['origin' => 'content.ini/NodeSettings/MediaRootNode@site', 'node_id' => 2]], $out['unmapped']);
        self::assertSame(['not an origin'], $out['invalid']);
        self::assertSame($this->refs()['unresolved'], $out['unresolved']);
        self::assertSame(implode("\n", $out['files']), $out['text']);
    }

    public function testPreserveProposesNothing(): void
    {
        $out = (new expMcpDatasetIniOverride($this->refs(), new expMcpDatasetRemap([], 'preserve')))->build();
        self::assertSame('', $out['text']);
        self::assertSame([], $out['files']);
        self::assertSame(0, $out['changed']);
        self::assertSame(7, $out['unchanged']);
    }

    public function testParseOrigin(): void
    {
        self::assertSame(['file' => 'override.ini', 'section' => 'full_article', 'key' => 'Match[parent_node]', 'siteaccess' => 'site'],
                         expMcpDatasetIniOverride::parseOrigin('override.ini/full_article/Match[parent_node]@site'));
        self::assertNull(expMcpDatasetIniOverride::parseOrigin('content.ini/NodeSettings/RootNode'));
        self::assertNull(expMcpDatasetIniOverride::parseOrigin('../x.ini/A/B@site'));
    }

    public function testEmptyRefs(): void
    {
        $out = (new expMcpDatasetIniOverride([], new expMcpDatasetRemap([], 'remap')))->build();
        self::assertSame('', $out['text']);
        self::assertSame([], $out['unresolved']);
    }
}
