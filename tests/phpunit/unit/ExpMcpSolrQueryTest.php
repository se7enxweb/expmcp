<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * exp_solr_query: what may be asked (fl, other cores) and how much comes
 * back (vectors, multi-valued fields, the size cap), and the personal data
 * in the documents.
 */
final class ExpMcpSolrQueryTest extends TestCase
{
    private const SA = 'testsa';

    protected function setUp(): void
    {
        eZINI::reset();
    }

    protected function tearDown(): void
    {
        eZINI::reset();
    }

    private function tool(array $expMcpIni = []): expMcpSolrQueryTool
    {
        $ini = new eZINI('expmcp.ini', $expMcpIni + ['Security' => ['AllowedSiteAccesses' => [self::SA]]]);

        return new expMcpSolrQueryTool(new expMcpSecurity($ini, false), new NullLogger(), self::SA, $ini);
    }

    private function trim(array $doc): array
    {
        $tool = $this->tool();

        return (new ReflectionMethod($tool, 'trimDoc'))->invoke($tool, $doc);
    }

    // ── fl ───────────────────────────────────────────────────────────────────

    public function testPlainFieldsAndGlobsPass(): void
    {
        self::assertSame([], expMcpSolrQueryTool::refusedFieldEntries(['id', 'meta_*', 'attr_page_text_t', 'id,meta_id_si']));
    }

    public function testScoreAndExplainPass(): void
    {
        self::assertSame([], expMcpSolrQueryTool::refusedFieldEntries(['score', '[explain]', 'id,score']));
        self::assertSame([], expMcpSolrQueryTool::refusedFieldEntries(['[EXPLAIN]']));
    }

    public function testTransformersAndLocalParamsAreRefused(): void
    {
        self::assertNotSame([], expMcpSolrQueryTool::refusedFieldEntries(['[subquery fromIndex=exponential_kp]']));
        self::assertNotSame([], expMcpSolrQueryTool::refusedFieldEntries(['other:[subquery]']));
        self::assertNotSame([], expMcpSolrQueryTool::refusedFieldEntries(['[child]']));
        self::assertNotSame([], expMcpSolrQueryTool::refusedFieldEntries(['id,[docid]']));
        self::assertNotSame([], expMcpSolrQueryTool::refusedFieldEntries(['x:query({!join fromIndex=other from=id to=id}*:*)']));
        self::assertNotSame([], expMcpSolrQueryTool::refusedFieldEntries(['[explain style=nl]']));
    }

    public function testRefusalReachesTheCallerAsAnError(): void
    {
        if (!class_exists('eZSolrBase')) {
            $this->markTestSkipped('The refusal comes after the check for ezfind, which this suite stubs nowhere.');
        }

        $out = $this->tool()->run('*:*', null, ['[subquery fromIndex=other]']);
        self::assertStringContainsString('Refused fl entries', (string)($out['error'] ?? ''));
    }

    public function testOtherCoresAreNamed(): void
    {
        self::assertSame(['fromIndex'], expMcpSolrQueryTool::crossCoreParts(['{!join from=id to=id fromIndex=other}*:*']));
        self::assertSame(['shards'], expMcpSolrQueryTool::crossCoreParts(['*:*', 'x shards=host/solr/other']));
        self::assertSame([], expMcpSolrQueryTool::crossCoreParts(['content_type_s:pdf_page', '{!knn f=chunk_vector_4096_dv topK=3}[0.1]']));
    }

    public function testCrossCollectionJoinsAreNamed(): void
    {
        self::assertSame(['fromIndex'], expMcpSolrQueryTool::crossCoreParts(['{!join from=id to=id fromIndex = other}*:*']));
        self::assertSame(['crossCollection', 'collection'], expMcpSolrQueryTool::crossCoreParts(['{!join method=crossCollection collection=other from=id to=id}*:*']));
        self::assertSame(['xcjf', 'collection'], expMcpSolrQueryTool::crossCoreParts(['{!xcjf collection=other from=id to=id}*:*']));
        self::assertSame(['zkHost'], expMcpSolrQueryTool::crossCoreParts(['{!join zkHost=zk:2181 from=id to=id}*:*']));
        self::assertSame(['solrUrl'], expMcpSolrQueryTool::crossCoreParts(['{!join solrUrl=http://h/solr from=id to=id}*:*']));
        self::assertSame(['shards'], expMcpSolrQueryTool::crossCoreParts(['_query_:"{!lucene shards=h/solr/x}*:*"']));
        // A field whose name ends in "collection" is a field, not a parameter.
        self::assertSame([], expMcpSolrQueryTool::crossCoreParts(['attr_collection_s:books', 'meta_name_t:collection']));
    }

