<?php

/**
 * This file is part of Bonfire.
 *
 * (c) Lonnie Ezell <lonnieje@gmail.com>
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Bonfire\Content;

use Bonfire\Core\Uuid;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * What the stores need to write files under the content root: whole-file writes, moves, a lock per
 * collection or taxonomy, and ids.
 */
final readonly class ContentFiles
{
    private string $root;

    public function __construct(string $contentRoot)
    {
        $this->root = rtrim($contentRoot, '/') . '/';
    }

    /**
     * @phpstan-assert-if-true string $id
     */
    public static function isUuid(mixed $id): bool
    {
        return Uuid::isValid($id);
    }

    /**
     * Where an entry's file goes in the trash: `collections/<handle>/<file>` to `.trash/<handle>/<file>`.
     */
    public static function trashPath(string $path): string
    {
        return '.trash/' . substr($path, strlen('collections/'));
    }

    /**
     * Where a file in the trash came from, which is trashPath() the other way.
     */
    public static function livePath(string $trashPath): string
    {
        return 'collections/' . substr($trashPath, strlen('.trash/'));
    }

    public static function uuid(): string
    {
        return Uuid::v4();
    }

    /**
     * An entry file's text with a new id as the first line of its front matter, or front matter holding only an id
     * when it has none. The rest of the text is left as it was, comments included. Null when there's nothing to add
     * or the file is broken in a way the parser reports: it has an `id`, or its front matter is unclosed or isn't a mapping.
     */
    public static function withId(string $raw): ?string
    {
        if (! mb_check_encoding($raw, 'UTF-8')) {
            return null;
        }

        if (! str_starts_with($raw, '---')) {
            return "---\nid: " . self::uuid() . "\n---\n" . $raw;
        }

        if (preg_match(EntryParser::FRONT_MATTER, $raw, $matches, PREG_OFFSET_CAPTURE) !== 1 || ! self::lacksId($matches[1][0])) {
            return null;
        }

        // After the opening line, with that line's own line ending.
        $at  = $matches[1][1];
        $eol = substr($raw, $at - 2, 2) === "\r\n" ? "\r\n" : "\n";

        return substr_replace($raw, 'id: ' . self::uuid() . $eol, $at, 0);
    }

    /**
     * A term file's text with a new id as its first line, or null when it has an `id` or isn't a YAML mapping.
     */
    public static function withTermId(string $raw): ?string
    {
        return mb_check_encoding($raw, 'UTF-8') && self::lacksId($raw) ? 'id: ' . self::uuid() . "\n" . $raw : null;
    }

    /**
     * Writes the file whole to a temporary file and renames it into place, so no reader sees half of it.
     *
     * @param string $path from the content root
     *
     * @throws ContentException
     */
    public function write(string $path, string $raw): void
    {
        $file = $this->root . $path;
        $dir  = dirname($file);

        $this->makeFolder($dir);

        // Quietly, so that a folder that isn't writable ends in a ContentException rather than a PHP warning.
        $temp = @tempnam($dir, '.entry-');

        if ($temp === false) {
            throw new ContentException('The file could not be written.');
        }

        // tempnam() makes a file only its owner can read.
        chmod($temp, is_file($file) ? fileperms($file) & 0o777 : 0o666 & ~umask());

        if (file_put_contents($temp, $raw) !== strlen($raw) || ! @rename($temp, $file)) {
            @unlink($temp);

            throw new ContentException('The file could not be written.');
        }
    }

    /**
     * Writes an id into a file that has none, under the group's lock. The file is read again inside the lock,
     * so that two requests reindexing at once can't give it two ids.
     *
     * @param string                    $path   from the content root
     * @param string                    $group  the lock the stores take for the file
     * @param callable(string): ?string $withId withId() or withTermId()
     *
     * @return string|null the file's new text, or null when it had an id by the time the lock was taken
     *
     * @throws ContentException when the id can't be written
     */
    public function addId(string $path, string $group, callable $withId): ?string
    {
        return $this->locked($group, function () use ($path, $withId): ?string {
            $stamped = $withId((string) file_get_contents($this->root . $path));

            if ($stamped === null) {
                return null;
            }

            try {
                $this->write($path, $stamped);
            } catch (ContentException $e) {
                throw new ContentException('The file has no id, and the id could not be written to it.', 0, $e);
            }

            return $stamped;
        });
    }

    /**
     * Moves files, all of them or none: a move that fails puts back those already moved.
     *
     * @param array<string, string> $moves where each file goes by where it is, from the content root
     *
     * @throws ContentException
     */
    public function move(array $moves): void
    {
        $moved = [];

        try {
            foreach ($moves as $from => $to) {
                $this->makeFolder(dirname($this->root . $to));

                if (! @rename($this->root . $from, $this->root . $to)) {
                    throw new ContentException("{$from} could not be moved.");
                }

                $moved[$to] = $from;
            }
        } catch (ContentException $e) {
            foreach ($moved as $to => $from) {
                @rename($this->root . $to, $this->root . $from);
            }

            throw $e;
        }
    }

    /**
     * Runs a save with the group of files locked, so that two saves can't both pass their checks and one overwrite the other,
     * or two new files take the same URI. One lock for the group, so locks don't pile up as files do.
     * Every save, trash, restore, purge and tree move comes through here, so the cached pages are cleared
     * after each, even a refused one, since a change that failed halfway may still have changed files.
     *
     * @template T
     *
     * @param string        $group e.g. a collection's handle
     * @param callable(): T $save
     *
     * @return T
     *
     * @throws ContentException
     */
    public function locked(string $group, callable $save): mixed
    {
        $lock = WRITEPATH . 'cache/content-' . hash('sha256', $this->root . $group) . '.lock';
        $file = @fopen($lock, 'cb');

        if ($file === false || ! flock($file, LOCK_EX)) {
            throw new ContentException('The file could not be locked for writing.');
        }

        try {
            return $save();
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
            PageCache::clear();
        }
    }

    /**
     * Whether the YAML is a mapping with no `id` key.
     */
    private static function lacksId(string $yaml): bool
    {
        // Nearly every file has an id, so this spares them a parse the parser repeats.
        if (preg_match('/^id[ \t]*:/m', $yaml) === 1) {
            return false;
        }

        try {
            $data = Yaml::parse($yaml);
        } catch (ParseException) {
            return false;
        }

        return is_array($data) && ! array_is_list($data) && ! array_key_exists('id', $data);
    }

    /**
     * @throws ContentException
     */
    private function makeFolder(string $dir): void
    {
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new ContentException('The folder could not be created.');
        }
    }
}
