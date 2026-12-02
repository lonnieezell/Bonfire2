<?php

namespace Tests\Tools;

use Bonfire\Tools\Libraries\Logs;
use Bonfire\Tools\Libraries\LogStore;
use Tests\Support\TestCase;

/**
 * @internal
 */
final class LogStoreTest extends TestCase
{
    private string $dir;
    private LogStore $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/bonfire-logs-' . uniqid('', true) . '/';
        mkdir($this->dir);

        $this->store = new LogStore($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '*'));
        rmdir($this->dir);

        parent::tearDown();
    }

    private function writeLog(string $name, string $content = ''): void
    {
        file_put_contents($this->dir . $name, $content);
    }

    public function testNamesListsOnlyLogFilesNewestFirst()
    {
        $this->writeLog('log-2024-01-01.log', 'x');
        $this->writeLog('log-2024-03-01.log', 'x');
        $this->writeLog('log-2024-02-01.log', 'x');
        $this->writeLog('index.html', 'x');
        $this->writeLog('notes.txt', 'x');

        $this->assertSame(
            ['log-2024-03-01', 'log-2024-02-01', 'log-2024-01-01'],
            $this->store->names(),
        );
    }

    public function testHasOnlyAcceptsExistingValidNames()
    {
        $this->writeLog('log-2024-01-01.log', 'x');
        $this->writeLog('secret.log', 'x');

        $this->assertTrue($this->store->has('log-2024-01-01'));
        $this->assertFalse($this->store->has('log-2024-01-02'));
        $this->assertFalse($this->store->has('secret'));
        $this->assertFalse($this->store->has('../bonfire-logs/log-2024-01-01'));
        $this->assertFalse($this->store->has(''));
    }

    public function testLevelCountsCountLevelsAtTheStartOfALineOnly()
    {
        $this->writeLog('log-2024-01-01.log', implode("\n", [
            'INFO - 2024-01-01 10:00:00 --> The ERROR word is just text here',
            'ERROR - 2024-01-01 10:00:01 --> Something broke',
            '#0 stack trace line mentioning CRITICAL',
            'ERROR - 2024-01-01 10:00:02 --> Again',
        ]));

        $this->assertSame(['ERROR' => 2, 'INFO' => 1], $this->store->levelCounts('log-2024-01-01'));
    }

    public function testLevelCountsOfEmptyFileIsEmpty()
    {
        $this->writeLog('log-2024-01-01.log');

        $this->assertSame([], $this->store->levelCounts('log-2024-01-01'));
    }

    public function testEntriesParsesLevelsAndContinuationLines()
    {
        $this->writeLog('log-2024-01-01.log', implode("\n", [
            'ERROR - 2024-01-01 10:00:01 --> Something broke',
            '#0 stack trace line',
            'INFO - 2024-01-01 10:00:02 --> All fine',
        ]));

        $entries = iterator_to_array($this->store->entries('log-2024-01-01'), false);

        $this->assertCount(2, $entries);
        $this->assertSame('ERROR', $entries[0]['level']);
        $this->assertStringContainsString('#0 stack trace line', (string) $entries[0]['extra']);
        $this->assertSame('INFO', $entries[1]['level']);
    }

    public function testEntriesOfEmptyFileIsEmpty()
    {
        $this->writeLog('log-2024-01-01.log');

        $this->assertSame([], iterator_to_array($this->store->entries('log-2024-01-01'), false));
    }

    public function testIssue910ReadsLogFilesLargerThanTheOldSizeCap()
    {
        // ~51MB of long INFO entries, one ERROR at the end
        $handle = fopen($this->dir . 'log-2024-01-01.log', 'wb');
        $entry  = 'INFO - 2024-01-01 10:00:00 --> ' . str_repeat('x', 8160) . "\n";
        $chunk  = str_repeat($entry, 128);

        for ($i = 0; $i < 51; $i++) {
            fwrite($handle, $chunk);
        }
        fwrite($handle, "ERROR - 2024-01-01 10:00:01 --> Last one\n#0 stack trace line\n");
        fclose($handle);

        $this->assertGreaterThan(Logs::MAX_LOG_SIZE, filesize($this->dir . 'log-2024-01-01.log'));
        $this->assertSame(['ERROR' => 1, 'INFO' => 51 * 128], $this->store->levelCounts('log-2024-01-01'));
        // Counting the generator reads every entry without keeping them
        $entries = iterator_count($this->store->entries('log-2024-01-01'));
        $this->assertSame(51 * 128 + 1, $entries);
    }

    public function testCountingLevelsOfALargeLogKeepsMemoryFlat()
    {
        $content = str_repeat("INFO - 2024-01-01 10:00:00 --> a line of log text\n#0 a stack trace line\n", 70000);
        $this->writeLog('log-2024-01-01.log', $content);
        unset($content);

        memory_reset_peak_usage();
        $before = memory_get_peak_usage();

        $this->store->levelCounts('log-2024-01-01');

        $this->assertLessThan(1024 * 1024, memory_get_peak_usage() - $before);
    }

    public function testNeighboursPointToTheAdjacentFiles()
    {
        $this->writeLog('log-2024-01-01.log', 'x');
        $this->writeLog('log-2024-01-02.log', 'x');
        $this->writeLog('log-2024-01-03.log', 'x');

        $middle = $this->store->neighbours('log-2024-01-02');

        $this->assertSame('log-2024-01-01', $middle['prev']['link']);
        $this->assertSame('log-2024-01-03', $middle['next']['link']);
        $this->assertSame('2024-01-02', $middle['curr']['label']);

        $first = $this->store->neighbours('log-2024-01-01');

        $this->assertNull($first['prev']['link']);
        $this->assertSame('log-2024-01-02', $first['next']['link']);
    }

    public function testDeleteRemovesOnlyValidExistingLogs()
    {
        $this->writeLog('log-2024-01-01.log', 'x');
        $this->writeLog('log-2024-01-02.log', 'x');
        $this->writeLog('index.html', 'x');

        $deleted = $this->store->delete(['log-2024-01-01', 'index.html', '../index', 'log-2030-01-01']);

        $this->assertSame(1, $deleted);
        $this->assertFileDoesNotExist($this->dir . 'log-2024-01-01.log');
        $this->assertFileExists($this->dir . 'log-2024-01-02.log');
        $this->assertFileExists($this->dir . 'index.html');
    }

    public function testDeleteAllKeepsNonLogFiles()
    {
        $this->writeLog('log-2024-01-01.log', 'x');
        $this->writeLog('log-2024-01-02.log', 'x');
        $this->writeLog('index.html', 'x');

        $this->assertSame(2, $this->store->deleteAll());
        $this->assertSame([], $this->store->names());
        $this->assertFileExists($this->dir . 'index.html');
    }
}