    public function testEscapedParameterNamesAreStillSeen(): void
    {
        // A quoted _query_ value is unescaped by Solr before its local
        // params are read.
        self::assertSame(['fromIndex'], expMcpSolrQueryTool::crossCoreParts(['_query_:"{!join from=id to=id fromInde\\x=other}*:*"']));
        self::assertSame(['fromIndex'], expMcpSolrQueryTool::crossCoreParts(['_query_:"{!join from=id to=id fromInde\\u0078=other}*:*"']));
        self::assertSame(['shards'], expMcpSolrQueryTool::crossCoreParts(['_query_:"_query_:\\"{!lucene sh\\\\ards=h/solr/x}*:*\\""']));
        self::assertSame(['xcjf'], expMcpSolrQueryTool::crossCoreParts(['_query_:"{!\\u0078cjf from=id to=id}*:*"']));
    }

    public function testParsersThatReadOtherDocumentsAreNamedWhileRedacting(): void
    {
        self::assertSame(['{!join}'], expMcpSolrQueryTool::unsafeQueryParts(['{!join from=meta_owner_id_si to=meta_id_si}attr_user_account_email_s:a*']));
        self::assertSame(['{!graph}'], expMcpSolrQueryTool::unsafeQueryParts(['_query_:"{!graph from=a to=b}x:y"']));
        self::assertSame(['{!child}'], expMcpSolrQueryTool::unsafeQueryParts(['{!child of=\'*:*\'}x:y']));
        self::assertSame(['{!mlt}'], expMcpSolrQueryTool::unsafeQueryParts(['{!type=mlt qf=ezf_df_text}abc']));
        self::assertSame(['{!join}'], expMcpSolrQueryTool::unsafeQueryParts(['{!tag=\'}\' type=join from=a to=b}x:y']));
        self::assertSame(['{!parent}'], expMcpSolrQueryTool::unsafeQueryParts(['{!bool must=\'{!pa\\u0072ent which=*:*}x\'}']));
        self::assertSame(['{!frange}', 'docfreq()', 'ttf()'], expMcpSolrQueryTool::unsafeQueryParts(['{!frange l=1}docfreq(attr_user_account_login_s,\'admin\')', 'ttf(ezf_df_text,\'x\') desc']));
        self::assertSame(['query()'], expMcpSolrQueryTool::unsafeQueryParts(['_val_:"query({!lucene v=\'ezf_df_text:alice\'})"']));
    }

    public function testUnicodeWhitespaceDoesNotHideAParserOrAKey(): void
    {
        $em = "\u{2003}";
        self::assertSame(['{!join}'], expMcpSolrQueryTool::unsafeQueryParts(["{!{$em}join from=a to=b}x:y"]));
        self::assertSame(['{!join}'], expMcpSolrQueryTool::unsafeQueryParts(["{!join{$em}from=a to=b}x:y"]));
        self::assertSame(['{!join}'], expMcpSolrQueryTool::unsafeQueryParts(["{!tag=x type{$em}={$em}join from=a to=b}x:y"]));
        self::assertSame(['query()'], expMcpSolrQueryTool::unsafeQueryParts(["_val_:\"query{$em}(x)\""]));
        self::assertSame(['fromIndex'], expMcpSolrQueryTool::crossCoreParts(["{!join fromIndex{$em}=other from=a to=b}x:y"]));
        self::assertSame(['fromIndex'], expMcpSolrQueryTool::crossCoreParts(['_query_:"{!join fromIndex\\u2003=other}x"']));
        self::assertSame(['unreadable local params'], expMcpSolrQueryTool::unsafeQueryParts(["{!\u{00E9}join}x"]));
        self::assertSame(['unresolvable escapes'], expMcpSolrQueryTool::unsafeQueryParts(["{!join}\xff"]));
        self::assertSame(['unresolvable escapes'], expMcpSolrQueryTool::crossCoreParts(["x\xff"]));
    }

