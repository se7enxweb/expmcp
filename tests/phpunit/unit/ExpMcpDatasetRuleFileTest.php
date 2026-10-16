<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 3) . '/classes/dataset/expmcpdatasetrulefile.php';

final class ExpMcpDatasetRuleFileTest extends TestCase
{
    private const EXAMPLE = '/doc/examples/dataset-rules.example.ini.append.php';

    private function wrap(string $body): string
    {
        return "<?php /* #?ini charset=\"utf-8\"?\n" . $body . "\n*/ ?>\n";
    }

    public function testExampleFileParsesWithoutErrors(): void
    {
        $file = expMcpDatasetRuleFile::fromFile(dirname(__DIR__, 3) . self::EXAMPLE);
        self::assertSame([], $file->errors());
        $v = $file->values();
        self::assertSame('demo', $file->name());
        self::assertSame(['eng-GB'], $v['dataset']['languages']);
        self::assertSame(200 * 1024 * 1024, $v['dataset']['max_bytes']);
        self::assertSame(['type' => 'random', 'seed' => 4711], $v['samples']['strategy']);
        self::assertSame(['*' => 2, 'article' => 5], $v['samples']['samples_per_class']);
        self::assertSame(['mode' => 'nodes', 'nodes' => [2]], $v['anonymize']['keep']['article/intro']);
        self::assertSame(['mode' => 'seeds-only', 'nodes' => []], $v['anonymize']['keep']['article/title']);
        self::assertSame(['site', 'site_admin'], $v['seeds']['site_access_list']);
        self::assertSame([2], $v['seeds']['node_id']);
        self::assertTrue($v['seeds']['override_matches']);
        self::assertSame(['example_notes', 'example_settings'], array_keys($file->tables()));
        self::assertSame(['rule' => 'words', 'arg' => null], $file->tables()['example_notes']['replace']['message']);
        self::assertSame('user', $file->tables()['example_notes']['id_column']['owner_id']);
        self::assertSame(['id'], $file->tables()['example_notes']['key']);
        self::assertSame(5000, $file->tables()['example_notes']['max_rows']);
        self::assertSame('', $v['dataset']['seed'], 'the example leaves the seed to the run');
        self::assertSame('random', $v['dataset']['shift_dates']);
        self::assertFalse($v['anonymize']['url_aliases']);
        self::assertFalse($v['anonymize']['wildcards']);
        self::assertSame([['name' => 'colour', 'value' => 'blue']], $file->tables()['example_settings']['rows']);
        self::assertSame('editor', $v['import']['test_user'][0]['login']);
    }

    public function testExampleFileHoldsNoRealLookingData(): void
    {
        $text = (string)file_get_contents(dirname(__DIR__, 3) . self::EXAMPLE);
        self::assertDoesNotMatchRegularExpression('/[A-Za-z0-9._-]+@(?!example\.)[A-Za-z0-9.-]+/', $text);
    }

    public function testChecksumIsSha256OfTheRawFile(): void
    {
        $raw  = $this->wrap("[Seeds]\nNodeID[]=2");
        $file = expMcpDatasetRuleFile::fromString($raw);
        self::assertSame(hash('sha256', $raw), $file->checksum());
        self::assertNotSame($file->checksum(), expMcpDatasetRuleFile::fromString($raw . ' ')->checksum());
    }

    public function testUnknownSectionAndKeyAreErrors(): void
    {
        $file = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nNodeID[]=2\nNodeIDs[]=3\n[Bogus]\nA=1\n[Table_t]\nMode=copy\nSpeed=fast"));
        self::assertFalse($file->isValid());
        $text = implode("\n", $file->errors());
        self::assertStringContainsString('unknown key NodeIDs in [Seeds]', $text);
        self::assertStringContainsString('unknown section [Bogus]', $text);
        self::assertStringContainsString('unknown key Speed in [Table_t]', $text);
        $this->expectException(RuntimeException::class);
        $file->assertValid();
    }

    public function testWrongArrayFormIsAnError(): void
    {
        $file = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nNodeID=2"));
        self::assertStringContainsString('must be written as NodeID[]=...', implode("\n", $file->errors()));
    }

    public function testTypedValuesAreValidated(): void
    {
        $file = expMcpDatasetRuleFile::fromString($this->wrap(
            "[Dataset]\nMode=sideways\nMaxBytes=lots\nShiftDates=soon\nMaxObjects=-3\nIncludeAllClasses=maybe\n"
            . "[Samples]\nStrategy=random(x)\n[Anonymize]\nKeep[a/b]=never"
        ));
        $text = implode("\n", $file->errors());
        foreach (['not a mode', 'not a size', 'not a date shift', 'whole number', 'true/false', 'not a strategy', 'not a Keep value'] as $needle) {
            self::assertStringContainsString($needle, $text);
        }
    }

