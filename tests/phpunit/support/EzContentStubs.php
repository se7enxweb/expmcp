<?php
/**
 * Fakes of the content kernel for the behaviour tests of the write tools:
 * nodes, objects, accounts and the operations that change them. A
 * fake mutation does not touch a database, it appends "kernel:<name>" to
 * ExpMcpFakeKernel::$log and updates ExpMcpFakeKernel::$nodes, so a test can
 * read both THAT a tool changed something and WHEN, relative to the
 * "guard:<name>" entries the recording guard (ExpMcpWriteToolTestCase)
 * appends to the same list.
 *
 * Only what the tools reach in the tested paths is reproduced; everything
 * else answers null, as eZPersistentObject::attribute() does for an unknown
 * name.
 */

declare(strict_types=1);

final class ExpMcpFakeKernel
{
    /** @var list<string> */
    public static array $log = [];

    /** @var array<int, array<string, mixed>> */
    public static array $nodes = [];

    /** @var array<int, array<string, mixed>> */
    public static array $objects = [];

    /** @var array<string, array<string, mixed>> */
    public static array $users = [];

    /** @var int[] Object ids passed to eZUser::setCurrentlyLoggedInUser(), in order. */
    public static array $loggedIn = [];

    public static int $trashCount = 0;

    /** @var array<int, array<string, mixed>> Trash rows by content object id. */
    public static array $trash = [];

    /** @var array<string, mixed> */
    public static array $removalInfo = [];

    public static function reset(): void
    {
        self::$log         = [];
        self::$nodes       = [];
        self::$objects     = [];
        self::$users       = [];
        self::$loggedIn    = [];
        self::$trashCount  = 0;
        self::$trash       = [];
        self::$removalInfo = [];
    }

    public static function node(int $id, int $parent, int $object, array $extra = []): void
    {
        self::$nodes[$id] = $extra + [
            'node_id'          => $id,
            'parent_node_id'   => $parent,
            'contentobject_id' => $object,
            'main_node_id'     => $id,
            'depth'            => 3,
            'name'             => 'Node ' . $id,
            'path_string'      => '/1/2/' . $id . '/',
            'path_array'       => [1, 2, $id],
            'children'         => 0,
            'subtree'          => 0,
        ];
        self::$objects[$object] ??= ['id' => $object, 'contentclass_id' => 7, 'class_identifier' => 'folder', 'main_node_id' => $id];
    }

    public static function mutated(): array
    {
        return array_values(array_filter(self::$log, static fn(string $entry): bool => str_starts_with($entry, 'kernel:')));
    }
}

/** attribute() as eZPersistentObject answers it. */
trait ExpMcpFakeAttributes
{
    /** @var array<string, mixed> */
    protected array $row = [];

    public function attribute($name, $noFunction = false)
    {
        return $this->row[$name] ?? null;
    }

    public function setAttribute($name, $value)
    {
        $this->row[$name] = $value;
    }
}

if (!class_exists('eZContentObjectTreeNode', false)) {
    class eZContentObjectTreeNode
    {
        use ExpMcpFakeAttributes;

        public function __construct(array $row)
        {
            $this->row = $row;
        }

        public static function fetch($id)
        {
            $row = ExpMcpFakeKernel::$nodes[(int)$id] ?? null;

            return $row === null ? null : new self($row);
        }

        public function attribute($name, $noFunction = false)
        {
            return match ($name) {
                'object' => $this->object(),
                'parent' => self::fetch((int)$this->row['parent_node_id']),
                default  => $this->row[$name] ?? null,
            };
        }

        public function object()
        {
            return eZContentObject::fetch((int)$this->row['contentobject_id']);
        }

        public function pathArray()
        {
            return $this->row['path_array'];
        }

        public function subTreeCount($params = [])
        {
            return $this->row['subtree'];
        }

        public function childrenCount($checkVisibility = true)
        {
            return $this->row['children'];
        }

        public function canMoveTo($classId)
        {
            return true;
        }

        public function canRemove()
        {
            return true;
        }

        public function canRemoveLocation()
        {
            return true;
        }

        public static function sortFieldName($id)
        {
            return 'path';
        }

        public static function subtreeRemovalInformation($ids)
        {
            return ExpMcpFakeKernel::$removalInfo;
        }

        public static function removeSubtrees($ids, $moveToTrash = true)
        {
            ExpMcpFakeKernel::$log[] = 'kernel:removeSubtrees';
        }
    }
}

