<?php
/**
 * Fakes for the version paths of exp_content_meta_write: an object that
 * lists its versions, versions that record their removal in
 * ExpMcpFakeKernel::$log, and transactions that only log.
 */

declare(strict_types=1);

require_once __DIR__ . '/EzContentStubs.php';

if (!class_exists('eZContentObjectVersion', false)) {
    class eZContentObjectVersion
    {
        use ExpMcpFakeAttributes;

        public const STATUS_DRAFT          = 0;
        public const STATUS_PUBLISHED      = 1;
        public const STATUS_PENDING        = 2;
        public const STATUS_ARCHIVED       = 3;
        public const STATUS_REJECTED       = 4;
        public const STATUS_INTERNAL_DRAFT = 5;
        public const STATUS_QUEUED         = 7;

        public function __construct(array $row)
        {
            $this->row = $row;
        }

        public function canVersionRemove()
        {
            return $this->row['can_remove'] ?? true;
        }

        public function removeThis()
        {
            if (!empty($this->row['fails'])) {
                throw new RuntimeException('deadlock');
            }
            ExpMcpFakeKernel::$log[] = 'kernel:removeThis(' . (int)$this->row['version'] . ')';
        }
    }
}

/** Transactions that only log; handed to the tool by its database() method, never as a global eZDB. */
final class ExpMcpFakeMetaDb
{
    public function begin()
    {
        ExpMcpFakeKernel::$log[] = 'db:begin';
    }

    public function commit()
    {
        ExpMcpFakeKernel::$log[] = 'db:commit';
    }

    public function rollback()
    {
        ExpMcpFakeKernel::$log[] = 'db:rollback';
    }
}

/** An object whose versions() answers as the kernel's does with a status condition. */
final class ExpMcpFakeVersionedObject extends eZContentObject
{
    /** @var list<eZContentObjectVersion> */
    public array $versionList = [];

    /** sync() throws this, e.g. a unique-key violation; null writes. */
    public ?Throwable $syncFails = null;

    /** Runs before sync() throws $syncFails (what another process did meanwhile). */
    public ?Closure $onSyncFail = null;

    /** sync() stores this value instead of the given one (a write that did not stick); null stores the given one. */
    public ?string $syncStores = null;

    public function sync($fieldFilters = null)
    {
        if ($this->syncFails !== null) {
            if ($this->onSyncFail !== null) {
                ($this->onSyncFail)();
            }
            throw $this->syncFails;
        }
        ExpMcpFakeKernel::$log[] = 'kernel:sync';
        ExpMcpFakeKernel::$objects[(int)$this->row['id']]['remote_id'] = $this->syncStores ?? $this->row['remote_id'];
    }

    public function versions($asObject = true, $parameters = [])
    {
        $status = $parameters['conditions']['status'] ?? null;

        return array_values(array_filter(
            $this->versionList,
            static fn(eZContentObjectVersion $v): bool => $status === null || (int)$v->attribute('status') === (int)$status
        ));
    }
}
