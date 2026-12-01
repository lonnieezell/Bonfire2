<?php

namespace Tests\Content;

use Bonfire\Content\Indexer;
use Bonfire\Content\ReindexResult;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Content\ContentTestCase;

/**
 * How the indexer gives a hand-written file with no id one, and writes it into the file.
 *
 * @internal
 */
final class IndexerIdsTest extends ContentTestCase
{
    private const NEW_FILE = 'collections/blog/2026-05-01.hello.md';

    /**
     * @param string $expected the file after, with {id} where its new id goes
     */
    #[DataProvider('provideGivesAnEntryWithNoIdAUuidAndWritesItToTheFile')]
    public function testGivesAnEntryWithNoIdAUuidAndWritesItToTheFile(string $contents, string $expected, string $title): void
    {
        $this->writeFile(self::NEW_FILE, $contents);

        $result = $this->reindex();

        $this->assertSame([], $result->errors);
        $this->assertSame([self::NEW_FILE], $result->stamped);
        $stamped = (string) file_get_contents($this->site . self::NEW_FILE);
        $this->assertSame(1, preg_match('/\A---\nid: (\S+)\n/', $stamped, $matches));
        $this->assertSame(str_replace('{id}', $matches[1], $expected), $stamped);
        $row = db_connect()->table('content_entries')->where('id', $matches[1])->get()->getRowArray();
        $this->assertSame([self::NEW_FILE, $title, hash('sha256', $stamped)], [$row['path'], $row['title'], $row['hash']]);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideGivesAnEntryWithNoIdAUuidAndWritesItToTheFile(): iterable
    {
        yield 'front matter with no id' => ["---\n# Shown in the tab\ntitle: Hello\n---\nBody\n", "---\nid: {id}\n# Shown in the tab\ntitle: Hello\n---\nBody\n", 'Hello'];

        yield 'plain Markdown' => ["Just Markdown.\n", "---\nid: {id}\n---\nJust Markdown.\n", 'hello'];
    }

    public function testASecondReindexLeavesTheStampedFileUnchanged(): void
    {
        $this->writeFile(self::NEW_FILE, "---\ntitle: Hello\n---\nBody\n");
        $this->reindex();
        $stamped = (string) file_get_contents($this->site . self::NEW_FILE);

        $result = $this->reindex();

        $this->assertSame($stamped, file_get_contents($this->site . self::NEW_FILE));
        $this->assertSame([], $result->stamped);
        $this->assertSame([0, 0, 0, 5], [$result->added, $result->updated, $result->removed, $result->unchanged]);
    }

    public function testAnIndexedEntryThatLosesItsIdGetsTheSameIdBack(): void
    {
        $path = 'collections/blog/2026-01-10.first-post.md';
        $id   = '11111111-1111-4111-8111-111111111111';
        $this->reindex();
        $this->writeFile($path, str_replace("id: {$id}\n", '', (string) file_get_contents($this->site . $path)));

        $result = $this->reindex();

        $this->assertSame([$path], $result->stamped);
        $this->assertStringStartsWith("---\nid: {$id}\n", (string) file_get_contents($this->site . $path));
        $this->assertSame([0, 0], [$result->added, $result->removed]);
    }

    public function testANewFileAtARenamedEntrysOldPathGetsANewId(): void
    {
        $path = 'collections/blog/2026-01-10.first-post.md';
        $this->reindex();
        rename($this->site . $path, $this->site . 'collections/blog/2026-01-10.better.md');
        $this->writeFile($path, "---\ntitle: In its place\n---\n");

        $result = $this->reindex();

        $this->assertSame([], $result->errors);
        $this->assertStringNotContainsString('11111111-1111-4111-8111-111111111111', (string) file_get_contents($this->site . $path));
        $this->seeInDatabase('content_entries', ['id' => '11111111-1111-4111-8111-111111111111', 'path' => 'collections/blog/2026-01-10.better.md']);
    }

    public function testGivesATermWithNoIdAUuid(): void
    {
        $this->useTags();
        $this->writeFile('taxonomies/tags/go.yaml', "title: Go\n");

        $result = $this->reindex();

        $this->assertSame([], $result->errors);
        $this->assertSame(['taxonomies/tags/go.yaml'], $result->stamped);
        $this->assertSame(1, preg_match('/\Aid: (\S+)\ntitle: Go\n\z/', (string) file_get_contents($this->site . 'taxonomies/tags/go.yaml'), $matches));
        $this->seeInDatabase('content_terms', ['id' => $matches[1], 'slug' => 'go']);
    }

    public function testReportsAFileWhoseIdCantBeWritten(): void
    {
        $this->writeFile(self::NEW_FILE, "---\ntitle: Hello\n---\n");
        chmod($this->site . 'collections/blog', 0555);

        try {
            $result = $this->reindex();
        } finally {
            chmod($this->site . 'collections/blog', 0775);
        }

        $this->assertSame([self::NEW_FILE], array_keys($result->errors));
        $this->assertStringContainsString('id could not be written', $result->errors[self::NEW_FILE]);
        $this->assertSame([], $result->stamped);
        $this->assertSame("---\ntitle: Hello\n---\n", file_get_contents($this->site . self::NEW_FILE));
        $this->seeNumRecords(4, 'content_entries', []);
    }

    #[DataProvider('provideReportsAFileWithNoIdAndLeavesItUnchanged')]
    public function testReportsAFileWithNoIdAndLeavesItUnchanged(string $path, bool $production, string $reason): void
    {
        mkdir($this->site . '.trash/blog', 0775, true);
        $this->writeFile($path, "---\ntitle: Hello\n---\n");

        $result = (new Indexer($this->site, $production))->reindex();

        $this->assertStringContainsString($reason, $result->errors[$path]);
        $this->assertSame([], $result->stamped);
        $this->assertSame("---\ntitle: Hello\n---\n", file_get_contents($this->site . $path));
    }

    /**
     * @return iterable<string, array{string, bool, string}>
     */
    public static function provideReportsAFileWithNoIdAndLeavesItUnchanged(): iterable
    {
        yield 'in production' => [self::NEW_FILE, true, 'Run php spark content:reindex in development and commit the file.'];

        yield 'in the trash' => ['.trash/blog/2026-05-01.hello.md', false, '`id`'];
    }

    private function reindex(): ReindexResult
    {
        return (new Indexer($this->site))->reindex();
    }
}
