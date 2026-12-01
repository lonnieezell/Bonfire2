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

/**
 * Gives the live entry and term files a reindex reads an id when they have none, and writes it into the file.
 * In production it reports them instead, because a deploy that replaces the files would give them a new id each time.
 */
final class IdStamper
{
    /**
     * The files given an id, from the content root.
     *
     * @var list<string>
     */
    public array $stamped = [];

    /**
     * @param string                $root    the content root, with a trailing slash
     * @param array<string, string> $indexed the ids of the live entries in the index, by path, from before the reindex
     */
    public function __construct(
        private readonly string $root,
        private readonly bool $production,
        private readonly array $indexed,
    ) {
    }

    /**
     * The file's text, after writing an id into it if it has none.
     *
     * @param string                             $group  the lock the stores take for the file
     * @param callable(string, ?string): ?string $withId the file's text with the id (a new one when null) added, or null when there's none to add
     *
     * @throws ContentException in production, or when the id can't be written
     */
    public function read(string $path, string $group, callable $withId): string
    {
        $raw = (string) file_get_contents($this->root . $path);

        if ($withId($raw, null) === null) {
            return $raw;
        }

        if ($this->production) {
            throw new ContentException('The file needs an id. Run php spark content:reindex in development and commit the file.');
        }

        $id      = $this->reusableId($path);
        $stamped = (new ContentFiles($this->root))->addId($path, $group, static fn (string $raw): ?string => $withId($raw, $id));

        if ($stamped === null) {
            return (string) file_get_contents($this->root . $path);
        }

        $this->stamped[] = $path;

        return $stamped;
    }

    /**
     * The id the index has for an entry at this path, so that a file that loses its id gets the same one back.
     * Null when there's none, or when an entry file still has it, as one renamed by hand does.
     */
    private function reusableId(string $path): ?string
    {
        $id = $this->indexed[$path] ?? null;

        if ($id === null) {
            return null;
        }

        helper('filesystem');

        // The file at $path has no id, so it can't be the one that matches.
        foreach ([...get_filenames($this->root . 'collections', true), ...get_filenames($this->root . '.trash', true)] as $file) {
            if (str_ends_with($file, '.md') && str_contains((string) file_get_contents($file), $id)) {
                return null;
            }
        }

        return $id;
    }
}
