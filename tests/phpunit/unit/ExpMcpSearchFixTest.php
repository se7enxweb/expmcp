<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * exp_search and exp_fetch after the code review.
 *
 *  1. Long texts hit Solr's maxClauseCount; eZSolr::search() reported
 *     "Server not running" instead of Solr's message.
 *  2. Stale elevate.xml entries crashed Solr; exp_search turns elevation off.
 *  3. A siteaccess language filter hid every hit; the language parameter.
 *  4. A trailing "?" was a wildcard.
 *  5. collapse:false dropped the page text field from qf.
 *  6. Hits through a child document had no snippet and no page/chunk.
 *  7. exp_fetch refused fetches declaring operation_types as a string.
 */
final class ExpMcpSearchFixTest extends TestCase
{
    // ---- 1: text preparation and the clause limit -------------------------

    public function testTrailingQuestionMarkIsNotAWildcard(): void
    {
        $prepared = expMcpSearchTool::prepareText('Fraction?');

        self::assertSame('fraction', $prepared['text']);
        self::assertTrue($prepared['normalised']);
        self::assertFalse($prepared['operators']);
        self::assertFalse($prepared['shortened']);
    }

    public function testPunctuationIsRemovedLikeTheSiteSearch(): void
    {
        self::assertSame('what is a fraction', expMcpSearchTool::prepareText('What is a fraction?!')['text']);
    }

    public function testOperatorsKeepTheTextUnchanged(): void
    {
        foreach (['"mixed fraction"', 'Frac*', 'Fractoin~', 'Fraction AND Denominator', 'Fraction NOT Number', '+Fraction -Number', 'Fr?ction*'] as $text) {
            $prepared = expMcpSearchTool::prepareText($text);
            self::assertTrue($prepared['operators'], $text);
            self::assertSame($text, $prepared['text'], $text);
            self::assertFalse($prepared['normalised'], $text);
        }
    }

    public function testLowercaseWordsAndInnerHyphensAreNoOperators(): void
    {
        self::assertFalse(expMcpSearchTool::hasOperators('fraction and denominator'));
        self::assertFalse(expMcpSearchTool::hasOperators('E-Mail address'));
        self::assertFalse(expMcpSearchTool::hasOperators('Fraction?'));
    }

    public function testLongQuestionIsShortenedToTheCap(): void
    {
        $text     = 'How can you multiply one fraction with another fraction and then reduce the result please now';
        $prepared = expMcpSearchTool::prepareText($text);
        $words    = explode(' ', $prepared['text']);

        self::assertTrue($prepared['shortened']);
        self::assertSame(16, $prepared['words']);
        self::assertLessThanOrEqual(expMcpSearchTool::MAX_WORDS, count($words));
        self::assertSame(count($words), count(array_unique($words)), 'duplicates removed');
        self::assertContains('multiply', $words);
        self::assertContains('fraction', $words);
        foreach (['how', 'can', 'you', 'and', 'the'] as $short) {
            self::assertNotContains($short, $words);
            self::assertContains($short, $prepared['dropped']);
        }
    }

    public function testCapKeepsTheLongestWordsInTheirOrder(): void
    {
        $text     = 'aaaa bbbbbbbb cccc dddddddd eeee ffffffff gggg hhhhhhhh iiii jjjjjjjj kkkk llllllll';
        $prepared = expMcpSearchTool::prepareText($text);
        $words    = explode(' ', $prepared['text']);

        self::assertCount(expMcpSearchTool::MAX_WORDS, $words);
        self::assertSame(['bbbbbbbb', 'dddddddd', 'ffffffff', 'hhhhhhhh', 'jjjjjjjj', 'llllllll'], array_values(array_filter($words, static fn($w) => strlen($w) === 8)));
        self::assertSame(['aaaa', 'cccc', 'eeee', 'gggg'], array_values(array_filter($words, static fn($w) => strlen($w) === 4)), 'the first of equal length win');
        self::assertSame(['iiii', 'kkkk'], $prepared['dropped']);
    }

    public function testNumbersAreNotDroppedAsShortWords(): void
    {
        $prepared = expMcpSearchTool::prepareText('a b c d e f g h i j k 5 grade');

        self::assertContains('5', explode(' ', $prepared['text']));
        self::assertContains('grade', explode(' ', $prepared['text']));
    }