    public function testParsers(): void
    {
        self::assertSame(200 * 1024 * 1024, expMcpDatasetRuleFile::parseBytes('200M'));
        self::assertSame(1536, expMcpDatasetRuleFile::parseBytes('1.5k'));
        self::assertSame(4096, expMcpDatasetRuleFile::parseBytes('4096'));
        self::assertNull(expMcpDatasetRuleFile::parseBytes(''));
        self::assertSame(['type' => 'random', 'seed' => 4711], expMcpDatasetRuleFile::parseStrategy('random(4711)'));
        self::assertSame(['type' => 'oldest', 'seed' => null], expMcpDatasetRuleFile::parseStrategy('oldest'));
        self::assertSame(['mode' => 'nodes', 'nodes' => [1, 2]], expMcpDatasetRuleFile::parseKeep('node:1, 2,1'));
        self::assertSame(-14, expMcpDatasetRuleFile::parseShift('-2w'));
        self::assertSame('random', expMcpDatasetRuleFile::parseShift(''));
        self::assertSame('random', expMcpDatasetRuleFile::parseShift('random'));
        self::assertSame(0, expMcpDatasetRuleFile::parseShift('0'));
        self::assertSame(0, expMcpDatasetRuleFile::parseShift('0d'));
        self::assertSame(180, expMcpDatasetRuleFile::parseShift('6m'));
        self::assertSame(['rule' => 'int-range', 'arg' => [1, 9]], expMcpDatasetRuleFile::parseReplace('int-range:1-9'));
        self::assertSame(['rule' => 'const', 'arg' => 'x y'], expMcpDatasetRuleFile::parseReplace('const:x y'));
    }

    public function testInvalidReplaceRuleAndRangeAreErrors(): void
    {
        $this->expectException(InvalidArgumentException::class);
        expMcpDatasetRuleFile::parseReplace('int-range:9-1');
    }

    public function testIniKeysNeedSiteAccessesAndSomethingMustBeSelected(): void
    {
        $file = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nIniKey[]=content.ini/NodeSettings/RootNode"));
        self::assertStringContainsString('needs SiteAccessList[]', implode("\n", $file->errors()));
        $empty = expMcpDatasetRuleFile::fromString($this->wrap("[Dataset]\nName=x"));
        self::assertStringContainsString('nothing selected', implode("\n", $empty->errors()));
    }

    public function testArrayResetCommentsAndLastScalarWins(): void
    {
        $file = expMcpDatasetRuleFile::fromString($this->wrap(
            "# comment\n[Seeds]\nNodeID[]=1\nNodeID[]=2\nNodeID[]\nNodeID[]=7\n[Dataset]\nName=a\nName=b"
        ));
        self::assertSame([], $file->errors());
        self::assertSame([7], $file->section('seeds')['node_id']);
        self::assertSame('b', $file->name());
    }

    public function testTableBlocksAreChecked(): void
    {
        $file = expMcpDatasetRuleFile::fromString($this->wrap(
            "[Seeds]\nNodeID[]=2\n[Table_a]\nMode=synthetic\n[Table_b]\nIdColumn[x]=planet\nReplace[y]=shout\nRow[]=[1,2]"
        ));
        $text = implode("\n", $file->errors());
        self::assertStringContainsString('Mode=synthetic needs at least one Row[]', $text);
        self::assertStringContainsString('not an id kind', $text);
        self::assertStringContainsString('not a Replace rule', $text);
        self::assertStringContainsString('Row[] needs a JSON object', $text);
        self::assertSame([], $file->tables());
    }

    public function testSafeDefaults(): void
    {
        $v = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nNodeID[]=2"))->values();
        self::assertSame('', $v['dataset']['seed']);
        self::assertSame('random', $v['dataset']['shift_dates']);
        self::assertSame(expMcpDatasetRuleFile::DEFAULT_MAX_BYTES, $v['dataset']['max_bytes']);
        self::assertSame(500 * 1024 * 1024, $v['dataset']['max_bytes']);
        self::assertFalse($v['anonymize']['url_aliases']);
        self::assertFalse($v['anonymize']['wildcards']);
        self::assertSame(4000000, $v['anonymize']['max_image_pixels']);
        self::assertSame([], $v['anonymize']['leak_allow']);
        self::assertFalse($v['anonymize']['allow_reproducible_hash']);
        self::assertFalse($v['import']['allow_full_access_roles'], 'full-access roles stay refused unless the rule file allows them');

        $off = expMcpDatasetRuleFile::fromString($this->wrap("[Dataset]\nMaxBytes=0\n[Seeds]\nNodeID[]=2"))->values();
        self::assertNull($off['dataset']['max_bytes'], 'MaxBytes=0 switches the limit off');
        $empty = expMcpDatasetRuleFile::fromString($this->wrap("[Dataset]\nMaxBytes=\n[Seeds]\nNodeID[]=2"))->values();
        self::assertSame(expMcpDatasetRuleFile::DEFAULT_MAX_BYTES, $empty['dataset']['max_bytes'], 'empty keeps the default');
    }

