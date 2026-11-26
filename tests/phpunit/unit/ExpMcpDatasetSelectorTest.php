<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__ ) . '/support/DatasetStubsExport.php';

/**
 * The selection of a dataset export: seeds, samples, children,
 * relations with their cuts, path closure, exclusions, users, languages,
 * placeholders for role limitations and the hard limits.
 */
final class ExpMcpDatasetSelectorTest extends TestCase
{
    /**
     * Tree: 2 (folder 1) > 60 (folder 10) > 61 (article 11), 62 (article 12), 63 (article 13)
     *       2 > 70 (folder 20) > 71 (article 21)
     *       5 (users group 4) > 80 (user 30)
     */
    private static function source(): ExpMcpDatasetExportFakeSource
    {
        $s = new ExpMcpDatasetExportFakeSource();
        $s->klass( 1, 'folder' )->klass( 2, 'article', false, array( 'ezstring', 'ezxmltext' ) )
          ->klass( 3, 'user_group' )->klass( 4, 'user', false, array( 'ezstring', 'ezuser' ) );
        $s->object( 1, 1, 2, 1 )->object( 10, 1, 60, 2 )->object( 20, 1, 70, 2 );
        $s->object( 11, 2, 61, 60 )->object( 12, 2, 62, 60 )->object( 13, 2, 63, 60 )->object( 21, 2, 71, 70 );
        $s->object( 4, 3, 5, 1, array( 'section_id' => 2 ) )->object( 30, 4, 80, 5, array( 'section_id' => 2 ) );

        return $s;
    }

    private static function rules( string $body ): array
    {
        return expMcpDatasetExportRules( $body )->values();
    }

    private static function select( ExpMcpDatasetExportFakeSource $source, string $body, ?expMcpDatasetReport $report = null, array $iniRefs = array() ): array
    {
        $selector = new expMcpDatasetSelector( $source, self::rules( $body ), $report ?? new expMcpDatasetReport(), $iniRefs );

        return $selector->select();
    }

    private static function codes( expMcpDatasetReport $report ): array
    {
        return array_map( function ( $w ) { return $w['code']; }, $report->toArray()['warnings'] );
    }

    public function testSeedBringsItsAncestorsAndNothingElse(): void
    {
        $result = self::select( self::source(), "[Seeds]\nNodeID[]=61" );

        $this->assertNull( $result['aborted'] );
        $this->assertSame( array( 1, 10, 11 ), array_keys( $result['objects'] ) );
        $this->assertSame( 'seed', $result['objects'][11]['origin'] );
        $this->assertSame( 'ancestor', $result['objects'][10]['origin'] );
        $this->assertSame( array( 2, 60, 61 ), array_keys( $result['nodes'] ), 'path order' );
        $this->assertSame( array( 61 ), $result['seed_nodes'] );
        $this->assertSame( array( 1, 2 ), $result['classes'] );
        $this->assertTrue( $result['nodes'][61]['is_main'] );
    }

    public function testIniReferencesBecomeSeedsWithTheirOrigin(): void
    {
        $result = self::select( self::source(), "[Seeds]\nNodeID[]=70", null, array(
            'refs' => array( array( 'node_id' => 62, 'origin' => 'content.ini/NodeSettings/RootNode@site' ) ),
            'unresolved' => array( array( 'origin' => 'site.ini/SiteSettings/IndexPage@site', 'kind' => 'url-alias' ) ),
        ) );

        $origins = array_column( $result['seeds'], 'origin', 'node_id' );
        $this->assertSame( 'content.ini/NodeSettings/RootNode@site', $origins[62] );
        $this->assertSame( 'rules:Seeds/NodeID', $origins[70] );
        $this->assertArrayHasKey( 12, $result['objects'] );
    }

    public function testSamplesNewestFirstPerClass(): void
    {
        $result = self::select( self::source(), "[Samples]\nSamplesPerClass[article]=2" );

        $samples = array_keys( array_filter( $result['objects'], function ( $o ) { return $o['origin'] === 'sample'; } ) );
        $this->assertSame( array( 13, 21 ), $samples, 'the two newest articles (published = 1000 + id)' );
    }

    public function testRandomSamplesAreDeterministicPerSeed(): void
    {
        $body = "[Samples]\nSamplesPerClass[article]=2\nStrategy=random(4711)";
        $a = self::select( self::source(), $body );
        $b = self::select( self::source(), $body );
        $other = self::select( self::source(), "[Samples]\nSamplesPerClass[article]=2\nStrategy=random(1)" );

        $this->assertSame( array_keys( $a['objects'] ), array_keys( $b['objects'] ) );
        $this->assertCount( 2, array_filter( $a['objects'], function ( $o ) { return $o['origin'] === 'sample'; } ) );
        $this->assertIsArray( $other['objects'] );
    }

