# Pages and structures

A collection with a **structure** keeps its entries in a tree, such as the pages of a site. Each entry has a place in
the order and a parent, and its URI follows its parents: the page `team` under `about` is served at `/about/team`.

## Turning it on

Add `structure: true` to the collection's config, and a `route` so the entries have URIs:

```yaml
title: Pages
structure: true
max_depth: 3
route: /{slug}
blueprints:
  - page
template: page
```

| Key | Default | What it does |
|---|---|---|
| `structure` | `false` | Whether the collection has a tree. |
| `max_depth` | None | How many levels the tree can have, counting the root as the first. `max_depth: 1` means no nesting. Must be a whole number of at least 1. |
| `route` | None | Where the URIs start. `{slug}` stands for the entry's slug and those of its parents, so `/{slug}` gives `/about/team` and `/docs/{slug}` gives `/docs/about/team`. Without a `route`, entries have a place in the tree but no URI. |

Run `php spark content:reindex` afterwards, because an entry's URI is stored in the index.

## The tree file

The order and nesting live in `content/trees/collections/<handle>.yaml`, apart from the entry files. It is a nested list
of entry ids, with the entries below another under `children`:

```yaml
- id: 0f8b4e2c-6a1d-4c3e-9b7a-2d5f1e8c4a90   # home
- id: 5c1e9a7b-3d24-4f68-8a0e-71b2c9d4e6f3   # about
  children:
    - id: 9a3d7e51-2b86-4c0f-a1d9-4e8f6b2c7a15   # team
    - id: e2f40b68-9c37-4d15-b8a2-6d1c3f7e9054   # history
```

The ids are those in the entries' front matter, so an entry keeps its place when you rename or move its file. The
reindex reads the file and writes three columns for each entry:

- `parent_id`, the id of the entry above it, or null at the root.
- `sort`, its position among its siblings, from 0.
- `uri`, built from the slugs of the entry and its parents, such as `/about/team`.

The tree file is optional and forgiving:

- An entry the file doesn't name is still indexed, at the end of the root, in the order of its file path. Nothing is lost
  by adding an entry file by hand.
- An id with no entry file, in `collections/` or `.trash/`, is skipped, and its children move up to where it was.
- An id named twice keeps its first place.
- A file that isn't valid is reported by the reindex, and every entry goes to the root until you fix it.

The reindex never writes the tree file. The admin does.

### Serving nested URIs

With [`$autoRoute`](routing.md) on, `/about/team` finds the entry with that URI in one index lookup, like any other URI.
`content()->findByUri('/about/team')` does too. Give the collection a `template` or `controller` to render it.

Two entries can't share a URI, so the slug of each entry in a structured collection must be unique within it.

### Changing a slug or moving a page

Rename an entry's file, or move it in the tree, and the next reindex or tree save recomputes the URI of the entry and of
every entry below it.

The old URI of the entry, and those of every entry below it, are kept in `content/redirects.yaml`, and with
[`$autoRoute`](routing.md#redirects) on they answer with a `301` to the current ones. Commit that file with your content.

## Moving pages

Move pages in the [collection panel](admin.md#the-collection-panel) beside the collection's list and forms. A user with
`content.structure` sees a handle on each page there. Drag a page by its handle to reorder it, or into the space below
another page to nest it there. The pages below it move with it. Each move is saved as soon as you drop the page; there
is no Save button. The panel uses SortableJS, which it loads from a CDN.

Each drop posts that one move to `POST /admin/content/<collection>/structure/move`, with the page's `id`, its new
`parent` (empty for the root), its `position` among its new siblings from 0, and the `hash` of the tree file the panel
shows. Trashed pages count toward the position, even while they're hidden, so a restore still returns a page to its
exact spot. Bonfire then:

- refuses a move that would make the tree deeper than `max_depth`, put a live page under a page in the trash, put a
  page under itself or a page below it, or give two entries the same URI, such as with an entry of another collection.
  The page snaps back, and the panel says why,
- refuses it if the tree file changed on disk since the panel was opened, the same hash check as [entry
  forms](admin.md#when-the-file-changed). On the list, the page reloads to show the tree as it is now, with a message.
  On an entry form, which could have unsaved changes, the panel says so with a link to reload, and pages can't be
  dragged until you do. Then make your move again,
- writes the tree file in one step, through a temporary file that is renamed into place,
- updates `parent_id`, `sort` and `uri` of the page and every page below it, and
- answers with the hash of the new tree file, which the panel sends with the next move.

A refused move changes nothing. If the tree file was written but the index or the redirects file couldn't be updated,
the move stays and the panel shows the error. Dragging waits while a move is being saved.

The depth limit is checked for the whole tree on every move. A tree file you edit by hand isn't checked, so a deeper
one is indexed as written, but then every move is refused until the tree fits `max_depth` again. Comments in the tree
file don't survive a move. A tree file that can't be read shows as a flat list in the panel, with the reason, and the
first move replaces it.

The panel and the tree file are checked against the index, not the entry files. If you add entry files or edit the tree
file by hand, run `php spark content:reindex` before you move pages, or a move can leave out what the index doesn't
know yet.

The old tree editor at `/admin/content/<collection>/structure` is gone. That address now redirects to the collection's
list.

### New entries

A new entry made in the admin goes last at the root. The tree file is rewritten to include it, along with any entries it
didn't name yet. Drag it in the panel to put it elsewhere. Editing an entry keeps its place.

To create it under another entry instead, open the new-entry form with `?parent=` and that entry's id, such as
`/admin/content/pages/new?parent=<id of About>`. The new entry goes last among the parent's children, and its URI
follows from them, such as `/about/team`. The form refuses a parent that:

- isn't an entry of this collection,
- is in the trash,
- would put the new entry deeper than the collection's `max_depth`.

A collection without a structure ignores `parent`.

## Deleting and restoring pages

[Deleting](admin.md#deleting-and-restoring) works on whole branches, because a live page's ancestors are always live. No
page ever gets a temporary URI.

- **Deleting** a page takes every page below it to the trash too. The confirmation says how many, and the delete is
  refused if that number has changed by the time you confirm.
- **Restoring** a page also restores every trashed page the tree file places below it, even one trashed separately
  earlier. It's all or nothing: if any of them has its original path or URI taken, nothing is restored and the message
  names what's in the way.
- **Restoring a page whose parent is still in the trash** is refused, with a message naming the parent. Restore the parent.
- **Purging** a page removes only that page. Pages below it stay in the trash and move up to its spot. If you restore
  them, their URIs come from that new position.

Trashed ids stay in the tree file, so a restored page returns to its exact spot. Deleting doesn't rewrite the file, and
the admin's other tree writes keep the ids. URIs and sort positions are worked out from live pages only, except that a
trashed page holds the URI it would come back to, even after `content:reindex --fresh`.

The collection panel shows trashed pages as muted rows marked "In trash". They're hidden until you press **Show
trashed**, which appears when the collection has some. Hidden rows keep their place in the tree when you move other
pages, so hiding them can't lose their position, and they count toward `max_depth`.
