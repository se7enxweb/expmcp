<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * A dataset package comes from elsewhere and is untrusted. Hostile packages
 * built here must be refused before anything is written, or have the
 * dangerous part left out: datatypes that write settings or accounts, PHP
 * objects in serialized fields, object files with a foreign id, kernel
 * tables, script files, full-access roles and assignments to accounts of
 * the target. Database errors and failing steps must end in a rollback and
 * an answer, never in an open transaction, a stopped process or a loop.
 */
#[RequiresPhpExtension('zip')]
final class ExpMcpDatasetImportHardeningTest extends TestCase
{
    private string $tmp = '';

    /** @var expMcpDatasetStepsFakeStep[] */
    private array $steps = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/expmcp-hardening-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->tmp);
        $this->steps = [];
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
                $this->remove($path . '/' . $entry);
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }

    // ── fixtures ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $json path => data (encoded here)
     * @param array<string, string> $raw path => bytes
     * @param list<array{string, string}> $duplicates entries added a second time (name, bytes)
     */
    private function zip(array $json, array $raw = [], array $duplicates = []): string
    {
        foreach ($json as $path => $data) {
            $raw[$path] = json_encode($data, JSON_UNESCAPED_SLASHES);
        }
        $manifest = ['format' => 1, 'files' => []];
        foreach ($raw as $path => $content) {
            $manifest['files'][$path] = ['sha256' => hash('sha256', $content), 'bytes' => strlen($content)];
        }
        $path = $this->tmp . '/p-' . bin2hex(random_bytes(4)) . '.zip';
        $zip  = new ZipArchive();
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL));
        $zip->addFromString('manifest.json', json_encode($manifest));
        foreach ($raw as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        foreach ($duplicates as [$name, $content]) {
            // ZipArchive refuses a second entry of the same name; write it into the archive bytes.
            self::appendDuplicateEntry($path, $name, $content);
        }
        return $path;
    }

    /**
     * Rewrites a ZIP with one more stored entry of an existing name (a
     * second local header, central directory entry and an end record).
     */
    private static function appendDuplicateEntry(string $path, string $name, string $content): void
    {
        $data = (string)file_get_contents($path);
        $eocd = strrpos($data, "PK\x05\x06");
        $end  = unpack('vdisk/vcd_disk/ventries_disk/ventries/Vcd_size/Vcd_offset/vcomment', substr($data, $eocd + 4, 18));
        $central = substr($data, $end['cd_offset'], $end['cd_size']);
        $body    = substr($data, 0, $end['cd_offset']);

        $crc    = crc32($content);
        $offset = strlen($body);
        $local  = pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, strlen($content), strlen($content), strlen($name), 0) . $name . $content;
        $entry  = pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0, $crc, strlen($content), strlen($content),
                       strlen($name), 0, 0, 0, 0, 0, $offset) . $name;
        $body   .= $local;
        $central .= $entry;
        $eocdNew = pack('VvvvvVVv', 0x06054b50, 0, 0, $end['entries'] + 1, $end['entries'] + 1, strlen($central), strlen($body), 0);
        file_put_contents($path, $body . $central . $eocdNew);
    }

    /** A legitimate package: one folder class, two objects, one role. */
    private static function legit(): array
    {
        return [
            'objects/500.json' => ['id' => 500, 'remote_id' => 'o500', 'class_identifier' => 'folder',
                                   'attributes' => ['eng-GB' => ['name' => ['string' => 'A']]]],
            'objects/501.json' => ['id' => 501, 'remote_id' => 'o501', 'class_identifier' => 'folder',
                                   'attributes' => ['eng-GB' => ['name' => ['string' => 'B']]]],
            'classes/100.json' => ['id' => 100, 'remote_id' => 'c100', 'identifier' => 'folder',
                                   'serialized_name_list' => serialize(['eng-GB' => 'Folder', 'always-available' => 'eng-GB']),
                                   'attributes' => [['id' => 1000, 'identifier' => 'name', 'data_type_string' => 'ezstring']]],
            'languages.json'   => [['id' => 2, 'locale' => 'eng-GB']],
            'roles.json'       => [['id' => 10, 'name' => 'Editor', 'policies' => [['module' => 'content', 'function' => 'read']],
                                    'assignments' => [['contentobject_id' => 500]]]],
        ];
    }

    private function reader(array $json, array $raw = []): expMcpDatasetPackageReader
    {
        return expMcpDatasetPackageReader::open($this->zip($json, $raw), $this->tmp . '/run-' . bin2hex(random_bytes(4)) . '/package');
    }

    private function preflight(array $inventory, array $options = [], ?expMcpDatasetHardeningProbe $probe = null): array
    {
        return (new expMcpDatasetPreflight($probe ?? new expMcpDatasetHardeningProbe()))->check($inventory, $options + ['mode' => 'preserve']);
    }

    private static function codes(array $entries): array
    {
        return array_column($entries, 'code');
    }

    // ── C1: denied datatypes ───────────────────────────────────────────────

    public function testTheDeniedListCoversSettingsAccountsPackagesAndSubscriptions(): void
    {
        foreach (['ezinisetting', 'ezuser', 'ezpackage', 'ezsubtreesubscription', 'EZINISETTING'] as $datatype) {
            self::assertTrue(expMcpDatasetImportGuard::isDeniedDatatype($datatype), $datatype);
        }
        foreach (['ezstring', 'ezxmltext', 'ezimage', 'ezbinaryfile', 'ezobjectrelationlist', 'ezurl'] as $datatype) {
            self::assertFalse(expMcpDatasetImportGuard::isDeniedDatatype($datatype), $datatype);
        }
        foreach (expMcpDatasetDropHandler::TYPES as $datatype) {
            self::assertContains($datatype, expMcpDatasetImportGuard::deniedDatatypes(), 'what the export never writes, the import never takes');
        }
    }

    public function testAnIniSettingClassIsRefusedByThePreflight(): void
    {
        $json = self::legit();
        $json['classes/101.json'] = ['id' => 101, 'remote_id' => 'c101', 'identifier' => 'site_switch',
                                     'attributes' => [['id' => 1010, 'identifier' => 'setting', 'data_type_string' => 'ezinisetting',
                                                       'data_text1' => 'site.ini', 'data_text2' => 'DatabaseSettings', 'data_text3' => 'Server']]];
        $result = $this->preflight($this->reader($json)->inventory());

        self::assertFalse($result['ok']);
        self::assertContains('datatype-denied', self::codes($result['errors']));
        $error = $result['errors'][array_search('datatype-denied', self::codes($result['errors']), true)];
        self::assertSame('site_switch', $error['classes'][0]['class']);
        self::assertSame(['ezinisetting'], $error['classes'][0]['datatypes']);
    }

    public function testADeniedAttributeOfAClassTheTargetHoldsIsOnlyAWarning(): void
    {
        $json = self::legit();
        $json['classes/4.json'] = ['id' => 4, 'remote_id' => 'user-class', 'identifier' => 'user',
                                   'attributes' => [['id' => 12, 'identifier' => 'user_account', 'data_type_string' => 'ezuser']]];
        $probe = new expMcpDatasetHardeningProbe();
        $probe->records['class'][4] = 'user-class';

        $result = $this->preflight($this->reader($json)->inventory(), [], $probe);
        self::assertTrue($result['ok'], json_encode($result['errors']));
        self::assertContains('datatype-denied-kept', self::codes($result['warnings']));
    }

    public function testAnAccountValueOnTheAdministratorIsRefusedEvenWhenItsIdsMatch(): void
    {
        $json = self::legit();
        $json['objects/14.json'] = ['id' => 14, 'remote_id' => '1bb4fe25487f05527efa8bfd394cecc7', 'class_identifier' => 'user',
                                    'attributes' => ['eng-GB' => ['user_account' => [
                                        'serialized' => '<ezobject:attribute xmlns:ezobject="http://ez.no/object/"><account login="admin" email="x@example.invalid" password_hash="00" password_hash_type="2"/></ezobject:attribute>',
                                    ]]]];
        // The package does not even define the user class: the target's class decides.
        $probe = new expMcpDatasetHardeningProbe();
        $probe->records['object'][14] = '1bb4fe25487f05527efa8bfd394cecc7';
        $probe->classes['user'] = ['first_name' => 'ezstring', 'user_account' => 'ezuser'];

        $inventory = $this->reader($json)->inventory();
        $full = $this->preflight($inventory, ['default_object_ids' => [1, 4, 10, 11, 12, 13, 14]], $probe);
        self::assertFalse($full['ok']);
        $error = $full['errors'][array_search('object-denied', self::codes($full['errors']), true)];
        self::assertSame(14, $error['objects'][0]['object_id']);
        self::assertContains('user class', $error['objects'][0]['reasons']);

        $packageOnly = $this->preflight($inventory, ['package_only' => true], $probe);
        self::assertFalse($packageOnly['ok'], 'also a run of steps 4-8 refuses it');
        self::assertContains('object-denied', self::codes($packageOnly['errors']));
    }

    public function testAKernelObjectOfASettingsClassWithoutValuesIsLeftAloneNotRefused(): void
    {
        // The export drops ezinisetting and ezpackage values; the kernel's
        // template look (object 54, class 15) is in every cleandata target.
        $json = self::legit();
        $json['classes/15.json'] = ['id' => 15, 'remote_id' => 'template-look-class', 'identifier' => 'template_look',
                                    'attributes' => [['id' => 150, 'identifier' => 'site_package', 'data_type_string' => 'ezpackage'],
                                                     ['id' => 151, 'identifier' => 'title', 'data_type_string' => 'ezinisetting']]];
        $json['objects/54.json'] = ['id' => 54, 'remote_id' => 'template-look-object', 'class_identifier' => 'template_look',
                                    'attributes' => ['eng-GB' => ['title' => ['dropped' => true], 'site_package' => ['dropped' => true]]]];
        $probe = new expMcpDatasetHardeningProbe();
        $probe->records['class'][15]  = 'template-look-class';
        $probe->records['object'][54] = 'template-look-object';

        $inventory = $this->reader($json)->inventory();
        $held = $this->preflight($inventory, ['default_object_ids' => [54]], $probe);
        self::assertTrue($held['ok'], json_encode($held['errors']));
        self::assertContains('object-denied-kept', self::codes($held['warnings']));
        self::assertContains('datatype-denied-kept', self::codes($held['warnings']));

        $fresh = $this->preflight($inventory, ['mode' => 'remap']);
        self::assertFalse($fresh['ok'], 'created and published, it would run onPublish() of ezinisetting');
        self::assertContains('object-denied', self::codes($fresh['errors']));
    }

    public function testActiveContentFilesAreRejectedValuesNotARefusedPackage(): void
    {
        $json = self::legit();
        $json['objects/501.json']['attributes']['eng-GB']['image'] = [
            'serialized' => '<x/>', 'files' => ['k1' => ['package_path' => 'files/abc.svg', 'name' => 'file-1.svg']],
        ];
        $result = $this->preflight($this->reader($json, ['files/abc.svg' => '<svg/>'])->inventory());
        self::assertTrue($result['ok'], json_encode($result['errors']));
        self::assertContains('file-type-not-imported', self::codes($result['warnings']));
        self::assertFalse(expMcpDatasetImportGuard::packageFilePathAllowed('files/abc.svg'));
    }

    public function testTheClassStepRefusesDeniedAttributesAndSerializedObjects(): void
    {
        self::assertSame(['ezinisetting'], expMcpDatasetStepClasses::deniedDatatypesOf(
            ['attributes' => [['data_type_string' => 'ezstring'], ['data_type_string' => 'ezinisetting']]]));

        $hostile = ['id' => 5, 'identifier' => 'x', 'serialized_name_list' => 'O:8:"stdClass":0:{}', 'attributes' => []];
        self::assertSame('class-serialized-refused', expMcpDatasetStepClasses::refusal($hostile)['code']);

        $nested = ['id' => 5, 'identifier' => 'x', 'attributes' => [[
            'identifier' => 'a', 'data_type_string' => 'ezstring',
            'serialized_data_text' => serialize(['eng-GB' => new ArrayObject([1])]),
        ]]];
        self::assertSame('class-serialized-refused', expMcpDatasetStepClasses::refusal($nested)['code']);

        $fine = ['id' => 5, 'identifier' => 'x', 'serialized_name_list' => serialize(['eng-GB' => 'X', 'always-available' => 'eng-GB']),
                 'attributes' => [['identifier' => 'a', 'data_type_string' => 'ezstring', 'serialized_description_list' => '']]];
        self::assertNull(expMcpDatasetStepClasses::refusal($fine));
        self::assertSame(serialize(['eng-GB' => 'X', 'always-available' => 'eng-GB']),
                         expMcpDatasetStepClasses::sanitize($fine)['serialized_name_list']);
    }

    public function testTheClassCodecRefusesDeniedDatatypesAndObjectPayloadsBeforeTheKernel(): void
    {
        $def = ['format' => expMcpDatasetClassCodec::FORMAT, 'identifier' => 'site_switch',
                'attributes' => [['identifier' => 'setting', 'data_type_string' => 'ezinisetting']]];
        try {
            expMcpDatasetClassCodec::createClass($def);
            self::fail('a class with ezinisetting was created');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('ezinisetting', $e->getMessage());
        }

        $def = ['format' => expMcpDatasetClassCodec::FORMAT, 'identifier' => 'plain', 'serialized_name_list' => 'O:8:"stdClass":0:{}',
                'attributes' => [['identifier' => 'title', 'data_type_string' => 'ezstring']]];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('objects are refused');
        expMcpDatasetClassCodec::createClass($def);
    }

    public function testClassWriteFieldsRefuseAnObjectInSerializedDataText(): void
    {
        $ok = expMcpClassWriteTool::normaliseFields(['serialized_data_text' => serialize(['eng-GB' => 'x'])]);
        self::assertSame(serialize(['eng-GB' => 'x']), $ok['fields']['serialized_data_text']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('serialized_data_text');
        expMcpClassWriteTool::normaliseFields(['serialized_data_text' => 'O:8:"stdClass":0:{}']);
    }

    // ── I1: serialized fields ──────────────────────────────────────────────

    public function testSafeSerializedAcceptsTextListsOnly(): void
    {
        self::assertSame('', expMcpDatasetImportGuard::safeSerialized(null));
        self::assertSame(serialize(['eng-GB' => 'a']), expMcpDatasetImportGuard::safeSerialized(serialize(['eng-GB' => 'a'])));
        foreach (['O:8:"stdClass":0:{}', 'a:1:{i:0;O:8:"stdClass":0:{}}', 'C:11:"ArrayObject":21:{x:i:0;a:0:{};m:a:0:{}}',
                  'not serialized', serialize('a string'), serialize(5)] as $bad) {
            try {
                expMcpDatasetImportGuard::safeSerialized($bad);
                self::fail('accepted ' . $bad);
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testAnObjectPayloadInAClassIsRefusedByThePreflight(): void
    {
        $json = self::legit();
        $json['classes/100.json']['serialized_name_list'] = 'O:8:"stdClass":0:{}';
        $result = $this->preflight($this->reader($json)->inventory(), ['package_only' => true]);
        self::assertFalse($result['ok']);
        self::assertSame('serialized-refused', $result['errors'][0]['code']);
        self::assertSame([100], $result['errors'][0]['class_ids']);
    }

    // ── I7: preflight holes ────────────────────────────────────────────────

    public function testAnObjectFileWithAForeignIdIsRefused(): void
    {
        $json = self::legit();
        $json['objects/5.json'] = ['id' => 14, 'remote_id' => 'o5', 'class_identifier' => 'folder'];
        $reader = $this->reader($json);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('objects/5.json');
        $reader->inventory();
    }

    public function testAClassFileWithAForeignIdIsRefused(): void
    {
        $json = self::legit();
        $json['classes/7.json'] = ['id' => 4, 'identifier' => 'user', 'attributes' => []];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('classes/7.json');
        $this->reader($json)->inventory();
    }

    public function testShapesAreCheckedInsteadOfFailingWithATypeError(): void
    {
        $cases = [
            'roles.json'       => [['id' => 1, 'name' => ['x'], 'policies' => []]],
            'sections.json'    => ['not an object'],
            'languages.json'   => [['locale' => 'eng-GB']],
            'objects/500.json' => ['id' => 500, 'attributes' => ['eng-GB' => 'flat']],
        ];
        foreach ($cases as $file => $data) {
            $json = self::legit();
            $json[$file] = $data;
            try {
                $this->reader($json)->inventory();
                self::fail("{$file} was accepted");
            } catch (RuntimeException $e) {
                self::assertStringContainsString($file, $e->getMessage());
            }
        }
    }

    public function testADuplicateZipEntryIsRefused(): void
    {
        $path = $this->zip(self::legit(), [], [['roles.json', '[{"id":1,"name":"Administrator","policies":[{"module":"*","function":"*"}]}]']]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('twice');
        expMcpDatasetPackageReader::open($path, $this->tmp . '/dup/package');
    }

    // ── I10: files ─────────────────────────────────────────────────────────

    public function testFileNamesAreAllowListed(): void
    {
        foreach (['datei-1.pdf', 'a.JPG', 'report.docx', 'x.webp'] as $name) {
            self::assertTrue(expMcpDatasetImportGuard::fileNameAllowed($name), $name);
        }
        foreach (['datei-1.php', 'x.php.pdf', 'a.svg', 'a.html', 'x.phtml', '.htaccess', 'shell.phar', 'a.js', 'noext', 'a/b.pdf'] as $name) {
            self::assertFalse(expMcpDatasetImportGuard::fileNameAllowed($name), $name);
        }
        self::assertTrue(expMcpDatasetImportGuard::packageFilePathAllowed('files/0a1b.pdf'));
        foreach (['tables/x.pdf', 'files/../x.pdf', 'files/sub/x.pdf', '/etc/x.pdf', 'files/x.php', "files/x.pdf\n"] as $path) {
            self::assertFalse(expMcpDatasetImportGuard::packageFilePathAllowed($path), $path);
        }
    }

    public function testAScriptFileIsRefusedByThePreflightAndTheShim(): void
    {
        $json = self::legit();
        $json['objects/501.json']['attributes']['eng-GB']['file'] = [
            'serialized' => '<x/>', 'files' => ['k1' => ['package_path' => 'files/abc.pdf', 'name' => 'datei-1.php']],
        ];
        $result = $this->preflight($this->reader($json, ['files/abc.pdf' => '%PDF-1.4'])->inventory());
        self::assertFalse($result['ok']);
        self::assertContains('file-refused', self::codes($result['errors']));

        $dir = $this->tmp . '/shim';
        mkdir($dir . '/files', 0700, true);
        file_put_contents($dir . '/files/abc.pdf', '%PDF-1.4');
        file_put_contents($dir . '/files/abc.php', '<?php echo 1;');
        $shim = new expMcpDatasetPackageShim(expMcpDatasetPackageShim::MODE_IMPORT, $dir);
        $shim->setValueFiles(['k1' => ['package_path' => 'files/abc.pdf', 'name' => 'datei-1.php'],
                              'k2' => ['package_path' => 'files/abc.php', 'name' => 'datei-2.pdf'],
                              'k3' => 'tables/secret.json']);
        self::assertSame($dir . '/files/abc.pdf', $shim->simpleFilePath('k1'), 'a script name is never used; the package name is');
        self::assertNull($shim->simpleFilePath('k2'));
        self::assertNull($shim->simpleFilePath('k3'));
    }

    // ── I5: tables ─────────────────────────────────────────────────────────

    public function testTableNamesCannotSmuggleANewlineOrAKernelTable(): void
    {
        ExpMcpInstallation::requireKernel($this);
        self::assertFalse(expMcpDatasetTableImporter::isAllowedName("ezuser\n"));
        self::assertFalse(expMcpDatasetTableImporter::isAllowedName("project_log\n"));
        self::assertTrue(expMcpDatasetTableImporter::isAllowedName('project_log'));
        $kernel = expMcpDatasetTableImporter::kernelSchemaTables();
        self::assertIsArray($kernel);
        foreach (['ezuser', 'ezpending_actions', 'eznotificationevent', 'ezcontentbrowserecent', 'ezsession'] as $table) {
            self::assertContains($table, $kernel);
            self::assertFalse(expMcpDatasetTableImporter::isAllowedName($table), $table);
        }
        self::assertNull(expMcpDatasetTableImporter::kernelSchemaTables($this->tmp . '/missing.sql'));

        $importer = new expMcpDatasetTableImporter(new expMcpDatasetStepsFakeDb(), new expMcpDatasetRemap([], 'preserve'));
        try {
            $importer->truncate('ezpending_actions');
            self::fail('a kernel table was emptied');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('kernel table', $e->getMessage());
        }
    }

    public function testATableMarkedEmptyInThePackageIsNotTouchedWithoutARuleFile(): void
    {
        $plan = expMcpDatasetStepTables::plan(['project_log' => ['mode' => 'empty']], []);
        self::assertNull($plan['project_log']['spec']);
        self::assertSame('table-no-rule-file', $plan['project_log']['code']);
    }

    // ── I6: roles ──────────────────────────────────────────────────────────

    public function testRoleAssignmentsOutsideThePackageAndFullAccessAreFlagged(): void
    {
        $json = self::legit();
        $json['roles.json'] = [['id' => 2, 'name' => 'Administrator', 'policies' => [['module' => '*', 'function' => '*']],
                                'assignments' => [['contentobject_id' => 10]]]];
        $inventory = $this->reader($json)->inventory();

        $result = $this->preflight($inventory, ['roles' => true]);
        self::assertFalse($result['ok']);
        self::assertContains('role-assignment-outside-dataset', self::codes($result['errors']));
        self::assertContains('role-full-access-refused', self::codes($result['warnings']));

        $withoutStep5 = $this->preflight($inventory, ['roles' => false]);
        self::assertTrue($withoutStep5['ok'], 'only a run with step 5 cares about the roles');

        $allowed = $this->preflight($inventory, ['roles' => true, 'allow_full_access_roles' => true]);
        self::assertTrue($allowed['ok']);
        self::assertTrue(expMcpDatasetStepRoles::isFullAccess(['module' => '*', 'function' => '*']));
    }

    public function testCarriedIdsTheImportDidNotMapAreDroppedNotKept(): void
    {
        $remap = new expMcpDatasetRemap(['node' => [600 => 60], 'section' => [1 => 1]], 'remap');
        $remap->setCarried(['node' => [600, 601], 'section' => [1, 7]]);

        self::assertSame('/1/2/60/', $remap->pathString('/1/2/600/'));
        self::assertNull($remap->pathString('/1/2/601/'), 'node 601 was refused: the path must not point at the target node 601');
        self::assertNull($remap->idOrDrop('section', 7));
        self::assertSame(9, $remap->idOrDrop('section', 9), 'not carried: kept as a kernel default');
        self::assertSame(['node' => [601], 'section' => [7]], $remap->dropped());

        $partly = expMcpDatasetStepRoles::policyLimitations(['Section' => ['1', '7'], 'Subtree' => ['/1/2/600/']], $remap);
        self::assertNull($partly['refused']);
        self::assertSame(['Section' => ['1'], 'Subtree' => ['/1/2/60/']], $partly['limitations']);
        self::assertSame(1, $partly['dropped']);

        $wider = expMcpDatasetStepRoles::policyLimitations(['Section' => ['7']], $remap);
        self::assertNotNull($wider['refused'], 'a limitation without values would widen the policy');

        $badName = expMcpDatasetStepRoles::policyLimitations(["Section\n" => ['1']], $remap);
        self::assertNotNull($badName['refused']);
    }

    public function testPreserveCountsATargetRecordWithThePackageKeyAsImported(): void
    {
        $probe = new expMcpDatasetHardeningProbe();
        $probe->records['node'] = [2 => 'root-node', 600 => 'other'];
        $mapping = expMcpDatasetStepRoles::matchPreserved([], ['nodes' => [2 => ['remote_id' => 'root-node'], 600 => ['remote_id' => 'n600']]], $probe);
        self::assertSame(['node' => [2 => 2]], $mapping, 'node 600 of the target is another node: not mapped');
    }

    // ── I2, I3, I4: failures, transactions, retries ────────────────────────

    private function importer(array $options = [], ?expMcpDatasetStepsFakePackage $package = null, ?expMcpDatasetImportContext $context = null): expMcpDatasetImporter
    {
        $context  = $context ?? new expMcpDatasetImportContext('preserve', new expMcpDatasetIdAllocator('preserve'), ['TestUsers' => []]);
        $importer = new expMcpDatasetImporter($package ?? new expMcpDatasetStepsFakePackage(), $context,
                                              $options + ['probe' => new expMcpDatasetImportFakeProbe(), 'db' => new expMcpDatasetHardeningDb()]);
        foreach (range(1, 8) as $n) {
            if (!isset($this->steps[$n])) {
                $this->steps[$n] = new expMcpDatasetStepsFakeStep($n);
            }
            $importer->setStep($n, $this->steps[$n]);
        }
        return $importer;
    }

    public function testADatabaseErrorInsideAStepIsRolledBackAndReported(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $db = new expMcpDatasetHardeningDb();
        $this->steps[3] = new expMcpDatasetStepsFakeStep(3, [], null, function () use ($db): void {
            $db->begin();
            $db->failNext = true;
            $db->query('INSERT INTO ezcontentobject (id) VALUES (1)');
        });
        $result = $this->importer(['db' => $db])->run();

        self::assertFalse($result['done']);
        self::assertTrue($result['failed']);
        self::assertSame(3, $result['failed_step']);
        self::assertStringContainsString('Duplicate entry', $result['error']);
        self::assertSame(0, $db->transactionCounter(), 'no transaction is left open');
        self::assertSame(1, $db->rollbacks);
        self::assertSame([eZDB::ERROR_HANDLING_EXCEPTIONS], array_values(array_unique($db->modesDuringQueries)),
                         'database errors are exceptions while the importer runs');
        self::assertSame(eZDB::ERROR_HANDLING_STANDARD, $db->mode, 'and the previous mode is back afterwards');
        self::assertCount(0, $this->steps[4]->calls);
    }

    public function testAStepThatLeavesATransactionOpenFails(): void
    {
        $db = new expMcpDatasetHardeningDb();
        $this->steps[2] = new expMcpDatasetStepsFakeStep(2, [], null, function () use ($db): void {
            $db->begin();
        });
        $result = $this->importer(['db' => $db])->run();
        self::assertTrue($result['failed']);
        self::assertSame(2, $result['failed_step']);
        self::assertSame(0, $db->transactionCounter());
        self::assertCount(0, $this->steps[3]->calls, 'the next step never runs inside it');
    }

    public function testAFailingStepStaysFailedWhenResumedAndStopsAfterThreeTries(): void
    {
        $this->steps[2] = new expMcpDatasetStepsFakeStep(2, [], new RuntimeException('class table locked'));
        $importer = $this->importer();
        $first    = $importer->run();
        self::assertTrue($first['failed']);
        self::assertFalse($first['exhausted']);
        self::assertSame([2 => 1], $first['failures']);

        $importer = $this->importer(['state' => json_decode(json_encode($importer->state()), true)]);
        $second   = $importer->run();
        self::assertTrue($second['failed'], 'a resumed run reports the failure again instead of looping');
        self::assertSame('class table locked', $second['error']);
        self::assertTrue($second['steps'][2]['failed'], 'the merged result keeps the failure');
        self::assertFalse($second['exhausted']);

        $importer = $this->importer(['state' => json_decode(json_encode($importer->state()), true)]);
        $third    = $importer->run();
        self::assertTrue($third['exhausted']);
        $calls = count($this->steps[2]->calls);
        self::assertSame(expMcpDatasetImporter::MAX_STEP_FAILURES, $calls);

        $fourth = $this->importer(['state' => json_decode(json_encode($importer->state()), true)])->run();
        self::assertTrue($fourth['exhausted']);
        self::assertSame($calls, count($this->steps[2]->calls), 'an exhausted step is not run again');
        self::assertCount(0, $this->steps[3]->calls);
    }

    public function testASuccessAfterAFailureClearsIt(): void
    {
        $this->steps[2] = new expMcpDatasetStepsFakeStep(2, [], new RuntimeException('locked'));
        $importer = $this->importer();
        $importer->run();
        $state = json_decode(json_encode($importer->state()), true);

        $this->steps[2] = new expMcpDatasetStepsFakeStep(2);
        $result = $this->importer(['state' => $state])->run();
        self::assertTrue($result['done']);
        self::assertFalse($result['failed']);
        self::assertFalse($result['steps'][2]['failed']);
        self::assertNull($result['steps'][2]['error']);
    }

    public function testAHostilePackageIsRefusedBeforeAnyStep(): void
    {
        $package = new expMcpDatasetStepsFakePackage([], [
            'objects'         => [500 => 'o500'],
            'object_classes'  => [500 => 'site_switch'],
            'object_values'   => [500 => ['setting']],
            'class_ids'       => [101 => 'site_switch'],
            'class_datatypes' => ['site_switch' => ['setting' => 'ezinisetting']],
        ]);
        $result = $this->importer(['steps' => [4, 5, 6, 7, 8]], $package)->run();
        self::assertSame('The preflight refused the import.', $result['refused']);
        self::assertContains('object-denied', self::codes($result['preflight']['errors']));
        foreach ($this->steps as $step) {
            self::assertCount(0, $step->calls);
        }
    }

    public function testThePreflightErrorOfAnUnreadablePackageIsARefusal(): void
    {
        $package = new class () {
            public function inventory()
            {
                throw new RuntimeException('Package file roles.json is refused: it is not a list of JSON objects.');
            }

            public function readJson($relative, $default = null)
            {
                return $default;
            }

            public function directory()
            {
                return '/nonexistent';
            }

            public function objectIds()
            {
                return [];
            }
        };
        $importer = new expMcpDatasetImporter($package, new expMcpDatasetImportContext('preserve', new expMcpDatasetIdAllocator('preserve')),
                                              ['probe' => new expMcpDatasetImportFakeProbe(), 'db' => new expMcpDatasetHardeningDb()]);
        $result = $importer->run();
        self::assertSame('The preflight refused the import.', $result['refused']);
        self::assertSame('package-refused', $result['preflight']['errors'][0]['code']);
    }

    public function testTransactionHelperRollsBackToTheLevelItFound(): void
    {
        $db = new expMcpDatasetHardeningDb();
        try {
            expMcpDatasetImportGuard::transaction($db, function () use ($db): void {
                $db->query('INSERT INTO x VALUES (1)');
                throw new LogicException('boom');
            });
            self::fail('no exception');
        } catch (LogicException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        self::assertSame(0, $db->transactionCounter());
        self::assertSame(1, $db->rollbacks);

        self::assertSame(7, expMcpDatasetImportGuard::transaction($db, static fn () => 7));
        self::assertSame(1, $db->commits);
    }

    // ── minor ──────────────────────────────────────────────────────────────

    public function testExternalWildcardTargetsAreRecognised(): void
    {
        foreach (['https://evil.example/', '//evil.example/x', 'javascript:alert(1)', "\\\\evil", "content/view\n"] as $url) {
            self::assertTrue(expMcpDatasetImportGuard::isExternalUrl($url), $url);
        }
        foreach (['content/view/full/2', '/news/*', 'about-us'] as $url) {
            self::assertFalse(expMcpDatasetImportGuard::isExternalUrl($url), $url);
        }
    }

    public function testWeakTestUserPasswordsAreRefused(): void
    {
        self::assertNotNull(expMcpDatasetUserAccounts::weakPasswordReason('tester', 'short-1'));
        self::assertNotNull(expMcpDatasetUserAccounts::weakPasswordReason('tester-account', 'tester-account'));
        self::assertNotNull(expMcpDatasetUserAccounts::weakPasswordReason('a', 'Password123'));
        self::assertNotNull(expMcpDatasetUserAccounts::weakPasswordReason('a', 'changeme1234'));
        self::assertNotNull(expMcpDatasetUserAccounts::weakPasswordReason('a', 'aaaaaaaaaaaaaa'));
        self::assertNull(expMcpDatasetUserAccounts::weakPasswordReason('tester', 'Kq7-river-lamp'));
    }

    public function testAuditNamesWithATrailingNewlineAreNotAccepted(): void
    {
        $action = new ReflectionMethod(expMcpDatasetAudit::class, 'action');
        self::assertSame('dataset.import', $action->invoke(new expMcpDatasetAudit(), 'dataset.import'));
        self::assertSame('dataset.import', $action->invoke(new expMcpDatasetAudit(), "dataset.import\n"), 'trimmed, never kept');
        self::assertSame('dataset.unknown', $action->invoke(new expMcpDatasetAudit(), "dataset.import\nforged"));
    }

    public function testErrorHandlingIsRestoredEvenWhenTheCallThrows(): void
    {
        ExpMcpInstallation::requireKernel($this);
        $db = new expMcpDatasetHardeningDb();
        try {
            expMcpDatasetImportGuard::withDbExceptions($db, function () use ($db): void {
                self::assertSame(eZDB::ERROR_HANDLING_EXCEPTIONS, $db->mode);
                throw new RuntimeException('x');
            });
        } catch (RuntimeException $e) {
        }
        self::assertSame(eZDB::ERROR_HANDLING_STANDARD, $db->mode);
        self::assertSame(eZDB::ERROR_HANDLING_STANDARD, expMcpDatasetImportGuard::errorHandlingOf($db));
    }
}

if (!class_exists('expMcpDatasetHardeningProbe', false)) {
    /**
     * Target probe with class datatypes: kind => id => key, classes by identifier.
     */
    final class expMcpDatasetHardeningProbe implements expMcpDatasetTargetProbe, expMcpDatasetClassDatatypeProbe
    {
        /** @var array<string, array<int, string>> */
        public array $records = [];

        /** @var array<string, array<string, string>> */
        public array $classes = [];

        public function databaseType()
        {
            return 'mysql';
        }

        public function keysById($kind, array $ids)
        {
            return array_intersect_key($this->records[$kind] ?? [], array_flip($ids));
        }

        public function idsByKey($kind, array $keys)
        {
            $out = [];
            foreach ($this->records[$kind] ?? [] as $id => $key) {
                if (in_array($key, $keys, true)) {
                    $out[$key] = $id;
                }
            }
            return $out;
        }

        public function objectCountExcluding(array $ids)
        {
            return count(array_diff(array_keys($this->records['object'] ?? []), $ids));
        }

        public function languages()
        {
            return [2 => 'eng-GB'];
        }

        public function missingDatatypes(array $datatypes)
        {
            return [];
        }

        public function activeTriggers()
        {
            return [];
        }

        public function freeBytes()
        {
            return null;
        }

        public function classDatatypes(array $keys)
        {
            return array_intersect_key($this->classes, array_flip($keys));
        }
    }
}

if (!class_exists('expMcpDatasetHardeningDb', false)) {
    /**
     * eZDB look-alike with transactions and error handling: a failing query
     * inside a transaction rolls back and throws in exception mode, as
     * eZDBInterface::reportError() does (in standard mode the real one would
     * stop the process).
     */
    final class expMcpDatasetHardeningDb
    {
        public int $mode = 1;

        public int $counter = 0;

        public int $rollbacks = 0;

        public int $commits = 0;

        public bool $failNext = false;

        /** @var int[] */
        public array $modesDuringQueries = [];

        protected $errorHandling = 1;

        public function databaseName()
        {
            return 'mysql';
        }

        public function setErrorHandling($mode)
        {
            $this->mode = (int)$mode;
            $this->errorHandling = (int)$mode;
        }

        public function transactionCounter()
        {
            return $this->counter;
        }

        public function begin()
        {
            $this->counter++;
            return true;
        }

        public function commit()
        {
            $this->counter = max(0, $this->counter - 1);
            $this->commits++;
            return true;
        }

        public function rollback()
        {
            $this->counter = 0;
            $this->rollbacks++;
            return true;
        }

        public function query($sql)
        {
            $this->modesDuringQueries[] = $this->mode;
            if ($this->failNext) {
                $this->failNext = false;
                if ($this->counter > 0) {
                    $this->rollback();
                    if ($this->mode === eZDB::ERROR_HANDLING_EXCEPTIONS) {
                        throw new eZDBException("Duplicate entry '1' for key 'PRIMARY'", 1062);
                    }
                    throw new LogicException('eZDB would stop the process here (exit) in standard error handling.');
                }
                return false;
            }
            return true;
        }

        public function arrayQuery($sql)
        {
            if (str_starts_with($sql, 'SELECT MAX(id) AS max_id FROM eznotificationevent')) {
                return [['max_id' => 0]];
            }
            return [];
        }

        public function escapeString($value)
        {
            return addslashes((string)$value);
        }
    }
}