    public function testSampleSubtreeLimitsTheCandidates(): void
    {
        $result = self::select( self::source(), "[Samples]\nSamplesPerClass[article]=5\nSampleSubtree[article]=70" );

        $samples = array_keys( array_filter( $result['objects'], function ( $o ) { return $o['origin'] === 'sample'; } ) );
        $this->assertSame( array( 21 ), $samples );
    }

    public function testChildrenPerContainerAddsOneLevel(): void
    {
        $result = self::select( self::source(), "[Seeds]\nNodeID[]=60\n[Samples]\nChildrenPerContainer=2" );

        $this->assertSame( 'child', $result['objects'][11]['origin'] );
        $this->assertSame( 'child', $result['objects'][12]['origin'] );
        $this->assertArrayNotHasKey( 13, $result['objects'] );
        $this->assertSame( 2, $result['counts']['children'] );
    }

    public function testRelationsFollowedToTheDepthAndCutBeyond(): void
    {
        $s = self::source();
        $s->relation( 11, 21 )->relation( 21, 12 )->relation( 11, 999 );
        $report = new expMcpDatasetReport();
        $result = self::select( $s, "[Seeds]\nNodeID[]=61\n[Samples]\nRelationDepth=1", $report );

        $this->assertSame( 'relation', $result['objects'][21]['origin'] );
        $this->assertArrayHasKey( 20, $result['objects'], 'the relation target brings its path' );
        $this->assertArrayNotHasKey( 12, $result['objects'] );
        $cuts = $report->toArray()['cut_relations'];
        $reasons = array();
        foreach ( $cuts as $cut )
        {
            $reasons[$cut['from'] . '>' . $cut['to']] = $cut['reason'];
        }
        $this->assertStringStartsWith( 'orphan relation', $reasons['11>999'] );
        $this->assertSame( 'beyond RelationDepth', $reasons['21>12'] );
    }

    public function testRelationOfAnOldVersionIsIgnored(): void
    {
        $s = self::source();
        $s->relation( 11, 21, 7 );
        $result = self::select( $s, "[Seeds]\nNodeID[]=61" );

        $this->assertArrayNotHasKey( 21, $result['objects'] );
    }

    public function testXmlEmbedsAndNodeLinksAreRelations(): void
    {
        $s = self::source();
        $s->xml( 11, '<section><paragraph><embed object_id="12"/><link node_id="71">x</link></paragraph></section>' );
        $result = self::select( $s, "[Seeds]\nNodeID[]=61" );

        $this->assertSame( 'relation', $result['objects'][12]['origin'] );
        $this->assertSame( 'relation', $result['objects'][21]['origin'] );
    }

    public function testDepthZeroCutsEveryRelation(): void
    {
        $s = self::source();
        $s->relation( 11, 21 );
        $report = new expMcpDatasetReport();
        $result = self::select( $s, "[Seeds]\nNodeID[]=61\n[Samples]\nRelationDepth=0", $report );

        $this->assertArrayNotHasKey( 21, $result['objects'] );
        $this->assertSame( 'beyond RelationDepth', $report->toArray()['cut_relations'][0]['reason'] );
    }

    public function testUsersAreNeverExportedButTheirGroupsAre(): void
    {
        $s = self::source();
        $s->assignments = array( array( 'id' => 1, 'contentobject_id' => 4, 'role_id' => 1, 'limit_identifier' => '', 'limit_value' => '' ),
                                 array( 'id' => 2, 'contentobject_id' => 30, 'role_id' => 1, 'limit_identifier' => '', 'limit_value' => '' ) );
        $s->relation( 11, 30 );
        $report = new expMcpDatasetReport();
        $result = self::select( $s, "[Seeds]\nNodeID[]=61\nNodeID[]=80\n[Samples]\nSamplesPerClass[user]=3", $report );

        $this->assertArrayNotHasKey( 30, $result['objects'] );
        $this->assertSame( 'user_group', $result['objects'][4]['origin'] );
        $codes = self::codes( $report );
        $this->assertContains( 'user-excluded', $codes );
        $this->assertContains( 'sample-class-excluded', $codes );
        $this->assertStringStartsWith( 'excluded', $report->toArray()['cut_relations'][0]['reason'] );
    }

