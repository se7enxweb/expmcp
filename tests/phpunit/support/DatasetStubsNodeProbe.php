<?php
/**
 * Fake for the node/object agreement check of the dataset preflight. Own
 * name, no kernel class.
 */

declare(strict_types=1);

require_once __DIR__ . '/DatasetStubsImportCore.php';

if (!class_exists('expMcpDatasetFix1NodeProbe', false)) {
    /**
     * A target probe that also knows which object each node holds; every
     * other answer comes from the plain fake it wraps.
     */
    final class expMcpDatasetFix1NodeProbe implements expMcpDatasetTargetProbe, expMcpDatasetNodeObjectProbe
    {
        /** @param array<int, int> $nodeObjects node id => contentobject_id */
        public function __construct(public expMcpDatasetImportFakeProbe $base, public array $nodeObjects = [])
        {
        }

        public function databaseType()
        {
            return $this->base->databaseType();
        }

        public function keysById($kind, array $ids)
        {
            return $this->base->keysById($kind, $ids);
        }

        public function idsByKey($kind, array $keys)
        {
            return $this->base->idsByKey($kind, $keys);
        }

        public function objectCountExcluding(array $ids)
        {
            return $this->base->objectCountExcluding($ids);
        }

        public function languages()
        {
            return $this->base->languages();
        }

        public function missingDatatypes(array $datatypes)
        {
            return $this->base->missingDatatypes($datatypes);
        }

        public function activeTriggers()
        {
            return $this->base->activeTriggers();
        }

        public function freeBytes()
        {
            return $this->base->freeBytes();
        }

        public function nodeObjects(array $nodeIds)
        {
            return array_intersect_key($this->nodeObjects, array_flip($nodeIds));
        }
    }
}
