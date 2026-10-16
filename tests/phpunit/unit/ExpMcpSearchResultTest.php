<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * exp_search: how the answer of eZSearch::search() is read.
 *
 * eZSolr::search() reports a failure as SearchResult=false, SearchCount=0
 * and an ezfSearchResultInfo with hasError/error. Before, (array)false became
 * one phantom hit {"value": ""} with total 0 — the failure looked like a
 * strange but successful search.
 */
final class ExpMcpSearchResultTest extends TestCase
{
    private static function extras(array $values): object
    {
        return new class ($values) {
            public function __construct(private array $values) {}
            public function attribute($name) { return $this->values[$name] ?? null; }
        };
    }

    public function testSolrFailureIsAnErrorNotAPhantomHit(): void
    {
        $result = [
            'SearchResult'  => false,
            'SearchCount'   => 0,
            'StopWordArray' => [],
            'SearchExtras'  => self::extras(['hasError' => true, 'error' => 'Server not running']),
        ];

        $evaluated = expMcpSearchTool::evaluateResult($result);

        self::assertSame('Server not running', $evaluated['error']);
        self::assertSame([], $evaluated['hits']);
        self::assertNull($evaluated['count']);
    }

    public function testSolrErrorBlockGivesItsMessage(): void
    {
        $result = [
            'SearchResult' => false,
            'SearchCount'  => 0,
            'SearchExtras' => self::extras(['hasError' => true, 'error' => ['msg' => "undefined field foo", 'code' => 400]]),
        ];

        self::assertSame('undefined field foo', expMcpSearchTool::evaluateResult($result)['error']);
    }

    public function testFalseResultWithoutExtrasIsStillAnError(): void
    {
        $evaluated = expMcpSearchTool::evaluateResult(['SearchResult' => false, 'SearchCount' => 0]);

        self::assertNotNull($evaluated['error']);
        self::assertSame([], $evaluated['hits']);
    }

    public function testNoAnswerAtAllIsAnError(): void
    {
        self::assertNotNull(expMcpSearchTool::evaluateResult(null)['error']);
        self::assertNotNull(expMcpSearchTool::evaluateResult(false)['error']);
    }

    public function testSuccessfulResultKeepsHitsAndCount(): void
    {
        $hits   = [['node_id' => 1], ['node_id' => 2]];
        $result = [
            'SearchResult' => $hits,
            'SearchCount'  => '42',
            'SearchExtras' => self::extras(['hasError' => false]),
        ];

        $evaluated = expMcpSearchTool::evaluateResult($result);

        self::assertNull($evaluated['error']);
        self::assertSame($hits, $evaluated['hits']);
        self::assertSame(42, $evaluated['count']);
    }

    public function testEmptyResultIsNoError(): void
    {
        $evaluated = expMcpSearchTool::evaluateResult(['SearchResult' => [], 'SearchCount' => 0]);

        self::assertNull($evaluated['error']);
        self::assertSame(0, $evaluated['count']);
    }

    public function testBuiltInEngineWithoutExtras(): void
    {
        $evaluated = expMcpSearchTool::evaluateResult(['SearchResult' => [['node_id' => 5]], 'SearchCount' => 1]);

        self::assertNull($evaluated['error']);
        self::assertCount(1, $evaluated['hits']);
    }

    public function testSnippetDropsTagsAndEntities(): void
    {
        $snippet = expMcpSearchTool::snippet("Count <b>caf&eacute;s</b> &amp; <em>percent</em>\n\n  values");

        self::assertSame('Count cafés & percent values', $snippet);
    }

    public function testSnippetIsCut(): void
    {
        $snippet = expMcpSearchTool::snippet(str_repeat('word ', 100));

        self::assertNotNull($snippet);
        self::assertLessThanOrEqual(201, mb_strlen($snippet));
        self::assertStringEndsWith('…', $snippet);
    }

    public function testNoHighlightNoSnippet(): void
    {
        self::assertNull(expMcpSearchTool::snippet(null));
        self::assertNull(expMcpSearchTool::snippet('  '));
        self::assertNull(expMcpSearchTool::snippet('<b></b>'));
    }

    public function testSchemaOffersCollapse(): void
    {
        $schema = expMcpSearchTool::inputSchema();

        self::assertSame('boolean', $schema['properties']['collapse']['type']);
        self::assertSame('collapse', (new ReflectionMethod('expMcpSearchTool', 'run'))->getParameters()[7]->getName());
    }
}
