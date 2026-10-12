<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The kernel-free parts of the dataset import steps: the step
 * contract, the step environment and the pure helpers of steps 3, 4, 5, 7.
 * The steps against a database are covered by tests/dataset/import_steps_smoke.php.
 */
final class ExpMcpDatasetStepsTest extends TestCase
{
    private function context(string $mode = 'preserve'): expMcpDatasetImportContext
    {
        return new expMcpDatasetImportContext($mode, new expMcpDatasetIdAllocator($mode));
    }

    public function testEveryStepImplementsTheContract(): void
    {
        foreach (expMcpDatasetImporter::STEP_CLASSES as $number => $class) {
            if ($number === 6 && !class_exists($class)) {
                continue;
            }
            self::assertTrue(is_subclass_of($class, 'expMcpDatasetStep'), $class);
            self::assertSame($number, constant($class . '::STEP'), $class);
        }
    }

    public function testStepResultBuildsTheShapeAndForwardsWarnings(): void
    {
        $context = $this->context();
        $result = (new expMcpDatasetStepResult(3, 'tree', $context))
            ->count('objects_created')->count('objects_created', 2)
            ->warn('node-parent-missing', 'fixed wording', ['node_id' => 600]);
        self::assertSame([
            'step' => 3, 'name' => 'tree', 'done' => true, 'counts' => ['objects_created' => 3],
            'warnings' => [['code' => 'node-parent-missing', 'message' => 'fixed wording', 'context' => ['node_id' => 600]]],
            'cursor' => null, 'failed' => false, 'error' => null,
        ], $result->toArray());
        self::assertSame('node-parent-missing', $context->warnings()[0]['code']);

        $result->interrupt(1234);
        self::assertFalse($result->isDone());
        self::assertSame(1234, $result->toArray()['cursor']);
    }

    public function testNormalizeAcceptsTheUsersStepShapeAndRejectsGarbage(): void
    {
        $users = expMcpDatasetStepResult::normalize(
            ['step' => 6, 'done' => true, 'counts' => ['users_created' => '1'], 'warnings' => [['code' => 'x', 'message' => 'y']]],
            6, 'users');
        self::assertSame(['step' => 6, 'name' => 'users', 'done' => true, 'counts' => ['users_created' => 1],
                          'warnings' => [['code' => 'x', 'message' => 'y', 'context' => []]], 'cursor' => null,
                          'failed' => false, 'error' => null], $users);

        $bad = expMcpDatasetStepResult::normalize('nope', 2, 'classes');
        self::assertFalse($bad['done']);
        self::assertSame('step-invalid-result', $bad['warnings'][0]['code']);

        $builder = new expMcpDatasetStepResult(1, 'meta');
        self::assertSame('meta', expMcpDatasetStepResult::normalize($builder, 1, 'x')['name']);
    }

    public function testEnvironmentStateRulesAndBudget(): void
    {
        $now = 100.0;
        $env = new expMcpDatasetStepEnvironment(new expMcpDatasetStepsFakePackage(),
                                                ['import' => ['post_import_truncate' => ['t1']]], ['tree_cursor' => 5]);
        $env->setClock(static function () use (&$now) { return $now; });

        self::assertSame(['t1'], $env->rule('import', 'post_import_truncate', []));
        self::assertSame('d', $env->rule('import', 'missing', 'd'));
        self::assertSame(5, $env->get('tree_cursor'));
        $env->set('tree_cursor', null);
        $env->set('renamed_objects', [1]);
        self::assertSame(['renamed_objects' => [1]], $env->state());

        self::assertNull($env->deadline(null));
        self::assertFalse($env->expired(null));
        $deadline = $env->deadline(10);
        self::assertFalse($env->expired($deadline));
        $now = 110.0;
        self::assertTrue($env->expired($deadline));
    }