if (!class_exists('eZContentObject', false)) {
    class eZContentObject
    {
        use ExpMcpFakeAttributes;

        public function __construct(array $row)
        {
            $this->row = $row;
        }

        public static function fetch($id)
        {
            $row = ExpMcpFakeKernel::$objects[(int)$id] ?? null;

            return $row === null ? null : new self($row);
        }

        public static function clearCache($ids = [])
        {
        }

        public function purge()
        {
            ExpMcpFakeKernel::$log[] = 'kernel:purge(' . (int)$this->row['id'] . ')';
            unset(ExpMcpFakeKernel::$objects[(int)$this->row['id']]);
        }

        public function checkAccess($function, $classId = false, $parentClassId = false, $returnAccessList = false, $language = false)
        {
            return 1;
        }

        /** Nodes (objects) or rows, like the kernel's assignedNodes( $asObject ). */
        public function assignedNodes($asObject = true)
        {
            $out = [];
            foreach (ExpMcpFakeKernel::$nodes as $row) {
                if ((int)$row['contentobject_id'] === (int)$this->row['id']) {
                    $out[] = $asObject ? new eZContentObjectTreeNode($row) : $row;
                }
            }

            return $out;
        }
    }
}

if (!class_exists('eZContentClass', false)) {
    class eZContentClass
    {
        use ExpMcpFakeAttributes;

        public static function fetch($id)
        {
            $class      = new self();
            $class->row = ['id' => (int)$id, 'identifier' => 'user'];

            return $class;
        }
    }
}

if (!class_exists('eZUser', false)) {
    class eZUser
    {
        use ExpMcpFakeAttributes;

        public const NO_SESSION_REGENERATE = 2;

        public function __construct(array $row = [])
        {
            $this->row = $row;
        }

        public static function fetchByName($login)
        {
            $row = ExpMcpFakeKernel::$users[(string)$login] ?? null;

            return $row === null ? null : new self($row);
        }

        public static function fetch($id)
        {
            foreach (ExpMcpFakeKernel::$users as $row) {
                if ((int)$row['contentobject_id'] === (int)$id) {
                    return new self($row);
                }
            }

            return null;
        }

        public static function purgeUserCacheByUserId($id)
        {
        }

        public static function setCurrentlyLoggedInUser($user, $id, $flags = 0)
        {
            ExpMcpFakeKernel::$loggedIn[] = (int)$id;
        }

        public static function currentUserID()
        {
            return ExpMcpFakeKernel::$loggedIn === [] ? 0 : end(ExpMcpFakeKernel::$loggedIn);
        }

        public function isEnabled()
        {
            return (bool)($this->row['enabled'] ?? true);
        }

        public function groups()
        {
            return $this->row['groups'] ?? [];
        }

        public function hasManageLocations()
        {
            return true;
        }

        public function hasAccessTo($module, $function)
        {
            return ['accessWord' => 'yes'];
        }
    }
}

if (!class_exists('eZOperationHandler', false)) {
    class eZOperationHandler
    {
        public static function operationIsAvailable($name)
        {
            return false;
        }

        public static function execute($module, $name, $params, $memento = null, $force = false)
        {
            throw new LogicException('The fake kernel has no operation handler.');
        }
    }
}

if (!class_exists('eZContentOperationCollection', false)) {
    class eZContentOperationCollection
    {
        public static function moveNode($nodeId, $objectId, $newParentId)
        {
            ExpMcpFakeKernel::$log[] = 'kernel:moveNode';
            ExpMcpFakeKernel::$nodes[(int)$nodeId]['parent_node_id'] = (int)$newParentId;

            return ['status' => true];
        }

        public static function swapNode($a, $b, $nodeIds)
        {
            ExpMcpFakeKernel::$log[] = 'kernel:swapNode';

            return ['status' => true];
        }

        public static function addAssignment($nodeId, $objectId, $parentIds)
        {
            ExpMcpFakeKernel::$log[] = 'kernel:addAssignment';
            foreach ($parentIds as $parent) {
                $id = max(array_keys(ExpMcpFakeKernel::$nodes)) + 1;
                ExpMcpFakeKernel::node($id, (int)$parent, (int)$objectId, ['main_node_id' => ExpMcpFakeKernel::$objects[(int)$objectId]['main_node_id']]);
            }

            return ['status' => true];
        }

        public static function removeNodes($ids)
        {
            ExpMcpFakeKernel::$log[] = 'kernel:removeNodes';
            foreach ($ids as $id) {
                unset(ExpMcpFakeKernel::$nodes[(int)$id]);
            }

            return ['status' => true];
        }
    }
}

if (!class_exists('eZContentObjectTrashNode', false)) {
    class eZContentObjectTrashNode
    {
        use ExpMcpFakeAttributes;

        public function __construct(array $row)
        {
            $this->row = $row;
        }

        public static function fetchByContentObjectID($objectId)
        {
            $row = ExpMcpFakeKernel::$trash[(int)$objectId] ?? null;

            return $row === null ? null : new self($row);
        }

        public static function purgeForObject($objectId)
        {
            ExpMcpFakeKernel::$log[] = 'kernel:purgeForObject(' . (int)$objectId . ')';
            unset(ExpMcpFakeKernel::$trash[(int)$objectId]);
        }

        public static function trashListCount()
        {
            return ExpMcpFakeKernel::$trashCount;
        }

        public static function trashList($params = [], $asCount = false)
        {
            ExpMcpFakeKernel::$log[] = 'kernel:trashList';

            return [];
        }
    }
}