    /** 2 > 90 (settings 40, class with ezinisetting) > 91 (article 41) */
    private static function deniedSource(): ExpMcpDatasetExportFakeSource
    {
        $s = self::source();
        $s->klass( 5, 'settings', true, array( 'ezstring', 'ezinisetting' ) );
        $s->object( 40, 5, 90, 2 )->object( 41, 2, 91, 90 );

        return $s;
    }

    private static function deniedWarnings( expMcpDatasetReport $report ): array
    {
        return array_values( array_filter( $report->toArray()['warnings'], function ( $w ) { return $w['code'] === 'class-excluded-denied-datatype'; } ) );
    }

    public function testObjectsOfAClassWithADeniedDatatypeAreLeftOutAndReported(): void
    {
        $report = new expMcpDatasetReport();
        $result = self::select( self::deniedSource(), "[Seeds]\nNodeID[]=90\nNodeID[]=61", $report );

        $this->assertArrayNotHasKey( 40, $result['objects'] );
        $this->assertArrayHasKey( 11, $result['objects'] );
        $this->assertNotContains( 5, $result['classes'] );
        $this->assertContains( 5, $result['denied_classes'] );
        $this->assertContains( 4, $result['denied_classes'], 'user classes stay out as well' );
        $warnings = self::deniedWarnings( $report );
        $this->assertCount( 1, $warnings );
        $this->assertSame( 'settings', $warnings[0]['context']['class'] );
        $this->assertSame( 'ezinisetting', $warnings[0]['context']['datatypes'] );
        $this->assertSame( 1, $warnings[0]['context']['objects'] );
        $this->assertSame( 40, $warnings[0]['context']['first_object_id'] );
        $this->assertNotContains( 'object-excluded', self::codes( $report ) );
    }

    public function testAnAncestorOfADeniedClassIsKeptWithItsClass(): void
    {
        $report = new expMcpDatasetReport();
        $result = self::select( self::deniedSource(), "[Seeds]\nNodeID[]=91", $report );

        $this->assertSame( 'ancestor', $result['objects'][40]['origin'] );
        $this->assertContains( 5, $result['classes'], 'the class of an exported ancestor is exported' );
        $this->assertNotContains( 5, $result['denied_classes'] );
        $kept = array_values( array_filter( $report->toArray()['warnings'], function ( $w ) { return $w['code'] === 'excluded-ancestor-kept'; } ) );
        $this->assertSame( 'DeniedDatatype', $kept[0]['context']['rule'] );
        $this->assertSame( array(), self::deniedWarnings( $report ) );
    }

    public function testSamplesSkipADeniedClass(): void
    {
        $report = new expMcpDatasetReport();
        $result = self::select( self::deniedSource(), "[Samples]\nSamplesPerClass[settings]=2", $report );

        $this->assertArrayNotHasKey( 40, $result['objects'] );
        $warnings = self::deniedWarnings( $report );
        $this->assertCount( 1, $warnings );
        $this->assertSame( 0, $warnings[0]['context']['objects'] );
        $this->assertNotContains( 'samples-short', self::codes( $report ) );
    }

    public function testIncludeAllClassesLeavesADeniedClassDefinitionOut(): void
    {
        $report = new expMcpDatasetReport();
        $result = self::select( self::deniedSource(), "[Dataset]\nIncludeAllClasses=true\n[Seeds]\nNodeID[]=61\n[Samples]\nSamplesPerClass[*]=0", $report );

        $this->assertArrayNotHasKey( 40, $result['objects'] );
        $this->assertSame( array( 4, 5 ), $result['denied_classes'] );
        $warnings = self::deniedWarnings( $report );
        $this->assertCount( 1, $warnings );
        $this->assertFalse( $warnings[0]['context']['definition_exported'] );
    }

    public function testExclusionsByClassSubtreeAndSection(): void
    {
        $s = self::source();
        $s->objects[12]['section_id'] = 2;
        $report = new expMcpDatasetReport();
        $result = self::select( $s, "[Samples]\nSamplesPerClass[*]=10\nExcludeClass[]=user_group\nExcludeSubtree[]=70\nExcludeSection[]=users", $report );

        $this->assertArrayNotHasKey( 21, $result['objects'], 'subtree' );
        $this->assertArrayNotHasKey( 20, $result['objects'], 'subtree root' );
        $this->assertArrayNotHasKey( 12, $result['objects'], 'section' );
        $this->assertArrayNotHasKey( 4, $result['objects'], 'class' );
        $this->assertArrayHasKey( 11, $result['objects'] );
    }