    public function testTreeHelpers(): void
    {
        self::assertTrue(expMcpDatasetStepTree::isMain(['node_id' => 5, 'is_main' => true]));
        self::assertTrue(expMcpDatasetStepTree::isMain(['node_id' => 5, 'main_node_id' => 5]));
        self::assertFalse(expMcpDatasetStepTree::isMain(['node_id' => 6, 'main_node_id' => 5]));

        [$now, $later] = expMcpDatasetStepTree::splitAttributes(
            ['eng-GB' => ['title' => ['string' => 'a'], 'related' => ['serialized' => '<x/>'], 'other' => ['datatype' => 'ezobjectrelation']]],
            ['title' => 'ezstring', 'related' => 'ezobjectrelationlist']);
        self::assertSame(['eng-GB' => ['title' => ['string' => 'a']]], $now);
        self::assertSame(['eng-GB' => ['related' => ['serialized' => '<x/>'], 'other' => ['datatype' => 'ezobjectrelation']]], $later);

        self::assertSame(['k1' => 'files/a.pdf', 'k2' => 'files/b.png'], expMcpDatasetStepTree::fileMap([
            'eng-GB' => ['file' => ['files' => ['k1' => 'files/a.pdf']], 'image' => ['files' => ['k2' => ['package_path' => 'files/b.png']]]],
        ]));

        $node = expMcpDatasetStepTree::nodeSpec(['node_id' => 600, 'remote_id' => 'r', 'is_main' => true, 'priority' => 7, 'is_hidden' => 1], 2);
        self::assertSame(['node_id' => 600, 'parent_node_id' => 2, 'remote_id' => 'r', 'is_main' => true, 'priority' => 7,
                          'sort_field' => 1, 'sort_order' => 1, 'is_hidden' => true], $node);

        $spec = expMcpDatasetStepTree::buildSpec(
            ['id' => 500, 'remote_id' => 'o', 'class_id' => 16, 'always_available' => 0, 'published' => 10, 'modified' => 0,
             'attributes' => ['ger-DE' => []]],
            [$node], 6, ['3', 4], ['ger-DE' => ['name' => ['string' => 'x']]]);
        self::assertSame(500, $spec['id']);
        self::assertSame(16, $spec['class_id']);
        self::assertArrayNotHasKey('class_identifier', $spec);
        self::assertSame('ger-DE', $spec['initial_language'], 'the first attribute language when none is given');
        self::assertSame([3, 4], $spec['states']);
        self::assertSame(6, $spec['section_id']);
        self::assertFalse($spec['always_available']);
        self::assertSame(10, $spec['published']);
        self::assertArrayNotHasKey('modified', $spec);

        self::assertSame([null, 'x', false], expMcpDatasetStepTree::unpackValue('x'));
        self::assertSame(['<a/>', null, true], expMcpDatasetStepTree::unpackValue(['serialized' => '<a/>', 'dropped' => true]));
        self::assertNull(expMcpDatasetStepTree::attributeNode('<broken'));
        self::assertSame('attribute', expMcpDatasetStepTree::attributeNode('<attribute><x/></attribute>')->nodeName);
    }

    public function testRelationHelpers(): void
    {
        $list = '<related-objects><relation-list><relation-item contentobject-remote-id="a"/>'
              . '<relation-item contentobject-remote-id="b"/></relation-list></related-objects>';
        self::assertSame(2, expMcpDatasetStepRelations::sourceRelationCount('ezobjectrelationlist', $list));
        self::assertSame(0, expMcpDatasetStepRelations::sourceRelationCount('ezobjectrelationlist', ''));
        self::assertSame(1, expMcpDatasetStepRelations::sourceRelationCount('ezobjectrelation', '<related-object-remote-id>abc</related-object-remote-id>'));
        self::assertSame(0, expMcpDatasetStepRelations::sourceRelationCount('ezobjectrelation', '<related-object-remote-id></related-object-remote-id>'));
        self::assertSame(1, expMcpDatasetStepRelations::resolvedRelationCount(
            '<relation-item priority="1" contentobject-id="504" contentobject-version="1"/><relation-item contentobject-id="0"/>'));
        self::assertTrue(expMcpDatasetStepRelations::hasUnresolvedRemoteIds('<embed object_remote_id="x"/>'));
        self::assertTrue(expMcpDatasetStepRelations::hasUnresolvedRemoteIds('<link node_remote_id="x"/>'));
        self::assertFalse(expMcpDatasetStepRelations::hasUnresolvedRemoteIds('<embed object_id="5"/>'));
    }

