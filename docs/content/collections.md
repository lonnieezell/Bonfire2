# Collections

A collection is a group of entries, like a blog. It has a config file at `content/collections/<handle>.yaml` and keeps
its entries in `content/collections/<handle>/`. Handles use letters, numbers, `-` and `_`. Subfolders aren't read.

## Collection config

```yaml
title: Blog
dated: true
sort: published_at desc
blueprints:
  - post
```

| Key | Default | What it does |
|---|---|---|
| `title` | The handle | The collection's name. |
| `dated` | `false` | Whether entries are dated. See [Filenames](#filenames). |
| `sort` | `published_at desc` if dated, otherwise `title asc` | The default order: `title`, `slug` or `published_at`, then `asc` or `desc`. |
| `blueprints` | None | The blueprints its entries can use. The first is the default. |
| `route` | None | The URI of its entries, such as `/blog/{slug}`. See [Routing](routing.md). |
| `template` | None | The view that renders its entries, such as `blog/show`. |
| `controller` | None | The method that handles its entries, such as `App\Controllers\Blog::show`. Can't be set with `template`. |
| `structure` | `false` | Keeps the entries in a tree, with URIs that follow their parents. See [Pages and structures](structure.md). |
| `max_depth` | None | How many levels a structured collection's tree can have. |
| `taxonomies` | None | The [taxonomies](taxonomies.md) its entries can be tagged with, such as `[tags]`. |
| `cache` | None | How many seconds guests get its pages from the cache, such as `3600`. See [Caching](routing.md#caching). |
| `fragments` | `false` | Makes its entries [fragments](fragments.md), reusable content for other pages. Can't be set with `route`. |

## Entries

An entry is a Markdown file that starts with a YAML front matter block:

```markdown
---
title: Hello world
tagline: Where it starts
---
The *Markdown* body.
```

| Key | Required | What it does |
|---|---|---|
| `id` | No, Bonfire adds one | A UUID. It identifies the entry across renames and moves, so it must be unique. |
| `title` | No | The entry's title, up to 255 characters. Defaults to the slug. |
| `status` | No | `draft` or `published`. Defaults to `published`. |
| `published_at` | No | When the entry goes live, such as `2026-10-27 09:00:00`. It's read in your app's timezone unless it has an offset (`+02:00`). Overrides the date in the filename. |
| `blueprint` | No | Overrides the collection's default blueprint. |

Any other keys are yours, and you read them with [`field()`](query_api.md#entries).

Leave out the `id` when you write an entry by hand. The next reindex outside production, by `php spark content:reindex`
or the [automatic reindex](the_index.md#in-development), makes one and writes it into the file as the first line of the
front matter. The rest of the file stays as you wrote it, and a Markdown file with no front matter gets a block holding
only the id. An entry that was indexed before and lost its `id` line gets the same id back, unless another file has it
now. Commit the file once it has its id. In production a file with no id isn't indexed, and the reindex says to
give it one in development. An `id` that's blank or isn't a UUID is an error everywhere, and is left for you to fix.

## Filenames

The filename gives the entry its slug. In a dated collection, `2026-10-27.hello-world.md` has the slug `hello-world` and
is published from midnight on 27 October 2026. A dated entry needs a date in its filename or a `published_at`, and is
reported by the reindex without one. In any other collection, the slug is the whole name, without `.md`.