    public function testShortTextIsNotShortened(): void
    {
        $prepared = expMcpSearchTool::prepareText('café crème brûlée');

        self::assertFalse($prepared['shortened']);
        self::assertFalse($prepared['normalised']);
        self::assertSame([], $prepared['dropped']);
    }

    public function testClauseLimitHintNamesTheLimit(): void
    {
        $hint = expMcpSearchTool::errorHint(
            'Solr error: Query contains too many nested clauses; maxClauseCount is set to 1024',
            expMcpSearchTool::prepareText('"a" b')
        );

        self::assertStringContainsString('1024', $hint);
        self::assertStringContainsString('maxClauseCount', $hint);
        self::assertStringContainsString('operators', $hint);
        self::assertStringNotContainsString('solr.sh status', $hint);
    }

    public function testOtherSolrErrorsPointAtTheQueryNotTheServer(): void
    {
        $hint = expMcpSearchTool::errorHint('Solr error: Cannot parse', expMcpSearchTool::prepareText('x'));

        self::assertStringContainsString('syntax', $hint);
        self::assertStringNotContainsString('solr.sh status', $hint);
        self::assertStringContainsString('solr.sh status', expMcpSearchTool::errorHint('Server not running', expMcpSearchTool::prepareText('x')));
    }

    /** eZSolr::search() keeps Solr's own message (a kernel fix carried over into this tree). */
    public function testEzSolrSearchErrorKeepsSolrsMessage(): void
    {
        ExpMcpInstallation::requireEzfindSearchFixes($this);
        $searchError = self::ezSolrSearchError();

        self::assertSame(
            'Solr error: Query contains too many nested clauses; maxClauseCount is set to 1024',
            $searchError(['responseHeader' => ['status' => 400],
                          'error' => ['msg' => 'Query contains too many nested clauses; maxClauseCount is set to 1024', 'code' => 400]], 'Server not running')
        );
        self::assertSame(
            'Solr error: java.lang.NullPointerException: Cannot invoke "Object.getClass()" because "obj" is null',
            $searchError(['error' => ['trace' => "java.lang.NullPointerException: Cannot invoke \"Object.getClass()\" because \"obj\" is null\n\tat org.apache", 'code' => 500]], 'Server not running')
        );
        self::assertSame('Unexpected answer from Solr (no response)', $searchError(['responseHeader' => []], 'Server not running'));
        self::assertSame('Server not running', $searchError(false, 'Server not running'));
        self::assertSame('Empty search is not allowed.', $searchError(null, 'Empty search is not allowed.'));
    }

    public function testEzSolrSearchUsesTheHelper(): void
    {
        ExpMcpInstallation::requireEzfindSearchFixes($this);
        $src   = self::ezSolrSource();
        $start = strpos($src, 'function search(');
        $end   = strpos($src, 'function moreLikeThis(');

        self::assertNotFalse($start);
        self::assertStringContainsString('$detail = self::searchError( $resultArray, $error )', substr($src, $start, $end - $start));
    }

    // ---- 2 and 5: the parameters handed to eZ Find -------------------------

    public function testElevationIsOffForSolr(): void
    {
        $params = expMcpSearchTool::solrParams([], true, true, true, null);

        self::assertFalse($params['EnableElevation']);
    }

    public function testElevationSwitchIsTheOneTheQueryBuilderReads(): void
    {
        ExpMcpInstallation::requireEzfind($this);
        $builder = (string)file_get_contents(ExpMcpInstallation::root() . '/extension/ezfind/classes/ezfezpsolrquerybuilder.php');
        $elevate = (string)file_get_contents(ExpMcpInstallation::root() . '/extension/ezfind/classes/ezfindelevateconfiguration.php');

        self::assertStringContainsString("\$params['EnableElevation']", $builder);
        self::assertStringContainsString('$enableElevation === false', $elevate);
    }

    public function testOtherEnginesGetNoSolrParameters(): void
    {
        self::assertSame(['SearchLimit' => 5], expMcpSearchTool::solrParams(['SearchLimit' => 5], false, false, false, 'ger-DE'));
    }

