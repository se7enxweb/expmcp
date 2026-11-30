<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * The generated sql/<engine>/schema.sql text, without a database.
 */
final class ExpMcpSchemaFilesTest extends TestCase
{
    public function testOracleTextHasNoDoubleSemicolonAndEveryBlockIsClosedWithASlash(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $text = expMcpSchema::sqlFileText('oracle');
        $this->assertNotSame('', $text);
        $this->assertStringNotContainsString(';;', $text);
        $this->assertGreaterThan(0, preg_match_all('/^END;$/m', $text));
        $this->assertSame(preg_match_all('/^END;$/m', $text), preg_match_all('/^END;\n\/$/m', $text));
    }

    public function testEveryEngineTextEndsEachStatementOnce(): void
    {
        ExpMcpInstallation::requireKernel($this);
        foreach (['mysql', 'postgresql', 'sqlite'] as $engine) {
            $text = expMcpSchema::sqlFileText($engine);
            $this->assertStringContainsString('expmcp_token', $text, $engine);
            $this->assertStringNotContainsString(';;', $text, $engine);
        }
    }
}
