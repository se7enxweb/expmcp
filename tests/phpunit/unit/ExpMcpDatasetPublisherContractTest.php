<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetpublisher.php';

/**
 * The dataset publisher walks the kernel's content/publish body by hand.
 * This test reads kernel/content/operation_definition.php as text and fails
 * when the kernel's step list and expMcpDatasetPublisher::STEPS drift apart,
 * so a kernel change (a new step, a renamed method, a reordering) cannot
 * slip past the publisher unnoticed.
 */
final class ExpMcpDatasetPublisherContractTest extends TestCase
{
    /** Steps the publisher leaves out on purpose (optional ones included). */
    private const DOCUMENTED_SKIPS = [
        'check-review-hold',
        'send-to-publishing-queue',
        'pre_publish',
        'check-review-hold-after-workflow',
        'auto-review-hold',
        'publish-object-extension-handler',
        'clear-object-view-cache',
        'generate-object-view-cache',
        'register-search-object',
        'create-notification',
        'remove-temporary-drafts',
        'post_publish',
    ];

    private static function root(): string
    {
        return (string) ExpMcpInstallation::root();
    }

    /**
     * @return list<array{type: string, name: string, method: ?string}>
     */
    private static function kernelPublishSteps(): array
    {
        $source = file_get_contents(self::root() . '/kernel/content/operation_definition.php');
        self::assertIsString($source);

        $start = strpos($source, "\$OperationList['publish']");
        self::assertNotFalse($start, 'publish operation not found');
        $end = strpos($source, '$OperationList[', $start + 10);
        $block = substr($source, $start, $end === false ? null : $end - $start);

        // Only the body: the on-interrupt entry before it is not a step.
        $bodyAt = strpos($block, "'body'");
        self::assertNotFalse($bodyAt, 'publish body not found');
        $body = substr($block, $bodyAt);

        preg_match_all(
            "/'type'\\s*=>\\s*'(\\w+)'\\s*,\\s*'name'\\s*=>\\s*'([\\w-]+)'(?:\\s*,\\s*'frequency'\\s*=>\\s*'\\w+')?(?:\\s*,\\s*'method'\\s*=>\\s*'(\\w+)')?/",
            $body,
            $matches,
            PREG_SET_ORDER
        );

        $steps = [];
        foreach ($matches as $m) {
            $steps[] = ['type' => $m[1], 'name' => $m[2], 'method' => ($m[3] ?? '') !== '' ? $m[3] : null];
        }
        return $steps;
    }

    public function testKernelBodyIsParsed(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $steps = self::kernelPublishSteps();
        self::assertGreaterThan(15, count($steps));
        self::assertSame('begin-transaction', $steps[0]['name']);
        self::assertSame('post_publish', $steps[count($steps) - 1]['name']);
    }

    public function testPublisherStepsMirrorTheKernelBodyInOrder(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $kernel = self::kernelPublishSteps();
        $mine = array_map(
            static fn (array $s): array => ['type' => $s['type'], 'name' => $s['name'], 'method' => $s['method']],
            expMcpDatasetPublisher::STEPS
        );
        self::assertSame($kernel, $mine, 'kernel/content/operation_definition.php publish body changed; '
            . 'update expMcpDatasetPublisher::STEPS and its implementation');
    }

    public function testPerformedStepsAreTheKernelListMinusTheDocumentedSkips(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $kernelNames = array_column(self::kernelPublishSteps(), 'name');
        $expected = array_values(array_diff($kernelNames, self::DOCUMENTED_SKIPS));

        self::assertSame($expected, expMcpDatasetPublisher::performedSteps());
        self::assertEqualsCanonicalizing(self::DOCUMENTED_SKIPS, array_keys(expMcpDatasetPublisher::skippedSteps()));
        foreach (expMcpDatasetPublisher::skippedSteps() as $name => $reason) {
            self::assertNotSame('', trim((string)$reason), "skip of {$name} needs a reason");
        }
    }

    public function testOnlyTheEditHandlerIsOptional(): void
    {
        $withOptional = expMcpDatasetPublisher::performedSteps(true);
        self::assertSame(
            ['publish-object-extension-handler'],
            array_values(array_diff($withOptional, expMcpDatasetPublisher::performedSteps()))
        );
    }

    public function testEveryPerformedStepIsImplemented(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetpublisher.php');
        foreach (expMcpDatasetPublisher::performedSteps(true) as $name) {
            self::assertStringContainsString("case '{$name}':", $source, "no implementation for step {$name}");
        }
    }

    public function testEveryKernelMethodStillExists(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $collection = file_get_contents(self::root() . '/kernel/content/ezcontentoperationcollection.php');
        foreach (expMcpDatasetPublisher::STEPS as $step) {
            if ($step['method'] === null) {
                continue;
            }
            self::assertMatchesRegularExpression(
                '/function\s+' . preg_quote($step['method'], '/') . '\s*\(/',
                $collection,
                "eZContentOperationCollection::{$step['method']}() is gone"
            );
        }
    }
}