    public function testCollapseOnUsesTheFilterWithoutParams(): void
    {
        $params = expMcpSearchTool::solrParams([], true, true, true, null);

        self::assertSame(['id' => 'ezfindcollapse', 'params' => []], $params['ExtendedAttributeFilter']);
    }

    public function testCollapseOffKeepsTheFilterForThePageTextField(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $params = expMcpSearchTool::solrParams([], true, true, false, null);

        self::assertSame(['id' => 'ezfindcollapse', 'params' => ['collapse' => 'disabled']], $params['ExtendedAttributeFilter']);

        // The filter ships only with eZ Find builds that index child documents; without it the tool sends no filter.
        $file = ExpMcpInstallation::root() . '/extension/ezfind/classes/extendedattributefilters/ezfindcollapsechilddocsextendedattributefilter.php';
        if (!is_file($file)) {
            return;
        }
        $filter = (string)file_get_contents($file);
        if (!str_contains($filter, "'collapse'")) {
            self::markTestSkipped(ExpMcpInstallation::EZFIND_SKIP_REASON);
        }
        self::assertStringContainsString("\$filterParams['collapse'] !== 'disabled'", $filter, 'the filter knows the switch');
    }

    // ---- 3: language ------------------------------------------------------

    public function testLanguageArgument(): void
    {
        self::assertSame('all', expMcpSearchTool::languageMode('all'));
        self::assertSame('all', expMcpSearchTool::languageMode('ALL'));
        self::assertSame('ger-DE', expMcpSearchTool::languageMode(' ger-DE '));
        self::assertNull(expMcpSearchTool::languageMode('de'));
        self::assertNull(expMcpSearchTool::languageMode('ger-DE OR *:*'));
    }

    public function testLocaleBecomesAFilter(): void
    {
        $params = expMcpSearchTool::solrParams([], true, true, true, 'ger-DE');
        self::assertSame(['meta_language_code_ms:ger-DE'], $params['Filter']);

        self::assertArrayNotHasKey('Filter', expMcpSearchTool::solrParams([], true, true, true, 'all'));
    }

    public function testActiveLanguageFilterIsDescribed(): void
    {
        $site = self::ini(['RegionalSettings' => ['SiteLanguageList' => ['eng-GB', 'ger-DE'], 'ShowUntranslatedObjects' => 'disabled']]);

        $main = expMcpSearchTool::describeLanguageFilter($site, self::ini(['LanguageSearch' => ['SearchMainLanguageOnly' => 'enabled']]));
        self::assertSame(['eng-GB'], $main['languages']);
        self::assertStringContainsString('SearchMainLanguageOnly=enabled', $main['source']);

        $list = expMcpSearchTool::describeLanguageFilter($site, self::ini(['LanguageSearch' => ['SearchMainLanguageOnly' => 'disabled']]));
        self::assertSame(['eng-GB', 'ger-DE'], $list['languages']);

        self::assertSame('all', expMcpSearchTool::describeLanguageFilter($site, self::ini([]), 'all')['languages']);
        self::assertSame(['fre-FR'], expMcpSearchTool::describeLanguageFilter($site, self::ini([]), 'fre-FR')['languages']);
    }

    public function testLanguageFilterIsLiftedInMemoryAndRestored(): void
    {
        $site = self::ini(['RegionalSettings' => ['ShowUntranslatedObjects' => 'disabled']]);
        $find = self::ini(['LanguageSearch' => ['SearchMainLanguageOnly' => 'enabled']]);

        $restore = expMcpSearchTool::liftLanguageFilter($site, $find);
        self::assertSame('disabled', $find->variable('LanguageSearch', 'SearchMainLanguageOnly'));
        self::assertSame('enabled', $site->variable('RegionalSettings', 'ShowUntranslatedObjects'));

        expMcpSearchTool::restoreSettings($restore);
        self::assertSame('enabled', $find->variable('LanguageSearch', 'SearchMainLanguageOnly'));
        self::assertSame('disabled', $site->variable('RegionalSettings', 'ShowUntranslatedObjects'));
    }

    public function testSettingThatWasMissingIsRemovedAgain(): void
    {
        $site = self::ini([]);
        $find = self::ini([]);

        expMcpSearchTool::restoreSettings(expMcpSearchTool::liftLanguageFilter($site, $find));

        self::assertFalse($site->hasVariable('RegionalSettings', 'ShowUntranslatedObjects'));
        self::assertFalse($find->hasVariable('LanguageSearch', 'SearchMainLanguageOnly'));
    }

