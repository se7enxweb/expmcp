<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetrulefile.php';
require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetiniresolver.php';

final class ExpMcpDatasetIniResolverTest extends TestCase
{
    /** @param array<string, array<string, array<string, array<string, mixed>>>> $perSiteAccess */
    private function provider(array $perSiteAccess): callable
    {
        return static fn(string $sa, string $file) => new ExpMcpDatasetFakeIni($perSiteAccess[$sa][$file] ?? []);
    }

    public function testScalarsPathsArraysAndHashesAreExtracted(): void
    {
        self::assertSame([42], expMcpDatasetIniResolver::extractIds('42'));
        self::assertSame([7], expMcpDatasetIniResolver::extractIds('/content/view/full/7'));
        self::assertSame([7], expMcpDatasetIniResolver::extractIds('content/view/full/7/'));
        self::assertSame([1, 2, 3], expMcpDatasetIniResolver::extractIds(['1', '/content/view/full/2', 3]));
        self::assertSame([9], expMcpDatasetIniResolver::extractIds(['Node' => '9', 'Title' => 'x', 'Class' => '5']));
        self::assertSame([4], expMcpDatasetIniResolver::extractIds(['node_id' => 4]));
        self::assertSame([], expMcpDatasetIniResolver::extractIds(['', '0', null]));
    }

    public function testResolvesPerSiteAccessWithOrigin(): void
    {
        $resolver = new expMcpDatasetIniResolver(
            ['content.ini/NodeSettings/RootNode', 'x.ini/Page/Start'],
            ['site', 'site_admin'],
            false,
            $this->provider([
                'site'       => ['content.ini' => ['NodeSettings' => ['RootNode' => '2']], 'x.ini' => ['Page' => ['Start' => '/content/view/full/60']]],
                'site_admin' => ['content.ini' => ['NodeSettings' => ['RootNode' => '2']]],
            ])
        );
        $result = $resolver->resolve();
        self::assertSame([2, 60], $result['node_ids']);
        self::assertContains(
            ['node_id' => 60, 'origin' => 'x.ini/Page/Start@site', 'kind' => 'path'],
            $result['refs']
        );
        self::assertContains(['node_id' => 2, 'origin' => 'content.ini/NodeSettings/RootNode@site_admin'], $result['refs']);
        self::assertSame(['x.ini/Page/Start@site_admin is not set'], $result['warnings']);
    }

    public function testUrlFormRefsCarryKindPathAndPlainIdsDoNot(): void
    {
        $resolver = new expMcpDatasetIniResolver(
            ['x.ini/Page/Start', 'x.ini/Page/Root'], ['site'], false,
            $this->provider(['site' => ['x.ini' => ['Page' => ['Start' => 'content/view/full/60/', 'Root' => '2']]]])
        );
        $refs = $resolver->resolve()['refs'];
        self::assertSame([
            ['node_id' => 60, 'origin' => 'x.ini/Page/Start@site', 'kind' => 'path'],
            ['node_id' => 2, 'origin' => 'x.ini/Page/Root@site'],
        ], $refs);
    }

    public function testResolverOutputRoundTripsThroughTheOverrideInTheSameForm(): void
    {
        require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetremap.php';
        require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetinioverride.php';
        $resolver = new expMcpDatasetIniResolver(
            ['x.ini/Page/Start'], ['site'], false,
            $this->provider(['site' => ['x.ini' => ['Page' => ['Start' => '/content/view/full/60']]]])
        );
        $remap = new expMcpDatasetRemap(['node' => [60 => 160]], 'remap');
        $out = (new expMcpDatasetIniOverride($resolver->resolve(), $remap))->build();
        self::assertStringContainsString("Start=/content/view/full/160\n", $out['files']['settings/siteaccess/site/x.ini.append.php']);
    }

    public function testUrlAliasValuesAreReportedAsUnresolved(): void
    {
        $resolver = new expMcpDatasetIniResolver(
            ['x.ini/Page/Index'], ['site'], false,
            $this->provider(['site' => ['x.ini' => ['Page' => ['Index' => '/products/list']]]])
        );
        $result = $resolver->resolve();
        self::assertSame([], $result['node_ids']);
        self::assertSame([['origin' => 'x.ini/Page/Index@site', 'kind' => 'url-alias']], $result['unresolved']);
        self::assertStringNotContainsString('products', json_encode($result));
    }

    public function testOverrideMatchesAreReadWhenEnabled(): void
    {
        $override = ['override.ini' => [
            'Block1' => ['Match' => ['node' => '44', 'class' => 'folder']],
            'Block2' => ['Match' => ['parent_node' => '50']],
            'Block3' => ['Match' => ['class' => 'article']],
            'Block4' => ['Source' => 'x.tpl'],
        ]];
        $on  = new expMcpDatasetIniResolver([], ['site'], true, $this->provider(['site' => $override]));
        $off = new expMcpDatasetIniResolver([], ['site'], false, $this->provider(['site' => $override]));
        $result = $on->resolve();
        self::assertSame([44, 50], $result['node_ids']);
        self::assertSame('override.ini/Block1/Match[node]@site', $result['refs'][0]['origin']);
        self::assertSame([], $off->resolve()['node_ids']);
    }

    public function testProviderFailureBecomesAWarning(): void
    {
        $resolver = new expMcpDatasetIniResolver(['a.ini/S/K'], ['site'], true, static function (): never {
            throw new RuntimeException('secret detail');
        });
        $result = $resolver->resolve();
        self::assertSame([], $result['node_ids']);
        self::assertCount(2, $result['warnings']);
        self::assertStringNotContainsString('secret detail', implode(' ', $result['warnings']));
    }

    public function testBuiltFromRuleFile(): void
    {
        $rules = expMcpDatasetRuleFile::fromString(
            "[Seeds]\nIniKey[]=content.ini/NodeSettings/RootNode\nSiteAccessList[]=site\nOverrideMatches=disabled"
        );
        self::assertSame([], $rules->errors());
        $resolver = expMcpDatasetIniResolver::fromRuleFile(
            $rules,
            $this->provider(['site' => ['content.ini' => ['NodeSettings' => ['RootNode' => '2']]]])
        );
        self::assertSame([2], $resolver->resolve()['node_ids']);
    }

    public function testMalformedKeyIsAWarning(): void
    {
        $result = (new expMcpDatasetIniResolver(['nonsense'], ['site'], false, $this->provider([])))->resolve();
        self::assertSame(["'nonsense' is not file.ini/Section/Key"], $result['warnings']);
    }
}
