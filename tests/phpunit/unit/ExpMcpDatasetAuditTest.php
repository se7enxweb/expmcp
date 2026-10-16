<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetaudit.php';

final class ExpMcpDatasetAuditTest extends TestCase
{
    public function testOneLineWithTheAuditPrefixAndTheAccount(): void
    {
        $logger = new ExpMcpDatasetMemoryLogger();
        $audit  = new expMcpDatasetAudit($logger);
        $audit->record('dataset.export', [
            'rule_file'     => 'demo.ini.append.php',
            'rule_checksum' => str_repeat('0f', 32),
            'mode'          => 'preserve',
            'counts'        => ['objects' => 12, 'files' => 3],
            'package_sha256' => str_repeat('ab', 32),
            'entry'         => 'cli',
            'actor'         => 'admin',
            'result'        => 'ok',
            'dry_run'       => false,
            'run_id'        => '0123456789abcdef',
        ]);
        self::assertCount(1, $logger->records);
        $r = $logger->records[0];
        self::assertSame('warning', $r['level']);
        self::assertSame('AUDIT dataset.export', $r['message']);
        self::assertSame('admin', $r['context']['account']);
        self::assertSame('demo.ini.append.php', $r['context']['rule_file']);
        self::assertSame(['objects' => 12, 'files' => 3], $r['context']['counts']);
        self::assertSame('cli', $r['context']['entry']);
    }

    public function testNoValuesGetThrough(): void
    {
        $logger = new ExpMcpDatasetMemoryLogger();
        (new expMcpDatasetAudit($logger))->record('dataset.import.step3', [
            'rule_file' => '/etc/secret/path/rules.ini.append.php',
            'mode'      => 'Max Mustermann <max@firma.example>',
            'counts'    => ['objects' => 1, 'title' => 'a string value', 'Bad Key' => 5],
            'steps'     => ['1', 2, 'x'],
            'attribute_value' => 'secret text',
            'actor'     => 'name with spaces',
            'entry'     => 'telepathy',
        ]);
        $r = $logger->records[0];
        self::assertSame('AUDIT dataset.import.step3', $r['message']);
        self::assertSame('rules.ini.append.php', $r['context']['rule_file']);
        self::assertSame(['objects' => 1], $r['context']['counts']);
        self::assertSame([1, 2, 0], $r['context']['steps']);
        $dump = json_encode($r);
        foreach (['Mustermann', 'secret text', 'telepathy', 'attribute_value', '/etc/secret'] as $leak) {
            self::assertStringNotContainsString($leak, $dump);
        }
        // The actor is never dropped: other characters are percent-encoded.
        self::assertSame('name%20with%20spaces', $r['context']['account']);
    }

    public function testAnActorWithOddCharactersIsKeptEncoded(): void
    {
        $logger = new ExpMcpDatasetMemoryLogger();
        (new expMcpDatasetAudit($logger))->record('dataset.export', ['actor' => "Jörg/../x
FAKE", 'result' => 'ok']);
        $account = $logger->records[0]['context']['account'];
        self::assertSame('J%C3%B6rg%2F..%2Fx%0AFAKE', $account);
        self::assertDoesNotMatchRegularExpression('/[^A-Za-z0-9_.@%-]/', $account);
        self::assertSame('a%2Fb', expMcpDatasetAudit::encodeActor('a/b'));
    }

    public function testUnknownActionIsNormalised(): void
    {
        $logger = new ExpMcpDatasetMemoryLogger();
        (new expMcpDatasetAudit($logger))->record("export\nFAKE LINE", []);
        self::assertSame('AUDIT dataset.unknown', $logger->records[0]['message']);
    }

    public function testEventNameFollowsTheWriteGuardTaxonomy(): void
    {
        self::assertSame('system.mcp.dataset.export', expMcpDatasetAudit::auditName('dataset.export'));
        self::assertSame('system.mcp.dataset.import.step3', expMcpDatasetAudit::auditName('dataset.import.step3'));
    }

    public function testRecordReturnsTheCleanDetailsEvenWhenExpAuditExists(): void
    {
        // expAudit is not defined here on purpose (a class cannot be removed
        // again, and other tests probe for it); with the real class present
        // the event call must not change what record() returns.
        $out = (new expMcpDatasetAudit(new ExpMcpDatasetMemoryLogger()))
            ->record('dataset.export', ['result' => 'failed', 'actor' => 'admin']);
        self::assertSame(['result' => 'failed', 'actor' => 'admin'], $out);
    }
}