    public function testNoHitsHintNamesTheLanguageFilter(): void
    {
        $hint = expMcpSearchTool::noHitsHint(['languages' => ['eng-GB'], 'source' => 'ezfind.ini [LanguageSearch] SearchMainLanguageOnly=enabled']);

        self::assertStringContainsString('eng-GB', $hint);
        self::assertStringContainsString('SearchMainLanguageOnly', $hint);
        self::assertStringContainsString('"all"', $hint);
        self::assertStringNotContainsString('language filter', expMcpSearchTool::noHitsHint(['languages' => 'all', 'source' => 'x']));
    }

    // ---- 6: child documents -----------------------------------------------

    public function testChildHighlightGoesToItsParentHit(): void
    {
        $a = str_repeat('a', 32);
        $b = str_repeat('b', 32);
        $highlighting = [
            $a . '_page_3'  => ['attr_page_text_t' => ['A <em>fraction</em> on page three']],
            $b              => ['attr_body_t' => ['<em>Fraction</em> in the text'], 'attr_title_t' => ['Title']],
        ];

        $matched = expMcpSearchTool::childHighlights($highlighting, [0 => $a, 1 => $b, 2 => null]);

        self::assertSame(3, $matched[0]['page']);
        self::assertNull($matched[0]['chunk']);
        self::assertSame('A <em>fraction</em> on page three', $matched[0]['highlight']);
        self::assertNull($matched[1]['page']);
        self::assertSame('<em>Fraction</em> in the text ... Title', $matched[1]['highlight']);
        self::assertArrayNotHasKey(2, $matched);
    }

    public function testWithoutCollapseTheChildrenOfOneObjectAreTakenInOrder(): void
    {
        $a = str_repeat('c', 32);
        $highlighting = [
            $a . '_chunk_0' => ['ezf_df_text' => ['erster']],
            $a . '_page_7'  => ['attr_page_text_t' => ['zweiter']],
        ];

        $matched = expMcpSearchTool::childHighlights($highlighting, [0 => $a, 1 => $a, 2 => $a]);

        self::assertSame(0, $matched[0]['chunk']);
        self::assertSame('erster', $matched[0]['highlight']);
        self::assertSame(7, $matched[1]['page']);
        self::assertArrayNotHasKey(2, $matched);
    }

    public function testEmptyChildHighlightLeavesTheSnippetEmpty(): void
    {
        $a = str_repeat('d', 32);

        $matched = expMcpSearchTool::childHighlights([$a . '_page_1' => []], [0 => $a]);

        self::assertNull($matched[0]['highlight']);
        self::assertSame(1, $matched[0]['page']);
    }

    // ---- description ------------------------------------------------------

    public function testDescriptionTellsTheClientTheRules(): void
    {
        $description = expMcpSearchTool::description();

        foreach (['language_filter', '"all"', (string)expMcpSearchTool::MAX_WORDS, 'collapse', 'page', 'chunk', '? is not a wildcard'] as $needle) {
            self::assertStringContainsString($needle, $description);
        }
        self::assertStringNotContainsString('switch the query parser', $description);
        self::assertArrayHasKey('language', expMcpSearchTool::inputSchema()['properties']);
    }

    // ---- 7: exp_fetch -----------------------------------------------------

    public function testStringReadCountsAsReadOnly(): void
    {
        self::assertNull(expMcpFetchTool::refusal('content', 'node', ['operation_types' => ['read']]));
        self::assertNull(expMcpFetchTool::refusal('section', 'list', ['operation_types' => 'read']));
    }

    public function testSearchModuleFetchesAreRefused(): void
    {
        // Free query and filter arguments would reach Solr unchecked.
        foreach (['search', 'vectorSearch', 'moreLikeThis', 'rawSolrRequest'] as $function) {
            $reason = expMcpFetchTool::refusal('ezfind', $function, ['operation_types' => 'read']);
            self::assertNotNull($reason, $function);
        }
        self::assertStringContainsString('exp_search', (string)expMcpFetchTool::refusal('ezfind', 'search', ['operation_types' => 'read']));
        self::assertNotNull(expMcpFetchTool::refusal('ezfindrag', 'anything', ['operation_types' => ['read']]));
        self::assertNotNull(expMcpFetchTool::refusal('EZFIND', 'search', ['operation_types' => ['read']]));
    }

