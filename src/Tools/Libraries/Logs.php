<?php

/**
 * This file is part of Bonfire.
 *
 * (c) Lonnie Ezell <lonnieje@gmail.com>
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Bonfire\Tools\Libraries;

use Generator;

/**
 * Provides view cells for Users
 */
class Logs
{
    public const MAX_LOG_SIZE           = 52428800; // 50MB
    public const MAX_STRING_LENGTH      = 300; // 300 chars
    public const LOG_LINE_START_PATTERN = '/((DEBUG)|(INFO)|(NOTICE)|(WARNING)|(ERROR)|(CRITICAL)|(ALERT)|(EMERGENCY))[\\s\\-\\d:\\.\\/]+(-->)/';
    public const LOG_DATE_PATTERN       = ['/^((DEBUG)|(INFO)|(NOTICE)|(WARNING)|(ERROR)|(CRITICAL)|(ALERT)|(EMERGENCY))\\s\\-\\s/', '/\\s(-->)/'];
    public const LOG_LEVEL_PATTERN      = '/^((DEBUG)|(INFO)|(NOTICE)|(WARNING)|(ERROR)|(CRITICAL)|(ALERT)|(EMERGENCY))/';

    private static array $levelsIcon = [
        'DEBUG'     => 'fas fa-bug',
        'INFO'      => 'fas fa-info-circle',
        'NOTICE'    => 'fas fa-info-circle',
        'WARNING'   => 'fas fa-times',
        'ERROR'     => 'fas fa-times',
        'CRITICAL'  => 'fas fa-exclamation-triangle',
        'ALERT'     => 'fas fa-exclamation-triangle',
        'EMERGENCY' => 'fas fa-exclamation-triangle',
    ];
    private static array $levelClasses = [
        'DEBUG'     => 'warning',
        'INFO'      => 'info',
        'NOTICE'    => 'info',
        'WARNING'   => 'warning',
        'ERROR'     => 'danger',
        'CRITICAL'  => 'danger',
        'ALERT'     => 'danger',
        'EMERGENCY' => 'danger',
    ];

    /**
     * This function will process the logs. Extract the log level, icon class and other information
     * from each line of log and then arrange them in another array that is returned to the view for processing
     *
     * @params logs. The raw logs as read from the log file
     *
     * @param mixed $file
     *
     * @return array. An [[], [], [] ...] where each element is a processed log line
     * */
    public function processFileLogs($file)
    {
        return iterator_to_array($this->entries($file), false);
    }

    /**
     * The parsed entries of a log file, read one line at a time.
     * Lines that don't start an entry are added to the previous entry's `extra`.
     *
     * @return Generator<int, array>
     */
    public function entries(string $file): Generator
    {
        $entry = null;

        foreach ($this->lines($file) as $line) {
            $logLineStart = $this->getLogLineStart($line);

            if ($logLineStart !== '') {
                // this is actually the start of a new log and not just another line from previous log
                if ($entry !== null) {
                    yield $entry;
                }

                $level = $this->getLogLevel($logLineStart);
                $entry = [
                    'level' => $level,
                    'date'  => $this->getLogDate($logLineStart),
                    'icon'  => self::$levelsIcon[$level],
                    'class' => self::$levelClasses[$level],
                ];

                $logMessage = preg_replace(self::LOG_LINE_START_PATTERN, '', $line);

                if (strlen((string) $logMessage) > self::MAX_STRING_LENGTH) {
                    $entry['content'] = substr((string) $logMessage, 0, self::MAX_STRING_LENGTH);
                    $entry['extra']   = substr((string) $logMessage, (self::MAX_STRING_LENGTH + 1));
                } else {
                    $entry['content'] = $logMessage;
                }
            } elseif ($entry !== null) {
                // this log line is a continuation of previous logline
                // so let's add them as extra
                $entry['extra'] = ($entry['extra'] ?? '') . "\n" . $line;
            }
        }

        if ($entry !== null) {
            yield $entry;
        }
    }

    /**
     * The non-empty lines of a file, without their line endings, read one at a time.
     *
     * @return Generator<int, string>
     */
    public function lines(string $file): Generator
    {
        $handle = fopen($file, 'rb');

        if ($handle === false) {
            return;
        }

        try {
            while (($line = fgets($handle)) !== false) {
                $line = rtrim($line, "\r\n");

                if ($line !== '') {
                    yield $line;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The number of entries per level, most severe level first, levels without entries left out.
     *
     * @param mixed $filePath
     *
     * @return array<string, int>
     */
    public function levelCounts($filePath): array
    {
        $counts = array_fill_keys(array_keys(self::$levelClasses), 0);

        // Count each entry once, by the level that starts it
        foreach ($this->lines($filePath) as $line) {
            $logLineStart = $this->getLogLineStart($line);

            if ($logLineStart !== '') {
                $counts[$this->getLogLevel($logLineStart)]++;
            }
        }

        return array_reverse(array_filter($counts, static fn ($value) => $value > 0));
    }

    /**
     * The Bootstrap color class ("danger", "info", ...) of a level.
     */
    public static function levelClass(string $level): string
    {
        return self::$levelClasses[$level];
    }

    public function countLogLevels($filePath): string
    {
        // Transform the array into a string with color codes
        $result = [];

        foreach ($this->levelCounts($filePath) as $level => $count) {
            $class    = self::$levelClasses[$level];
            $result[] = '<span class="text-' . $class . '">' . $level . '</span>: ' . $count;
        }

        return strtolower(implode(', ', $result));
    }

    /**
     * returns an array of the file contents
     * each element in the array is a line
     * in the underlying log file
     *
     * @returns array | each line of file contents is an entry in the returned array.
     *                 Empty when the file is empty or too large to read.
     *
     * @params complete fileName
     *
     * @param mixed $fileName
     * */
    public function getLogs($fileName): array
    {
        $size = filesize($fileName);
        if (! $size || $size > self::MAX_LOG_SIZE) {
            return [];
        }

        return file($fileName, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    }

    /**
     * This function will paginate logs files lines or logs files.
     *
     * Reads $logs once, keeping only the requested page.
     *
     * @param iterable $logs.  The log entries or log files.
     * @param int      $limit. Number of results per page.
     * @param int      $page.  The page to return, starting at 1.
     *
     * @return array with pager object, the page's items and the total number of items.
     */
    public function paginateLogs(iterable $logs, int $limit, int $page = 1)
    {
        $pager  = service('pager');
        $offset = ($page > 1) ? ($page - 1) * $limit : 0;
        $total  = 0;
        $slice  = [];

        foreach ($logs as $log) {
            if ($total >= $offset && $total < $offset + $limit) {
                $slice[] = $log;
            }
            $total++;
        }

        $pager->makeLinks($page, $limit, $total);

        return ['pager' => $pager, 'logs' => $slice, 'total' => $total];
    }

    /**
     * extract the log level from the logLine
     *
     * @param string $logLineStart - The single line that is the start of log line.
     *                             extracted by getLogLineStart()
     *
     * @return string Log level e.g. ERROR, DEBUG, INFO
     * */
    private function getLogLevel($logLineStart)
    {
        preg_match(self::LOG_LEVEL_PATTERN, $logLineStart, $matches);

        return $matches[0];
    }

    private function getLogDate($logLineStart)
    {
        return preg_replace(self::LOG_DATE_PATTERN, '', (string) $logLineStart);
    }

    private function getLogLineStart($logLine)
    {
        preg_match(self::LOG_LINE_START_PATTERN, (string) $logLine, $matches);
        if ($matches !== []) {
            return $matches[0];
        }

        return '';
    }
}