    public function testScoresAreWithheldWhileRedacting(): void
    {
        ExpMcpInstallation::requireKernel($this);
        self::assertSame(['score', '[explain]'], expMcpSolrQueryTool::scoreFieldEntries(['id,score', '[explain]', 'meta_*']));
        self::assertTrue(expMcpSolrQueryTool::plainSort('meta_modified_dt desc, meta_id_si asc'));
        self::assertFalse(expMcpSolrQueryTool::plainSort('score desc'));
        self::assertFalse(expMcpSolrQueryTool::plainSort('query($q) desc'));
        self::assertFalse(expMcpSolrQueryTool::plainSort('meta_id_si asc, score desc'));
        self::assertStringContainsString('score', $this->tool()->run('*:*', null, ['id', 'score'])['error'] ?? '');
        self::assertStringContainsString('sort', $this->tool()->run('*:*', null, null, 'score desc')['error'] ?? '');
    }

    public function testOrdinaryQueriesPassWhileRedacting(): void
    {
        self::assertSame([], expMcpSolrQueryTool::unsafeQueryParts([
            '*:*', 'meta_class_identifier_ms:file AND Bruch', '{!knn f=chunk_vector_4096_dv topK=3}[0.1]',
            '{!tag=a}content_type_s:pdf_page', '{!cache=false}id:x', 'meta_name_t:(Bruch OR Zahl) AND(x)',
            'meta_type_s:x', 'meta_modified_dt desc', '{!terms f=id}a,b',
        ]));
    }

    public function testUnresolvableEscapesFailClosed(): void
    {
        self::assertNull(expMcpSolrQueryTool::unescapeFully(str_repeat('\\', 1 << 17) . 'x'));
        self::assertSame(['unresolvable escapes'], expMcpSolrQueryTool::crossCoreParts([str_repeat('\\', 1 << 17) . 'x']));
        self::assertSame('fromIndex=', expMcpSolrQueryTool::unescapeFully('from\\Inde\\u0078='));
    }

    public function testJoinIsRefusedThroughRunWhileRedacting(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $out = $this->tool()->run('*:*', ['{!join from=a to=b}attr_user_account_email_s:a*']);
        self::assertStringContainsString('Refused local params: fq[0]', $out['error'] ?? '');
    }

    public function testLocalParamsAreAllowedOnlyAsAKnnFilter(): void
    {
        self::assertSame([], expMcpSolrQueryTool::localParamParts('*:*', '', ['{!knn f=chunk_vector_4096_dv topK=3}[0.1, -2.5e-3, 3]', 'content_type_s:pdf_page']));
        self::assertSame(['q'], expMcpSolrQueryTool::localParamParts('{!knn f=v topK=3}[0.1]', '', []));
        self::assertSame(['fq[0]'], expMcpSolrQueryTool::localParamParts('*:*', '', ['{!knn f=v topK=3 preFilter=x:y}[0.1]']));
        self::assertSame(['fq[0]'], expMcpSolrQueryTool::localParamParts('*:*', '', ['{!knn f=v topK=3}[0.1] OR {!join from=a to=b}x']));
        self::assertSame(['q', 'sort', 'fq[0]', 'fq[1]'], expMcpSolrQueryTool::localParamParts(
            '_query_:"{!lucene}x"', 'query($q) desc, _val_ asc', ['\\u007B!join from=a to=b}x', '\\{!graph from=a to=b}x']
        ));
        self::assertSame(['fq[0]'], expMcpSolrQueryTool::localParamParts('*:*', '', ['_VAL_:"1"']));
        self::assertSame([], expMcpSolrQueryTool::localParamParts('meta_name_t:query_value AND my_val_s:x', 'meta_id_si asc', []));
    }

