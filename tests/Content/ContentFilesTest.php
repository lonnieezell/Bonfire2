<?php

namespace Tests\Content;

use Bonfire\Content\ContentFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class ContentFilesTest extends TestCase
{
    private const ID = '11111111-1111-4111-8111-111111111111';

    /**
     * @param string $expected the stamped text, with {id} where the new id goes
     */
    #[DataProvider('provideAddsAMissingId')]
    public function testAddsAMissingId(bool $term, string $raw, string $expected): void
    {
        $stamped = $term ? ContentFiles::withTermId($raw) : ContentFiles::withId($raw);

        $this->assertIsString($stamped);
        $this->assertMatchesRegularExpression('/id: (\S+)/', $stamped);
        preg_match('/id: (\S+)/', $stamped, $matches);
        $this->assertTrue(ContentFiles::isUuid($matches[1]));
        $this->assertSame(str_replace('{id}', $matches[1], $expected), $stamped);
    }

    /**
     * @return iterable<string, array{bool, string, string}>
     */
    public static function provideAddsAMissingId(): iterable
    {
        yield 'adds an id to front matter that has none' => [false, "---\ntitle: Hello\n---\nBody\n", "---\nid: {id}\ntitle: Hello\n---\nBody\n"];

        yield 'keeps comments and key order' => [
            false,
            "---\n# The page's heading\ntitle: Hello   # shown in the tab\nstatus: draft\n---\n\nBody with --- in it.\n",
            "---\nid: {id}\n# The page's heading\ntitle: Hello   # shown in the tab\nstatus: draft\n---\n\nBody with --- in it.\n",
        ];

        yield 'keeps Windows line endings' => [false, "---\r\ntitle: Hello\r\n---\r\nBody\r\n", "---\r\nid: {id}\r\ntitle: Hello\r\n---\r\nBody\r\n"];

        yield 'adds front matter to a plain Markdown file' => [false, "# Hello\n\nJust Markdown.\n", "---\nid: {id}\n---\n# Hello\n\nJust Markdown.\n"];

        yield 'matches the opening line of front matter whose body has other line endings' => [false, "---\ntitle: Hello\n---\nBody\r\n", "---\nid: {id}\ntitle: Hello\n---\nBody\r\n"];

        yield 'adds front matter with Windows line endings' => [false, "# Hello\r\n", "---\r\nid: {id}\r\n---\r\n# Hello\r\n"];

        yield 'adds an id to empty front matter' => [false, "---\n---\nBody\n", "---\nid: {id}\n---\nBody\n"];

        yield 'adds an id to front matter of only comments' => [false, "---\n# A note\n---\nBody\n", "---\nid: {id}\n# A note\n---\nBody\n"];

        yield 'adds an id to a term file' => [true, "# A tag\ntitle: PHP\n", "id: {id}\n# A tag\ntitle: PHP\n"];

        yield 'adds an id to a term with Windows line endings' => [true, "title: PHP\r\n", "id: {id}\r\ntitle: PHP\r\n"];

        yield 'adds an id to an empty term file' => [true, '', "id: {id}\n"];
    }

    public function testUsesTheIdItIsGiven(): void
    {
        $this->assertSame("---\nid: " . self::ID . "\ntitle: Hello\n---\n", ContentFiles::withId("---\ntitle: Hello\n---\n", self::ID));
        $this->assertSame('id: ' . self::ID . "\ntitle: PHP\n", ContentFiles::withTermId("title: PHP\n", self::ID));
    }

    #[DataProvider('provideLeavesAFileItCantStampAlone')]
    public function testLeavesAFileItCantStampAlone(bool $term, string $raw): void
    {
        $this->assertNull($term ? ContentFiles::withTermId($raw) : ContentFiles::withId($raw));
    }

    /**
     * @return iterable<string, array{bool, string}>
     */
    public static function provideLeavesAFileItCantStampAlone(): iterable
    {
        yield 'leaves a file with an id alone' => [false, "---\nid: " . self::ID . "\n---\nBody\n"];

        yield 'leaves a blank id alone' => [false, "---\nid:\n---\nBody\n"];

        yield 'leaves malformed YAML alone' => [false, "---\ntitle: [unclosed\n---\nBody\n"];

        yield 'leaves front matter that is not a mapping alone' => [false, "---\njust a string\n---\nBody\n"];

        yield 'leaves unclosed front matter alone' => [false, "---\ntitle: Hello\nNo closing line\n"];

        yield 'leaves a file that is not UTF-8 alone' => [false, "Just \xFF Markdown.\n"];

        yield 'leaves front matter after a byte order mark alone' => [false, "\u{FEFF}---\nid: " . self::ID . "\n---\nBody\n"];

        yield 'leaves front matter after a blank line alone' => [false, "\n---\ntitle: Hello\n---\nBody\n"];

        yield 'leaves a merge conflict alone' => [false, "<<<<<<< HEAD\n---\nid: " . self::ID . "\n---\n"];

        yield 'leaves flow-style front matter alone' => [false, "---\n{title: Hello}\n---\nBody\n"];

        yield 'leaves a term after a byte order mark alone' => [true, "\u{FEFF}id: " . self::ID . "\n"];

        yield 'leaves a term that starts a YAML document alone' => [true, "---\ntitle: PHP\n"];

        yield 'leaves a flow-style term alone' => [true, "{title: PHP}\n"];

        yield 'leaves a term with an id alone' => [true, 'id: ' . self::ID . "\ntitle: PHP\n"];

        yield 'leaves a term that is not a mapping alone' => [true, "- php\n- go\n"];

        yield 'leaves malformed term YAML alone' => [true, "title: [unclosed\n"];
    }
}