    public function testSolrDetailNeverReachesTheVisitorFacingError(): void
    {
        ExpMcpInstallation::requireEzfindSearchFixes($this);
        $src = self::ezSolrSource();
        foreach (['function search(', 'function moreLikeThis('] as $method) {
            $start = strpos($src, $method);
            $body  = substr($src, $start, 9000);
            self::assertStringContainsString("'error' => ezpI18n::tr( 'ezfind', \$error ), 'error_detail' => \$detail", $body, $method);
        }
        if (!class_exists('ezfSearchResultInfo', false)) {
            require_once ExpMcpInstallation::root() . '/extension/ezfind/classes/ezfsearchresultinfo.php';
        }
        $info = new ezfSearchResultInfo(['error' => 'Server not running', 'error_detail' => 'Solr error: x']);
        self::assertSame('Server not running', $info->attribute('error'));
        self::assertSame('Solr error: x', $info->attribute('error_detail'));
    }

    public function testRawSolrRequestIsRefusedWithItsReason(): void
    {
        $reason = expMcpFetchTool::refusal('ezfind', 'rawSolrRequest', ['operation_types' => 'read']);

        self::assertNotNull($reason);
        self::assertStringContainsString('exp_solr_query', $reason);
        self::assertNotNull(expMcpFetchTool::refusal('other', 'rawQuery', ['operation_types' => ['read']]));
    }

    public function testNonReadAndUndeclaredAreRefusedWithTheRealReason(): void
    {
        self::assertStringContainsString("'write'", (string)expMcpFetchTool::refusal('x', 'y', ['operation_types' => ['read', 'write']]));
        self::assertStringContainsString('no operation_types', (string)expMcpFetchTool::refusal('x', 'y', []));
        self::assertStringContainsString('no operation_types', (string)expMcpFetchTool::refusal('x', 'y', ['operation_types' => []]));
    }

    public function testNoEzfindFetchIsExecutable(): void
    {
        ExpMcpInstallation::requireEzfind($this);
        $FunctionList = [];
        include ExpMcpInstallation::root() . '/extension/ezfind/modules/ezfind/function_definition.php';

        self::assertNotEmpty($FunctionList);
        foreach ($FunctionList as $name => $definition) {
            self::assertNotNull(expMcpFetchTool::refusal('ezfind', (string)$name, $definition), "ezfind/{$name}");
        }
    }

    // ---- helpers ----------------------------------------------------------

    private static function ezSolrSource(): string
    {
        return (string)file_get_contents(ExpMcpInstallation::root() . '/extension/ezfind/search/plugins/ezsolr/ezsolr.php');
    }

    /**
     * eZSolr::searchError() without loading eZSolr: the plugin file needs the
     * kernel at include time. The method is lifted from the source into a
     * throwaway class, written to a temporary file and required from there.
     */
    private static function ezSolrSearchError(): Closure
    {
        $src = self::ezSolrSource();
        self::assertSame(1, preg_match('/    public static function searchError\(.*?\n    \}\n/s', $src, $match), 'searchError() exists');
        if (!class_exists('ExpMcpSearchFixEzSolrError', false)) {
            $file = tempnam(sys_get_temp_dir(), 'expmcp-ezsolr-');
            self::assertNotFalse($file, 'a temporary file for the lifted class');
            file_put_contents($file, "<?php\nclass ExpMcpSearchFixEzSolrError {\n" . $match[0] . "}\n");
            try {
                require $file;
            } finally {
                unlink($file);
            }
        }

        return static fn($result, $fallback) => ExpMcpSearchFixEzSolrError::searchError($result, $fallback);
    }

    private static function ini(array $values): object
    {
        return new class ($values) {
            public function __construct(private array $values) {}
            public function hasVariable($block, $name) { return isset($this->values[$block]) && array_key_exists($name, $this->values[$block]); }
            public function variable($block, $name) { return $this->values[$block][$name] ?? null; }
            public function setVariable($block, $name, $value) { $this->values[$block][$name] = $value; }
            public function removeSetting($block, $name) { unset($this->values[$block][$name]); }
        };
    }
}