    public function testRoleLimitationsAreRemapped(): void
    {
        $remap = new expMcpDatasetRemap(['node' => [600 => 60], 'class' => [100 => 16]], 'remap');
        self::assertSame(
            ['Subtree' => ['/1/2/60/'], 'Class' => ['16', '1'], 'Language' => ['ger-DE']],
            expMcpDatasetStepRoles::mapLimitations(
                ['Subtree' => ['/1/2/600/'], 'Class' => ['100', '1'], 'Language' => 'ger-DE', 'bad id!' => ['1']], $remap));
        self::assertSame(['node' => [1, 2], 'class' => [1]], $remap->unmapped());
    }

    public function testTablesPlan(): void
    {
        $package = [
            'project_log'  => ['mode' => 'copy', 'columns' => ['id', 'owner_id'], 'id_column' => ['owner_id' => 'node'], 'rows' => [['id' => 1]]],
            'not_in_rules' => ['mode' => 'copy', 'rows' => [['id' => 1]]],
        ];
        $rules = ['tables' => [
            'project_log'      => ['mode' => 'copy', 'columns' => [], 'id_column' => ['owner_id' => 'user'], 'rows' => []],
            'project_settings' => ['mode' => 'synthetic', 'columns' => [], 'id_column' => [], 'rows' => [['name' => 'colour']]],
            'project_cache'    => ['mode' => 'empty', 'columns' => [], 'id_column' => [], 'rows' => []],
            'project_missing'  => ['mode' => 'copy', 'columns' => [], 'id_column' => [], 'rows' => []],
        ]];
        $plan = expMcpDatasetStepTables::plan($package, $rules);
        self::assertSame(['not_in_rules', 'project_cache', 'project_log', 'project_missing', 'project_settings'], array_keys($plan));
        self::assertNull($plan['not_in_rules']['spec']);
        self::assertSame('table-not-in-rules', $plan['not_in_rules']['code']);
        self::assertSame(['owner_id' => 'user'], $plan['project_log']['spec']['id_column'], 'the rule file wins');
        self::assertSame(['id', 'owner_id'], $plan['project_log']['spec']['columns']);
        self::assertSame([['name' => 'colour']], $plan['project_settings']['spec']['rows']);
        self::assertSame('empty', $plan['project_cache']['spec']['mode']);
        self::assertSame('table-missing-in-package', $plan['project_missing']['code']);

        // Without a rule file no table is touched, whatever the package says.
        $withoutRules = expMcpDatasetStepTables::plan($package + ['x' => ['mode' => 'empty']], []);
        foreach ($withoutRules as $name => $entry) {
            self::assertNull($entry['spec'], $name);
            self::assertSame('table-no-rule-file', $entry['code']);
        }
    }

    public function testTablesPlanTakesTheModeFromTheRuleFileOnly(): void
    {
        $package = ['project_log' => ['mode' => 'empty', 'columns' => ['id', 'is_admin'], 'rows' => [['id' => 1, 'is_admin' => 1]]]];
        $rules   = ['tables' => ['project_log' => ['mode' => 'copy', 'columns' => ['id'], 'id_column' => [], 'rows' => []]]];
        $plan = expMcpDatasetStepTables::plan($package, $rules);
        self::assertSame('copy', $plan['project_log']['spec']['mode'], 'a package cannot turn a copy into "empty"');
        self::assertSame(['id'], $plan['project_log']['spec']['columns'], "the rule file's Column[] limits the row");
    }

    public function testTablesPlanRefusesKernelTablesEvenWhenTheRuleFileNamesThem(): void
    {
        $rules = ['tables' => [
            'ezuser'             => ['mode' => 'empty', 'columns' => [], 'id_column' => [], 'rows' => []],
            'ezpending_actions'  => ['mode' => 'empty', 'columns' => [], 'id_column' => [], 'rows' => []],
            'ezcontentbrowserecent' => ['mode' => 'empty', 'columns' => [], 'id_column' => [], 'rows' => []],
        ]];
        foreach (expMcpDatasetStepTables::plan([], $rules) as $name => $entry) {
            self::assertNull($entry['spec'], $name);
            self::assertSame('table-refused', $entry['code'], $name);
        }
    }

    public function testFinishNamesTheIndexCommands(): void
    {
        $hints = expMcpDatasetStepFinish::indexHints('site');
        self::assertSame('php runcronjobs.php -s site indexcontent', $hints[0]);
    }
}
