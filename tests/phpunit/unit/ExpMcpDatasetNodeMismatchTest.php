<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__) . '/support/DatasetStubsImportSteps.php';
require_once dirname(__DIR__) . '/support/DatasetStubsNodeProbe.php';

/**
 * A package node that matches a target node holding another object (node 2
 * is object 242 in the source, object 1 in a cleandata target): the step
 * warns and never re-points, the preflight refuses outside the kernel nodes.
 */
final class ExpMcpDatasetNodeMismatchTest extends TestCase
{
    public function testHelperReportsTheIdsOfADifferingObject(): void
    {
        $info = expMcpDatasetStepTree::nodeObjectMismatch(
            ['node_id' => 2, 'contentobject_id' => 242],
            ['id' => 242, 'remote_id' => 'pkg-242'],
            1,
            242
        );
        self::assertSame(['node_id' => 2, 'package_object_id' => 242, 'remote_id' => 'pkg-242', 'target_object_id' => 1], $info);
    }

    public function testHelperIsSilentWhenTheObjectAgrees(): void
    {
        self::assertNull(expMcpDatasetStepTree::nodeObjectMismatch(['node_id' => 2], ['id' => 242, 'remote_id' => 'x'], 242, 242));
    }

    public function testHelperReportsANodeWhoseObjectDoesNotExistInTheTarget(): void
    {
        $info = expMcpDatasetStepTree::nodeObjectMismatch(['node_id' => 9], ['id' => 90, 'remote_id' => 'x'], 7, null);
        self::assertSame(7, $info['target_object_id']);
    }

    public function testStepResultCarriesTheWarning(): void
    {
        $result = new expMcpDatasetStepResult(3, 'tree');
        $info = expMcpDatasetStepTree::nodeObjectMismatch(['node_id' => 2], ['id' => 242, 'remote_id' => 'x'], 1, 242);
        $result->warn('node-object-mismatch', 'm', $info);
        self::assertSame('node-object-mismatch', $result->warnings()[0]['code']);
        self::assertSame(1, $result->warnings()[0]['context']['target_object_id']);
    }

    private function inventory(int $nodeId, int $objectId): array
    {
        return [
            'objects' => [],
            'nodes'   => [$nodeId => ['remote_id' => "n{$nodeId}", 'parent_node_id' => 1, 'contentobject_id' => $objectId]],
        ];
    }

    private function probe(int $nodeId, int $targetObject): expMcpDatasetFix1NodeProbe
    {
        $base = new expMcpDatasetImportFakeProbe();
        $base->records = ['node' => [$nodeId => "n{$nodeId}"]];
        return new expMcpDatasetFix1NodeProbe($base, [$nodeId => $targetObject]);
    }

    public function testPreserveRefusesAForeignNodeHoldingAnotherObject(): void
    {
        $result = (new expMcpDatasetPreflight($this->probe(300, 55)))->check($this->inventory(300, 242));
        self::assertFalse($result['ok']);
        $error = $result['errors'][0];
        self::assertSame('node-object-mismatch', $error['code']);
        self::assertSame([['node_id' => 300, 'package_object_id' => 242, 'target_object_id' => 55]], $error['nodes']);
    }

    public function testPreserveWarnsForAKernelDefaultNode(): void
    {
        $result = (new expMcpDatasetPreflight($this->probe(2, 1)))->check($this->inventory(2, 242));
        self::assertTrue($result['ok'], json_encode($result['errors']));
        self::assertSame('node-object-mismatch', $result['warnings'][0]['code']);
        self::assertSame(1, $result['warnings'][0]['nodes'][0]['target_object_id']);
    }

    public function testAgreeingNodeAndRemapAreSilent(): void
    {
        $same = (new expMcpDatasetPreflight($this->probe(300, 242)))->check($this->inventory(300, 242));
        self::assertSame([], $same['errors']);
        self::assertSame([], $same['warnings']);
        $remap = (new expMcpDatasetPreflight($this->probe(300, 55)))->check($this->inventory(300, 242), ['mode' => 'remap']);
        self::assertNotContains('node-object-mismatch', array_column($remap['errors'], 'code'));
    }
}
