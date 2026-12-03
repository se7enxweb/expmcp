<?php
/**
 * settings/rad.ini.append.php: the registries expmcp declares for the
 * kernel's extension point survey are complete and point at things that exist.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ExpMcpTestSupport.php';

final class ExpMcpRadRegistriesTest extends TestCase
{
    private const FILE = __DIR__ . '/../../../settings/rad.ini.append.php';

    private const KEYS = ['expmcp_tools', 'expmcp_profiles', 'expmcp_profile_tools'];

    protected function setUp(): void
    {
        ExpMcpTestSupport::load();
    }

    /**
     * Sections of the file as name => [variable => value|list of values];
     * a "Name[]" line with no value is kept as an empty string.
     *
     * @return array<string, array<string, mixed>>
     */
    private function parse(): array
    {
        $this->assertFileExists(self::FILE);
        $sections = [];
        $current  = null;
        foreach (preg_split('/\R/', (string) file_get_contents(self::FILE)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === '<' || $line === '*/ ?>') {
                continue;
            }
            if (preg_match('/^\[(.+)\]$/', $line, $m)) {
                $current = $m[1];
                $sections[$current] = [];
                continue;
            }
            $this->assertNotNull($current, "Setting outside a block: $line");
            // "Name[]" on its own empties the array, as eZINI reads it
            if (preg_match('/^(\w+)\[\]$/', $line, $m)) {
                $sections[$current][$m[1]] = [];
                continue;
            }
            $pos = strpos($line, '=');
            $this->assertNotFalse($pos, "Not a setting: $line");
            $name  = substr($line, 0, $pos);
            $value = substr($line, $pos + 1);
            if (preg_match('/^(\w+)\[(\w*)\]$/', $name, $m)) {
                if ($m[2] === '') {
                    $sections[$current][$m[1]][] = $value;
                } else {
                    $sections[$current][$m[1]][$m[2]] = $value;
                }
            } else {
                $sections[$current][$name] = $value;
            }
        }

        return $sections;
    }

    public function testRegistriesAreListedWithoutAnEmptyLine(): void
    {
        $registries = $this->parse()['RegistrySettings']['Registries'] ?? [];
        $this->assertSame(self::KEYS, $registries);
        $this->assertNotContains('', $registries);
    }

    public function testEveryRegistryHasItsBlockWithTitleAndContext(): void
    {
        $sections = $this->parse();
        foreach (self::KEYS as $key) {
            $block = $sections['Registry_' . $key] ?? null;
            $this->assertIsArray($block, "Block for $key");
            $this->assertNotSame('', $block['Title'] ?? '', "Title of $key");
            $this->assertNotSame('', $block['Description'] ?? '', "Description of $key");
            $this->assertSame('extension/mcp/rad', $block['TranslationContext'] ?? null, "Context of $key");
            // extension/expmcp/<path> is a file of this extension, wherever the checkout lives
            $doc = (string) preg_replace('#^extension/expmcp/#', '', (string) $block['Doc']);
            $this->assertFileExists(dirname(__DIR__, 3) . '/' . $doc, "Doc of $key");
        }
    }

    public function testNoBlockWithoutAKey(): void
    {
        $blocks = array_filter(array_keys($this->parse()), static fn(string $s): bool => str_starts_with($s, 'Registry_'));
        $this->assertEqualsCanonicalizing(
            array_map(static fn(string $k): string => 'Registry_' . $k, self::KEYS),
            array_values($blocks)
        );
    }

    public function testListAndInTargetsExist(): void
    {
        $sections = $this->parse();
        $targets  = [$sections['Registry_expmcp_tools']['List']];
        $targets[] = substr($sections['Registry_expmcp_profile_tools']['Entries']['Tools'], strlen('in:'));
        $this->assertStringStartsWith('in:', $sections['Registry_expmcp_profile_tools']['Entries']['Tools']);

        foreach ($targets as $target) {
            $this->assertMatchesRegularExpression('/^\w+::\w+$/', $target);
            [$class, $member] = explode('::', $target);
            $this->assertTrue(class_exists($class), "Class $class");
            if (defined($target)) {
                continue;
            }
            $this->assertTrue(method_exists($class, $member), "Member $target");
            $method = new ReflectionMethod($class, $member);
            $this->assertTrue($method->isPublic() && $method->isStatic(), "$target is public static");
            $this->assertSame(0, $method->getNumberOfRequiredParameters(), "$target needs no arguments");
        }
    }

    public function testProfileRegistriesReadTheToolProfileBlocks(): void
    {
        $sections = $this->parse();
        foreach (['expmcp_profiles', 'expmcp_profile_tools'] as $key) {
            $this->assertSame('expmcp.ini', $sections['Registry_' . $key]['Ini']);
            $this->assertSame('ToolProfile_*', $sections['Registry_' . $key]['Section']);
        }
        $this->assertSame('disabled', $sections['Registry_expmcp_profile_tools']['InTotal']);
    }

    public function testEveryNativeToolClassExtendsTheBase(): void
    {
        $implements = $this->parse()['Registry_expmcp_tools']['Implements'];
        $this->assertSame('expMcpToolBase', $implements);
        foreach (expMcpToolTable::TOOLS as $name => $row) {
            $this->assertTrue(class_exists($row['class']), "Class of $name");
            $this->assertTrue(is_subclass_of($row['class'], $implements), "{$row['class']} extends $implements");
        }
    }

    /**
     * Every Title and Description of the file has a message in context
     * extension/mcp/rad: translated in eng-US and ger-DE, unfinished in
     * the template, and each catalogue is well-formed XML.
     */
    public function testTitlesAndDescriptionsAreInTheCatalogues(): void
    {
        $texts = [];
        foreach ($this->parse() as $name => $block) {
            if (strncmp($name, 'Registry_', 9) === 0) {
                $texts[] = $block['Title'];
                $texts[] = $block['Description'];
                $this->assertSame('extension/mcp/rad', $block['TranslationContext']);
            }
        }
        $this->assertCount(6, $texts);

        foreach (['eng-US', 'ger-DE', 'untranslated'] as $language) {
            $file = __DIR__ . "/../../../translations/$language/translation.ts";
            $dom  = new DOMDocument();
            $this->assertTrue($dom->load($file), "$language is well-formed");
            $xpath = new DOMXPath($dom);
            foreach ($texts as $text) {
                $nodes = $xpath->query('//context[name="extension/mcp/rad"]/message[source=' . $this->literal($text) . ']/translation');
                $this->assertSame(1, $nodes->length, "$language: $text");
                $translation = trim($nodes->item(0)->textContent);
                if ($language === 'untranslated') {
                    $this->assertSame('unfinished', $nodes->item(0)->getAttribute('type'));
                } else {
                    $this->assertNotSame('', $translation, "$language: $text");
                    $this->assertSame('', $nodes->item(0)->getAttribute('type'));
                }
                if ($language === 'ger-DE') {
                    $this->assertNotSame($text, $translation, "ger-DE differs from the source: $text");
                }
            }
        }
    }

    /** XPath string literal for a text that may contain both quote kinds. */
    private function literal(string $text): string
    {
        if (strpos($text, "'") === false) {
            return "'" . $text . "'";
        }
        $parts = explode("'", $text);
        return 'concat(' . implode(", \"'\", ", array_map(static fn ($p) => "'" . $p . "'", $parts)) . ')';
    }
}