    public function testUserDocumentsAreFilteredOutOfTheQuery(): void
    {
        self::assertSame('-meta_class_identifier_ms:("user" OR "my\"class")',
            expMcpSolrQueryTool::userDocsExclusion(['user', 'my"class']));
        self::assertSame('-meta_class_identifier_ms:("user")', expMcpSolrQueryTool::userDocsExclusion([]));
    }

    public function testFieldListTakesNamesAndGlobsOnly(): void
    {
        self::assertSame([], expMcpSolrQueryTool::refusedFieldEntries(['id', 'meta_*', 'attr_title_t,score', '[explain]', 'meta_page_i_?']));
        self::assertSame(['meta_x:ezf_df_text'], expMcpSolrQueryTool::refusedFieldEntries(['id', 'meta_x:ezf_df_text']));
        self::assertSame(['meta_class_identifier_ms:id'], expMcpSolrQueryTool::refusedFieldEntries(['meta_class_identifier_ms:id']));
        self::assertSame(['sum(meta_id_si', '1)'], expMcpSolrQueryTool::refusedFieldEntries(['sum(meta_id_si,1)']));
        self::assertSame(['$fl'], expMcpSolrQueryTool::refusedFieldEntries(['$fl']));
        self::assertSame(['{!func}meta_id_si'], expMcpSolrQueryTool::refusedFieldEntries(['{!func}meta_id_si']));
    }

    public function testClassFieldIsSeenThroughGlobsOnly(): void
    {
        self::assertTrue(expMcpSolrQueryTool::fieldRequested(['*'], 'meta_class_identifier_ms'));
        self::assertTrue(expMcpSolrQueryTool::fieldRequested(['id', 'meta_*'], 'meta_class_identifier_ms'));
        self::assertTrue(expMcpSolrQueryTool::fieldRequested(['id,meta_class_identifier_ms'], 'meta_class_identifier_ms'));
        self::assertFalse(expMcpSolrQueryTool::fieldRequested(['ezf_df_text'], 'meta_class_identifier_ms'));
        self::assertFalse(expMcpSolrQueryTool::fieldRequested(['attr_*'], 'meta_class_identifier_ms'));
    }

    // ── size ─────────────────────────────────────────────────────────────────

    public function testVectorFieldsAreNeverReturnedInFull(): void
    {
        $row = $this->trim([
            'id'                   => 'a',
            'chunk_vector_4096_dv' => array_fill(0, 4096, 0.5),
            'page_vector_768_dv'   => [0.1, 0.2, 0.3],
            'short_vector'         => [1, 2],
            'ezf_dc_1024_dv'       => str_repeat('0.1,', 200),
        ]);

        self::assertSame('<vector, 4096 dimensions>', $row['chunk_vector_4096_dv']);
        self::assertSame('<vector, 3 dimensions>', $row['page_vector_768_dv']);
        self::assertSame('<vector, 2 dimensions>', $row['short_vector']);
        self::assertStringStartsWith('<vector,', $row['ezf_dc_1024_dv']);
        self::assertTrue(expMcpSolrQueryTool::isVectorField('page_vector_1536_dv'));
        self::assertFalse(expMcpSolrQueryTool::isVectorField('meta_id_si'));
    }

    public function testUnnamedNumericArraysStillCountAsVectors(): void
    {
        $row = $this->trim(['embedding' => array_fill(0, 64, 0.25)]);

        self::assertSame('<vector, 64 dimensions>', $row['embedding']);
    }

    public function testEveryElementOfAMultiValuedFieldIsCut(): void
    {
        $row = $this->trim(['ezf_df_text' => [str_repeat('a', 5000), 'kurz']]);

        self::assertLessThan(1100, mb_strlen($row['ezf_df_text'][0]));
        self::assertStringContainsString('[truncated, 5000 chars total]', $row['ezf_df_text'][0]);
        self::assertSame('kurz', $row['ezf_df_text'][1]);
    }

    public function testMultiValuedFieldIsCutInSum(): void
    {
        $row  = $this->trim(['ezf_df_text' => array_fill(0, 30, str_repeat('b', 900))]);
        $text = implode('', array_filter($row['ezf_df_text'], 'is_string'));

        self::assertLessThan(expMcpSolrQueryTool::MAX_FIELD + 400, mb_strlen($text));
        self::assertMatchesRegularExpression('#^… \[\d+ more values\]$#', (string)end($row['ezf_df_text']));
    }

