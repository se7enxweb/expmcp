<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Old -> new id translation of a dataset import.
 */
final class ExpMcpDatasetRemapTest extends TestCase
{
    private function remap(): expMcpDatasetRemap
    {
        return new expMcpDatasetRemap([
            'node'    => [600 => 60, 601 => 61],
            'object'  => [505 => 57],
            'class'   => [100 => 16],
            'section' => [6 => 7],
            'state'   => [3 => 5],
        ], 'remap');
    }

    public function testPreserveMapsEveryIdToItself(): void
    {
        $remap = new expMcpDatasetRemap(['node' => [600 => 600]], 'preserve');
        self::assertSame(600, $remap->id('node', 600));
        self::assertSame(99, $remap->id('node', 99));
        self::assertSame('/1/2/600/', $remap->pathString('/1/2/600/'));
        self::assertSame([], $remap->unmapped());
    }

    public function testRemapLooksUpAndKeepsUnmappedIdsVisibly(): void
    {
        $remap = $this->remap();
        self::assertSame(60, $remap->id('node', 600));
        self::assertNull($remap->id('node', 2));
        self::assertSame(2, $remap->idOrKeep('node', 2));
        self::assertSame(['node' => [2]], $remap->unmapped());
    }

    public function testUserIdsFallBackToTheObjectMap(): void
    {
        self::assertSame(57, $this->remap()->id('user', 505));
    }

    public function testPathStringIsMappedElementByElement(): void
    {
        $remap = $this->remap();
        self::assertSame('/1/2/60/61/', $remap->pathString('/1/2/600/601/'));
        self::assertSame(['node' => [1, 2]], $remap->unmapped());
        self::assertSame('not-a-path', $remap->pathString('not-a-path'));
    }

    public function testLimitationValuesByIdentifier(): void
    {
        $remap = $this->remap();
        self::assertSame('16', $remap->limitationValue('Class', '100'));
        self::assertSame('16', $remap->limitationValue('ParentClass', 100));
        self::assertSame('7', $remap->limitationValue('Section', '6'));
        self::assertSame('7', $remap->limitationValue('NewSection', '6'));
        self::assertSame('60', $remap->limitationValue('Node', '600'));
        self::assertSame('/1/2/60/', $remap->limitationValue('Subtree', '/1/2/600/'));
        self::assertSame('5', $remap->limitationValue('StateGroup_review', '3'));
        self::assertSame('5', $remap->limitationValue('NewState', '3'));
        self::assertSame('1', $remap->limitationValue('Owner', '1'));
        self::assertSame('ger-DE', $remap->limitationValue('Language', 'ger-DE'));
        self::assertSame('2582995467', $remap->limitationValue('SiteAccess', '2582995467'));
        self::assertNull(expMcpDatasetRemap::limitationKind('ParentDepth'));
        self::assertSame('state', expMcpDatasetRemap::limitationKind('StateGroup_ez_lock'));
    }

    public function testRowIdColumnsAreMapped(): void
    {
        $row = $this->remap()->row(['id' => 1, 'owner_id' => '505', 'node' => 600, 'empty' => null, 'zero' => 0],
                                   ['owner_id' => 'user', 'node' => 'node', 'empty' => 'object', 'zero' => 'object']);
        self::assertSame(['id' => 1, 'owner_id' => 57, 'node' => 60, 'empty' => null, 'zero' => 0], $row);
    }

    public function testRowRefusesNonNumericIdsAndUnknownKinds(): void
    {
        try {
            $this->remap()->row(['owner_id' => 'admin'], ['owner_id' => 'user']);
            self::fail('non-numeric id accepted');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('owner_id', $e->getMessage());
            self::assertStringNotContainsString('admin', $e->getMessage());
        }
        $this->expectException(InvalidArgumentException::class);
        $this->remap()->row(['x' => 1], ['x' => 'widget']);
    }

    public function testChangesListOnlyMovedIds(): void
    {
        $remap = new expMcpDatasetRemap(['node' => [2 => 2, 600 => 60]], 'remap');
        self::assertSame(['node' => [600 => 60]], $remap->changes());
        self::assertSame(['node' => [2 => 2, 600 => 60]], $remap->mapping());
    }

    public function testFromAllocatorTakesModeAndMapping(): void
    {
        $allocator = new expMcpDatasetIdAllocator('remap');
        $allocator->record('node', 600, 70);
        $remap = expMcpDatasetRemap::fromAllocator($allocator);
        self::assertSame('remap', $remap->mode());
        self::assertSame(70, $remap->id('node', 600));
    }

    public function testUnknownModeIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new expMcpDatasetRemap([], 'merge');
    }
}
