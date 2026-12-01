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

use JsonException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * The order and nesting of a structured collection's entries, from trees/collections/<handle>.yaml:
 * a nested list of entry ids.
 */
final readonly class Structure
{
    use TreeFile;

    /**
     * @param list<array{id: string, children: list<mixed>}> $nodes
     */
    public function __construct(public array $nodes)
    {
    }

    /**
     * Where the tree file is, from the content root.
     */
    public static function path(string $handle): string
    {
        return "trees/collections/{$handle}.yaml";
    }

    /**
     * @throws ContentException when the file isn't a nested list of entry ids
     */
    public static function parse(string $raw): self
    {
        if (trim($raw) === '') {
            return new self([]);
        }

        try {
            $data = Yaml::parse($raw);
        } catch (ParseException $e) {
            throw new ContentException("Invalid YAML: {$e->getMessage()}", 0, $e);
        }

        return self::fromData($data);
    }

    /**
     * A tree posted by the editor, which names each entry once.
     *
     * @throws ContentException when the text isn't JSON for a nested list of entry ids
     */
    public static function fromJson(string $json): self
    {
        try {
            $tree = self::fromData(json_decode($json, true, 512, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            throw new ContentException('The tree is not valid JSON.');
        }

        $ids = $tree->ids();

        if (count($ids) !== count(array_unique($ids))) {
            throw new ContentException('The tree names an entry more than once.');
        }

        return $tree;
    }

    /**
     * @throws ContentException when it isn't a nested list of entries, each `id` a UUID and optionally `children`
     */
    private static function fromData(mixed $data): self
    {
        return new self(self::nodes($data));
    }

    /**
     * Every id the tree names.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        $ids = [];
        self::collectIds($this->nodes, $ids);

        return $ids;
    }

    /**
     * The ids below an entry, at any depth.
     *
     * @return list<string>
     */
    public function below(string $id): array
    {
        $ids = [];
        self::collectIds(self::locate($this->nodes, $id, null)['node']['children'] ?? [], $ids);

        return $ids;
    }

    /**
     * The id of the entry directly above this one, or null at the root or when the tree doesn't name it.
     */
    public function parentOf(string $id): ?string
    {
        return self::locate($this->nodes, $id, null)['parent'] ?? null;
    }

    /**
     * The tree with an entry added as the last child of another.
     */
    public function withChild(string $parent, string $id): self
    {
        return new self(self::appendTo($this->nodes, $parent, $id));
    }

    /**
     * The tree with an entry, and those below it, moved under another one, or to the root when the parent is null.
     *
     * @param int $position where it goes among its new siblings, from 0. Past the last one, it goes last.
     *
     * @throws ContentException when the tree doesn't name the entry or the parent, or the parent is below the entry
     */
    public function withMove(string $id, ?string $parent, int $position): self
    {
        $node = self::locate($this->nodes, $id, null)['node'] ?? null;

        if ($node === null) {
            throw new ContentException('The page to move is not in this collection.');
        }

        if ($parent !== null && ($parent === $id || in_array($parent, $this->below($id), true))) {
            throw new ContentException('A page can\'t go under itself.');
        }

        $nodes = self::without($this->nodes, $id);

        if ($parent === null) {
            array_splice($nodes, $position, 0, [$node]);

            return new self($nodes);
        }

        if (self::locate($nodes, $parent, null) === null) {
            throw new ContentException('The page to move it under is not in this collection.');
        }

        return new self(self::insertUnder($nodes, $parent, $position, $node));
    }

    /**
     * @param list<array{id: string, children: list<mixed>}> $nodes
     *
     * @return list<array{id: string, children: list<mixed>}>
     */
    private static function without(array $nodes, string $id): array
    {
        $kept = [];

        foreach ($nodes as $node) {
            if ($node['id'] !== $id) {
                $kept[] = ['id' => $node['id'], 'children' => self::without($node['children'], $id)];
            }
        }

        return $kept;
    }

    /**
     * @param list<array{id: string, children: list<mixed>}> $nodes
     * @param array{id: string, children: list<mixed>}       $node
     *
     * @return list<array{id: string, children: list<mixed>}>
     */
    private static function insertUnder(array $nodes, string $parent, int $position, array $node): array
    {
        foreach ($nodes as $i => $sibling) {
            if ($sibling['id'] === $parent) {
                array_splice($nodes[$i]['children'], $position, 0, [$node]);
            } else {
                $nodes[$i]['children'] = self::insertUnder($sibling['children'], $parent, $position, $node);
            }
        }

        return $nodes;
    }

    /**
     * @param list<array{id: string, children: list<mixed>}> $nodes
     *
     * @return list<array{id: string, children: list<mixed>}>
     */
    private static function appendTo(array $nodes, string $parent, string $id): array
    {
        foreach ($nodes as $i => $node) {
            if ($node['id'] === $parent) {
                $nodes[$i]['children'][] = ['id' => $id, 'children' => []];
            } else {
                $nodes[$i]['children'] = self::appendTo($node['children'], $parent, $id);
            }
        }

        return $nodes;
    }

    /**
     * @param list<array{id: string, children: list<mixed>}> $nodes
     *
     * @return array{node: array{id: string, children: list<mixed>}, parent: string|null}|null
     */
    private static function locate(array $nodes, string $id, ?string $parent): ?array
    {
        foreach ($nodes as $node) {
            if ($node['id'] === $id) {
                return ['node' => $node, 'parent' => $parent];
            }

            $found = self::locate($node['children'], $id, $node['id']);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param list<array{id: string, children: list<mixed>}> $nodes
     * @param list<string>                                   $ids
     */
    private static function collectIds(array $nodes, array &$ids): void
    {
        foreach ($nodes as $node) {
            $ids[] = $node['id'];
            self::collectIds($node['children'], $ids);
        }
    }

    /**
     * The tree holding exactly the entries given, each once. An id that has no entry is dropped and its
     * children move up to where it was, an id named twice stays where it first is, and an entry the tree
     * doesn't name goes last at the root.
     *
     * @param array<string, string> $slugs the slug of each entry, by id
     */
    public function arrange(array $slugs): self
    {
        $seen  = [];
        $nodes = self::keep($this->nodes, $slugs, $seen);

        foreach (array_keys($slugs) as $id) {
            if (! isset($seen[$id])) {
                $nodes[] = ['id' => $id, 'children' => []];
            }
        }

        return new self($nodes);
    }

    /**
     * Where each entry sits: its parent, its position among its siblings from 0, and its URI.
     *
     * @param array<string, string> $slugs the slug of each entry, by id
     *
     * @return array<string, array{parent_id: string|null, sort: int, uri: string|null}>
     */
    public function place(Collection $collection, array $slugs): array
    {
        $placed = [];

        self::walk($this->arrange($slugs)->nodes, null, '', $slugs, $collection, $placed);

        return $placed;
    }

    /**
     * @param list<array{id: string, children: list<mixed>}> $nodes
     * @param array<string, string>                          $slugs
     * @param array<string, true>                            $seen
     *
     * @return list<array{id: string, children: list<mixed>}>
     */
    private static function keep(array $nodes, array $slugs, array &$seen): array
    {
        $kept = [];

        foreach ($nodes as $node) {
            $id = $node['id'];

            if (isset($seen[$id])) {
                continue;
            }

            if (! isset($slugs[$id])) {
                array_push($kept, ...self::keep($node['children'], $slugs, $seen));

                continue;
            }

            $seen[$id] = true;
            $kept[]    = ['id' => $id, 'children' => self::keep($node['children'], $slugs, $seen)];
        }

        return $kept;
    }

    /**
     * @param list<array{id: string, children: list<mixed>}>                            $nodes
     * @param array<string, string>                                                     $slugs
     * @param array<string, array{parent_id: string|null, sort: int, uri: string|null}> $placed
     */
    private static function walk(array $nodes, ?string $parent, string $path, array $slugs, Collection $collection, array &$placed): void
    {
        foreach (array_values($nodes) as $sort => $node) {
            $slugPath = ltrim("{$path}/{$slugs[$node['id']]}", '/');

            $placed[$node['id']] = ['parent_id' => $parent, 'sort' => $sort, 'uri' => $collection->uriFor($slugPath)];

            self::walk($node['children'], $node['id'], $slugPath, $slugs, $collection, $placed);
        }
    }

    /**
     * @return list<array{id: string, children: list<mixed>}>
     *
     * @throws ContentException
     */
    private static function nodes(mixed $data): array
    {
        $data ??= [];

        if (! is_array($data) || ! array_is_list($data)) {
            throw new ContentException('The tree must be a list of entries.');
        }

        $nodes = [];

        foreach ($data as $node) {
            $id = is_array($node) ? ($node['id'] ?? null) : null;

            if (! is_string($id) || preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $id) !== 1) {
                throw new ContentException('Every entry in the tree needs an `id` that is a UUID.');
            }

            $nodes[] = ['id' => strtolower($id), 'children' => self::nodes($node['children'] ?? [])];
        }

        return $nodes;
    }
}