    public function testManyShortValuesAreCapped(): void
    {
        $row = $this->trim(['meta_path_si' => range(1, 500)]);

        self::assertCount(expMcpSolrQueryTool::MAX_ELEMENTS + 1, $row['meta_path_si']);
        self::assertSame('… [450 more values]', end($row['meta_path_si']));
    }

    public function testCapKeepsWholeDocumentsWithinTheBudget(): void
    {
        $docs = array_fill(0, 20, ['id' => 'x', 'text' => str_repeat('c', 1000)]);

        [$kept, $cut] = expMcpSolrQueryTool::capDocs($docs, 5000);

        self::assertCount(4, $kept);
        self::assertSame(16, $cut);
        self::assertLessThanOrEqual(5000, strlen((string)json_encode($kept)));
    }

    public function testCapLeavesASmallPageAlone(): void
    {
        [$kept, $cut] = expMcpSolrQueryTool::capDocs([['id' => 'a'], ['id' => 'b']], 60000);

        self::assertCount(2, $kept);
        self::assertSame(0, $cut);
    }

    public function testDescriptionPointsKnnToFq(): void
    {
        $description = expMcpSolrQueryTool::description();

        self::assertStringContainsString('edismax', $description);
        self::assertStringContainsString('{!knn', $description);
        self::assertStringContainsString('"fq"', $description);
    }

    // ── personal data ────────────────────────────────────────────────────────

    public function testUserDocumentKeepsOnlyItsMetaFields(): void
    {
        $doc = [
            'id'                       => '8e90',
            'content_type_s'           => 'ezcontentobject',
            'meta_class_identifier_ms' => ['user'],
            'meta_name_t'              => 'Administrator User',
            'main_node_meta_node_id_si'=> ['15'],
            'attr_user_account_t'      => ['admin someone@example.org '],
            'ezf_df_text'              => ['Administrator User', 'admin someone@example.org '],
            'ezf_df_text_clean'        => ['admin someone@example.org '],
            'attr_first_name_t'        => ['Administrator'],
            'attr_signature_t'         => '',
        ];

        $out  = expMcpSolrQueryTool::redactPersonalDoc($doc, new expMcpRedactor(), ['user']);
        $json = (string)json_encode($out);

        self::assertStringNotContainsString('someone', $json);
        self::assertStringNotContainsString('@', $json);
        self::assertSame('[redacted]', $out['attr_user_account_t']);
        self::assertSame('[redacted]', $out['ezf_df_text']);
        self::assertSame('[redacted]', $out['attr_first_name_t']);
        self::assertSame('', $out['attr_signature_t']);
        self::assertSame('Administrator User', $out['meta_name_t']);
        self::assertSame(['15'], $out['main_node_meta_node_id_si']);
        self::assertSame('8e90', $out['id']);
    }

    public function testAccountFieldMarksAUserDocumentOfAnotherClass(): void
    {
        $doc = ['meta_class_identifier_ms' => ['member'], 'attr_user_account_t' => ['m member@example.org'], 'attr_bio_t' => 'Hi'];

        $out = expMcpSolrQueryTool::redactPersonalDoc($doc, new expMcpRedactor(), ['user']);

        self::assertSame('[redacted]', $out['attr_user_account_t']);
        self::assertSame('[redacted]', $out['attr_bio_t']);
    }

    public function testEmailInContentTextIsMasked(): void
    {
        $doc = [
            'meta_class_identifier_ms' => ['content_page'],
            'ezf_df_text'              => ['Kontakt: info@schule.example.de, Raum 4', 'icon@2x.png'],
            'attr_page_text_t'         => 'Fragen an lehrer.name@schule.example.de',
        ];

        $out = expMcpSolrQueryTool::redactPersonalDoc($doc, new expMcpRedactor(), ['user']);

        self::assertSame(['Kontakt: [redacted email], Raum 4', 'icon@2x.png'], $out['ezf_df_text']);
        self::assertSame('Fragen an [redacted email]', $out['attr_page_text_t']);
        self::assertSame(['content_page'], $out['meta_class_identifier_ms']);
    }
}
