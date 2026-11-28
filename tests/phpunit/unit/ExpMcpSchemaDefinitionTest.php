<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The definition of the expmcp tables, without a database.
 */
final class ExpMcpSchemaDefinitionTest extends TestCase
{
    private const RESERVED = ['user', 'comment', 'level', 'size', 'uid', 'session', 'date', 'number'];

    public function testTokenTableColumns(): void
    {
        $definition = expMcpSchema::definition();
        $this->assertArrayHasKey('expmcp_token', $definition);

        $fields = $definition['expmcp_token']['fields'];
        $expected = ['id', 'user_id', 'name', 'prefix', 'token_hash', 'scopes', 'created', 'expires', 'last_used', 'revoked', 'created_by'];
        $actual = array_keys($fields);
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual);

        $this->assertSame('auto_increment', $fields['id']['type']);
        $this->assertSame(['varchar', 100], [$fields['name']['type'], $fields['name']['length']]);
        $this->assertSame(['varchar', 8], [$fields['prefix']['type'], $fields['prefix']['length']]);
        $this->assertSame(['varchar', 64], [$fields['token_hash']['type'], $fields['token_hash']['length']]);
        $this->assertSame(['varchar', 255], [$fields['scopes']['type'], $fields['scopes']['length']]);
        foreach (['user_id', 'created', 'expires', 'last_used', 'revoked', 'created_by'] as $column) {
            $this->assertSame('int', $fields[$column]['type'], $column);
        }
    }

    public function testIndexes(): void
    {
        $indexes = expMcpSchema::definition()['expmcp_token']['indexes'];
        $this->assertSame(['type' => 'primary', 'fields' => ['id']], $indexes['PRIMARY']);
        $this->assertSame(['type' => 'unique', 'fields' => ['prefix']], $indexes['expmcp_token_prefix']);
        $this->assertSame(['type' => 'non-unique', 'fields' => ['user_id']], $indexes['expmcp_token_user']);
        $this->assertCount(3, $indexes);
    }

    public function testAuditTableColumns(): void
    {
        $definition = expMcpSchema::definition();
        $this->assertArrayHasKey('expmcp_audit', $definition);

        $fields = $definition['expmcp_audit']['fields'];
        $expected = ['id', 'created', 'phase', 'tool', 'action', 'user_id', 'token_id', 'transport', 'siteaccess', 'arguments', 'outcome', 'correlation'];
        $actual = array_keys($fields);
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual);
        $this->assertCount(12, $fields);

        $this->assertSame('auto_increment', $fields['id']['type']);
        foreach (['created', 'user_id', 'token_id'] as $column) {
            $this->assertSame('int', $fields[$column]['type'], $column);
        }
        foreach (['phase' => 16, 'tool' => 100, 'action' => 255, 'transport' => 16, 'siteaccess' => 100, 'correlation' => 32] as $column => $length) {
            $this->assertSame(['varchar', $length], [$fields[$column]['type'], $fields[$column]['length']], $column);
        }
        foreach (['arguments', 'outcome'] as $column) {
            $this->assertSame('longtext', $fields[$column]['type'], $column);
        }
    }

    public function testAuditIndexes(): void
    {
        $indexes = expMcpSchema::definition()['expmcp_audit']['indexes'];
        $this->assertSame(['type' => 'primary', 'fields' => ['id']], $indexes['PRIMARY']);
        $this->assertSame(['type' => 'non-unique', 'fields' => ['created']], $indexes['expmcp_audit_created']);
        $this->assertSame(['type' => 'non-unique', 'fields' => ['correlation']], $indexes['expmcp_audit_corr']);
        $this->assertSame(['type' => 'non-unique', 'fields' => ['phase', 'created']], $indexes['expmcp_audit_phase']);
        $this->assertCount(4, $indexes);
    }

    public function testSessionTable(): void
    {
        $definition = expMcpSchema::definition();
        $this->assertArrayHasKey('expmcp_session', $definition);

        $fields = $definition['expmcp_session']['fields'];
        $expected = ['id', 'token_id', 'data', 'created', 'updated', 'expires'];
        $actual = array_keys($fields);
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual);

        $this->assertSame(['varchar', 36], [$fields['id']['type'], $fields['id']['length']]);
        $this->assertSame('longtext', $fields['data']['type']);
        foreach (['token_id', 'created', 'updated', 'expires'] as $column) {
            $this->assertSame('int', $fields[$column]['type'], $column);
        }

        $indexes = $definition['expmcp_session']['indexes'];
        $this->assertSame(['type' => 'primary', 'fields' => ['id']], $indexes['PRIMARY']);
        $this->assertSame(['type' => 'non-unique', 'fields' => ['token_id']], $indexes['expmcp_session_token']);
        $this->assertSame(['type' => 'non-unique', 'fields' => ['expires']], $indexes['expmcp_session_expires']);
        $this->assertCount(3, $indexes);
    }

    public function testNamesFitOracle(): void
    {
        foreach (expMcpSchema::definition() as $table => $definition) {
            $this->assertLessThanOrEqual(30, strlen($table));
            foreach (array_keys($definition['fields']) as $column) {
                $this->assertLessThanOrEqual(30, strlen($column), $column);
            }
            foreach (array_keys($definition['indexes']) as $index) {
                $this->assertLessThanOrEqual(30, strlen($index), $index);
            }
        }
    }

    public function testNoReservedColumnNames(): void
    {
        foreach (expMcpSchema::definition() as $definition) {
            $this->assertSame([], array_intersect(self::RESERVED, array_keys($definition['fields'])));
        }
    }

    public function testTablesAndDbaText(): void
    {
        $this->assertSame(['expmcp_token', 'expmcp_audit', 'expmcp_session'], expMcpSchema::tables());
        $this->assertStringContainsString("'expmcp_session'", expMcpSchema::dbaText());
        $this->assertStringContainsString("'expmcp_token'", expMcpSchema::dbaText());
        $this->assertStringContainsString("'expmcp_audit'", expMcpSchema::dbaText());
    }
}