    public function testAnExcludedAncestorIsKeptAndReported(): void
    {
        $report = new expMcpDatasetReport();
        $result = self::select( self::source(), "[Seeds]\nNodeID[]=61\n[Samples]\nExcludeClass[]=folder", $report );

        $this->assertArrayHasKey( 10, $result['objects'] );
        $this->assertContains( 'excluded-ancestor-kept', self::codes( $report ) );
    }

    public function testDraftsTrashAndObjectsWithoutNodeAreLeftOut(): void
    {
        $s = self::source();
        $s->objects[12]['status'] = 0;
        $s->objects[13]['status'] = 2;
        $s->object( 40, 2, 0, 0 );
        $s->relation( 11, 40 );
        $report = new expMcpDatasetReport();
        $result = self::select( $s, "[Seeds]\nNodeID[]=61\n[Samples]\nSamplesPerClass[article]=10", $report );

        $this->assertArrayNotHasKey( 12, $result['objects'] );
        $this->assertArrayNotHasKey( 13, $result['objects'] );
        $this->assertArrayNotHasKey( 40, $result['objects'] );
        $this->assertContains( 'object-without-node', self::codes( $report ) );
    }

    public function testLanguagesFilterObjects(): void
    {
        $s = self::source();
        $s->objects[12]['language_mask'] = 4 | 1;
        $result = self::select( $s, "[Dataset]\nLanguages[]=eng-GB\n[Samples]\nSamplesPerClass[article]=10" );

        $this->assertArrayNotHasKey( 12, $result['objects'] );
        $this->assertArrayHasKey( 11, $result['objects'] );
        $this->assertSame( array( 'eng-GB' ), $result['languages'] );
    }

    public function testSecondaryLocationNeedsItsParent(): void
    {
        $s = self::source();
        $s->node( 64, 11, 70, false );
        $s->node( 65, 11, 90, false );
        $report = new expMcpDatasetReport();
        $result = self::select( $s, "[Seeds]\nNodeID[]=61\nNodeID[]=70", $report );

        $this->assertArrayHasKey( 64, $result['nodes'] );
        $this->assertFalse( $result['nodes'][64]['is_main'] );
        $this->assertArrayNotHasKey( 65, $result['nodes'] );
        $this->assertContains( 'secondary-location-dropped', self::codes( $report ) );
    }

    public function testRoleLimitationOutsideTheDatasetGetsAPlaceholderChain(): void
    {
        $s = self::source();
        $s->limitations = array( array( 'identifier' => 'Subtree', 'value' => '/1/2/70/71/' ) );
        $result = self::select( $s, "[Seeds]\nNodeID[]=61" );

        $this->assertTrue( $result['objects'][20]['placeholder'] );
        $this->assertTrue( $result['objects'][21]['placeholder'] );
        $this->assertStringStartsWith( 'expmcp-ds-ph-', $result['objects'][21]['remote_id'] );
        $this->assertSame( '/1/2/70/71/', $result['nodes'][71]['path_string'] );
        $this->assertTrue( $result['nodes'][71]['placeholder'] );
        $this->assertStringStartsWith( 'expmcp-ds-ph-', $result['nodes'][71]['remote_id'] );
        $this->assertSame( 2, $result['counts']['placeholders'] );
    }

    public function testMaxObjectsAbortsWithAReportEntry(): void
    {
        $report = new expMcpDatasetReport();
        $result = self::select( self::source(), "[Dataset]\nMaxObjects=3\n[Samples]\nSamplesPerClass[*]=10", $report );

        $this->assertSame( 'max-objects', $result['aborted']['code'] );
        $this->assertContains( 'max-objects', self::codes( $report ) );
    }

    public function testMaxBytesAbortsOnTheEstimate(): void
    {
        $s = self::source();
        $s->bytes[11] = 5000000;
        $report = new expMcpDatasetReport();
        $result = self::select( $s, "[Dataset]\nMaxBytes=1M\n[Seeds]\nNodeID[]=61", $report );

        $this->assertSame( 'max-bytes', $result['aborted']['code'] );
        $this->assertGreaterThan( 1048576, $result['bytes'] );
    }

    public function testMissingSeedIsReported(): void
    {
        $report = new expMcpDatasetReport();
        $result = self::select( self::source(), "[Seeds]\nNodeID[]=4242\nObjectID[]=11", $report );

        $this->assertContains( 'seed-missing', self::codes( $report ) );
        $this->assertArrayHasKey( 11, $result['objects'] );
    }
}