    public function testAllowFullAccessRolesIsABoolean(): void
    {
        $on = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nNodeID[]=2\n[Import]\nAllowFullAccessRoles=true"));
        self::assertSame([], $on->errors());
        self::assertTrue($on->values()['import']['allow_full_access_roles']);

        $bad = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nNodeID[]=2\n[Import]\nAllowFullAccessRoles=sometimes"));
        self::assertStringContainsString('true/false', implode("\n", $bad->errors()));

        $list = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nNodeID[]=2\n[Import]\nAllowFullAccessRoles[]=true"));
        self::assertStringContainsString('AllowFullAccessRoles=...', implode("\n", $list->errors()));
    }

    public function testKeepTypesOutsideTheKnownListAreErrors(): void
    {
        $file = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nNodeID[]=2\n[Anonymize]\nKeepTypes[]=ezinteger\nKeepTypes[]=ezstring"));
        self::assertStringContainsString("'ezstring' is not a datatype KeepTypes[] can keep", implode("\n", $file->errors()));
        $ok = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nNodeID[]=2\n[Anonymize]\nKeepTypes[]=ezinteger\nKeepTypes[]=ezdate"));
        self::assertSame([], $ok->errors());
        self::assertSame(['ezinteger', 'ezdate'], $ok->section('anonymize')['keep_types']);
    }

    public function testLeakAllowListsAreValidated(): void
    {
        $file = expMcpDatasetRuleFile::fromString($this->wrap(
            "[Seeds]\nNodeID[]=2\n[Anonymize]\nLeakAllow[]=info@example.org\nLeakAllowLocation[]=tables/x.json\nLeakAllowEmailDomain[]=Example.ORG\nMaxImagePixels=1000"
        ));
        self::assertSame([], $file->errors());
        $a = $file->section('anonymize');
        self::assertSame(['info@example.org'], $a['leak_allow']);
        self::assertSame(['tables/x.json'], $a['leak_allow_location']);
        self::assertSame(['example.org'], $a['leak_allow_email_domain']);
        self::assertSame(1000, $a['max_image_pixels']);

        $bad = expMcpDatasetRuleFile::fromString($this->wrap(
            "[Seeds]\nNodeID[]=2\n[Anonymize]\nLeakAllowLocation[]=a b\nLeakAllowEmailDomain[]=nodot\nLeakAllow[]=\nMaxImagePixels=0"
        ));
        $text = implode("\n", $bad->errors());
        foreach (['LeakAllowLocation', 'LeakAllowEmailDomain', 'LeakAllow[] needs', 'MaxImagePixels'] as $needle) {
            self::assertStringContainsString($needle, $text);
        }
    }

    public function testHashRuleWithAnExplicitSeedNeedsAllowReproducibleHash(): void
    {
        $body = "[Dataset]\nSeed=public\n[Seeds]\nNodeID[]=2\n[Table_t]\nMode=copy\nColumn[]=id\nColumn[]=mail\nKey[]=id\nReplace[mail]=hash\n";
        $refused = expMcpDatasetRuleFile::fromString($this->wrap($body));
        self::assertStringContainsString('AllowReproducibleHash=true', implode("\n", $refused->errors()));
        $allowed = expMcpDatasetRuleFile::fromString($this->wrap($body . "[Anonymize]\nAllowReproducibleHash=true\n"));
        self::assertSame([], $allowed->errors());
        $secret = expMcpDatasetRuleFile::fromString($this->wrap(str_replace("Seed=public\n", '', $body)));
        self::assertSame([], $secret->errors(), 'without Seed the hash is keyed with the run secret');
    }

    public function testTableKeyMustBeAColumn(): void
    {
        $file = expMcpDatasetRuleFile::fromString($this->wrap("[Seeds]\nNodeID[]=2\n[Table_t]\nMode=copy\nColumn[]=id\nKey[]=uid\nMaxRows=0"));
        $text = implode("\n", $file->errors());
        self::assertStringContainsString('Key[]=uid is not in Column[]', $text);
        self::assertStringContainsString('MaxRows', $text);
    }

    public function testMissingFileThrows(): void
    {
        $this->expectException(RuntimeException::class);
        expMcpDatasetRuleFile::fromFile('/nonexistent/rules.ini.append.php');
    }

    public function testWorksWithoutThePhpWrapper(): void
    {
        $file = expMcpDatasetRuleFile::fromString("[Seeds]\nNodeID[]=5\n");
        self::assertSame([], $file->errors());
        self::assertSame([5], $file->section('seeds')['node_id']);
    }
}
