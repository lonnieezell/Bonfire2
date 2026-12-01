<?php

/**
 * This file is part of Bonfire.
 *
 * (c) Lonnie Ezell <lonnieje@gmail.com>
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace Bonfire\Content\Controllers;

use Bonfire\Content\Blueprint;
use Bonfire\Content\Collection;
use Bonfire\Content\ContentException;
use Bonfire\Content\Entry;
use Bonfire\Content\EntryForm;
use Bonfire\Content\EntryStore;
use Bonfire\Content\Fields\BlocksField;
use Bonfire\Content\Models\ContentEntryModel;
use Bonfire\Content\PreviewLink;
use Bonfire\Content\SaveConflictException;
use Bonfire\Content\Structure;
use Bonfire\Core\AdminController;
use Bonfire\Fields\Types\DateField;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\I18n\Time;
use DateTimeImmutable;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use Psr\Log\LoggerInterface;

/**
 * Content in the admin: a list of each collection's entries, forms to write them from their blueprints, and deleting them.
 */
class EntryAdminController extends AdminController
{
    use LoadsSortable;

    protected $theme      = 'Admin';
    protected $viewPrefix = 'Bonfire\Content\Views\\';

    /**
     * Turns away anyone without content.access.
     */
    public function initController(RequestInterface $request, ResponseInterface $response, LoggerInterface $logger)
    {
        parent::initController($request, $response, $logger);

        if (! auth()->user()->can('content.access')) {
            $this->deny();
        }
    }

    /**
     * Lists a collection's entries from the index.
     */
    public function list(string $handle): string
    {
        $collection = $this->collection($handle);
        $query      = content()->collection($collection->handle);
        $entries    = $query->paginate(setting('Site.perPage'));
        $panel      = $this->panel($collection, null);

        return $this->render($this->viewPrefix . 'entry_list', [
            'collection' => $collection,
            'entries'    => $entries,
            'pager'      => $query->pager(),
            'canEdit'    => $panel['canEdit'],
            'canDelete'  => $panel['canDelete'],
            // The panel counts every live entry, and those are all the list shows.
            'below'      => $panel['below'],
            'canArrange' => $collection->structure && auth()->user()->can('content.structure'),
            'panel'      => $panel,
        ]);
    }

    /**
     * The tree editor of a structured collection.
     */
    public function structure(string $handle): string
    {
        $this->requireStructure();

        $collection             = $this->structured($handle);
        [$tree, $hash, $notice] = $this->readTree($collection);

        return $this->renderTree($collection, $tree, $hash, $notice);
    }

    /**
     * Saves the posted tree, unless the tree file has changed since the editor was opened.
     *
     * @return RedirectResponse|string
     */
    public function saveStructure(string $handle)
    {
        $this->requireStructure();

        $collection = $this->structured($handle);
        $post       = $this->request->getPost();
        $hash       = is_string($post['hash'] ?? null) ? $post['hash'] : '';
        $tree       = null;

        try {
            $tree = Structure::fromJson(is_string($post['tree'] ?? null) ? $post['tree'] : '');
            $this->entryStore()->saveTree($collection, $tree, $hash);
        } catch (SaveConflictException) {
            return $this->renderTree($collection, $tree ?? $this->readTree($collection)[0], $hash, lang('Content.structureConflict'), true, 409);
        } catch (ContentException $e) {
            return $this->renderTree($collection, $tree ?? $this->readTree($collection)[0], $hash, $e->getMessage(), false, 422);
        }

        return redirect()->to(route_to('content-structure', $collection->handle))->with('message', lang('Bonfire.resourceSaved', [lang('Content.structure')]));
    }

    /**
     * Moves one page, and those below it, as the panel shows the tree, unless the tree file has changed since the
     * panel was opened. Answers with the hash of the saved tree file, for the next move.
     */
    public function move(string $handle): ResponseInterface
    {
        $this->requireStructure();

        $collection = $this->structured($handle);
        $post       = $this->request->getPost();
        $id         = is_string($post['id'] ?? null) ? $post['id'] : '';
        $parent     = is_string($post['parent'] ?? null) && $post['parent'] !== '' ? $post['parent'] : null;
        $position   = is_string($post['position'] ?? null) && ctype_digit($post['position']) ? (int) $post['position'] : null;
        $hash       = is_string($post['hash'] ?? null) ? $post['hash'] : '';

        try {
            if ($position === null) {
                throw new ContentException('The position must be a whole number from 0.');
            }

            $hash = $this->entryStore()->saveTree($collection, $this->panelTree($collection)->withMove($id, $parent, $position), $hash);
        } catch (SaveConflictException) {
            return $this->response->setStatusCode(409)->setJSON(['error' => lang('Content.structureConflict')]);
        } catch (ContentException $e) {
            return $this->response->setStatusCode(422)->setJSON(['error' => $e->getMessage()]);
        }

        return $this->response->setJSON(['hash' => $hash]);
    }

    /**
     * The form for a new entry.
     *
     * @return RedirectResponse|string
     */
    public function create(string $handle)
    {
        $this->requireEdit();

        $collection = $this->collection($handle);

        try {
            $blueprint = $this->blueprintFor($collection, $this->request->getGet('blueprint'));
        } catch (ContentException $e) {
            return $this->failed($collection, $e);
        }

        $form = new EntryForm($blueprint, true);

        return $this->renderForm($collection, $blueprint, $form, [
            'values' => $form->emptyValues(),
            'status' => 'draft',
            'parent' => $this->parentOf($collection, $this->request->getGet('parent')),
        ]);
    }

    /**
     * Saves a new entry.
     *
     * @return RedirectResponse|string
     */
    public function store(string $handle)
    {
        $this->requireEdit();

        $collection = $this->collection($handle);

        try {
            $blueprint = $this->blueprintFor($collection, $this->request->getPost('blueprint'));
        } catch (ContentException $e) {
            return $this->failed($collection, $e);
        }

        $form = new EntryForm($blueprint, true);

        [$values, $status, $publishedAt, $errors, $denied] = $this->check($form, $this->request->getPost(), 'draft', null);

        $parent = $this->parentOf($collection, $this->request->getPost('parent'));
        $shown  = ['values' => $values, 'status' => $status, 'publishedAt' => $publishedAt ?? '', 'errors' => $errors, 'parent' => $parent];

        if ($errors !== []) {
            return $this->renderForm($collection, $blueprint, $form, $shown, $denied ? 403 : 200);
        }

        $slug = $form->slugOf($values);

        // The slug names the file, and a title of only symbols, or none, makes none.
        if ($slug === '') {
            return $this->renderForm($collection, $blueprint, $form, $shown + ['notice' => lang('Content.noSlug')]);
        }

        [$frontMatter, $body] = $form->apply($values, [], '');
        $frontMatter          = $this->withPublishing($frontMatter, $status, $publishedAt, null);

        if ($blueprint->handle !== ($collection->blueprints[0] ?? null)) {
            $frontMatter['blueprint'] = $blueprint->handle;
        }

        try {
            $record = $this->entryStore()->create($collection, $slug, $frontMatter, $body, $publishedAt, $parent);
        } catch (ContentException $e) {
            return $this->renderForm($collection, $blueprint, $form, $shown + ['notice' => $e->getMessage()]);
        }

        return $this->saved($collection, (string) $record['id']);
    }

    /**
     * The form for an entry that exists.
     *
     * @return RedirectResponse|string
     */
    public function edit(string $handle, string $id)
    {
        $this->requireEdit();

        $collection = $this->collection($handle);

        try {
            [$current, $entry, $blueprint] = $this->load($collection, $id);
        } catch (ContentException $e) {
            return $this->failed($collection, $e);
        }

        $form = new EntryForm($blueprint, false);

        return $this->renderForm($collection, $blueprint, $form, [
            'entry'       => $entry,
            'hash'        => (string) $current['hash'],
            'values'      => $form->valuesOf($entry->data, $entry->body, $entry->slug),
            'status'      => $entry->status,
            'publishedAt' => $entry->publishedAt ?? '',
        ]);
    }

    /**
     * Saves an entry that exists, unless its file has changed since the form was opened.
     *
     * @return RedirectResponse|string
     */
    public function update(string $handle, string $id)
    {
        $this->requireEdit();

        $collection = $this->collection($handle);

        try {
            // A form opened before the entry was trashed gets the conflict, not a 404.
            [$current, $entry, $blueprint] = $this->load($collection, $id, true);
        } catch (ContentException $e) {
            return $this->failed($collection, $e);
        }

        $post = $this->request->getPost();
        $form = new EntryForm($blueprint, false);

        [$values, $status, $publishedAt, $errors, $denied] = $this->check($form, $post, $entry->status, $entry->publishedAt);

        // Without a publish date in the front matter, a dated entry takes the one in its file name, so it can't be cleared.
        if ($collection->dated && $publishedAt === null) {
            $errors['published_at'] = lang('Content.datedNeedsDate');
        }

        $hash  = is_string($post['hash'] ?? null) ? $post['hash'] : '';
        $shown = ['entry' => $entry, 'hash' => $hash, 'values' => $values, 'status' => $status, 'publishedAt' => $publishedAt ?? '', 'errors' => $errors];

        // What the form can't change is shown as it is.
        $shown['values'] += $form->valuesOf($entry->data, $entry->body, $entry->slug);

        // Fixing what's invalid wouldn't help, because the entry went to the trash after the form was opened.
        if (($current['deleted_at'] ?? null) !== null) {
            return $this->renderForm($collection, $blueprint, $form, $shown + ['notice' => lang('Content.conflict'), 'conflict' => true, 'trashed' => true], 409);
        }

        if ($errors !== []) {
            return $this->renderForm($collection, $blueprint, $form, $shown, $denied ? 403 : 200);
        }

        [$frontMatter, $body] = $form->apply($values, $entry->data, $entry->body);
        $frontMatter          = $this->withPublishing($frontMatter, $status, $publishedAt, $entry->publishedAt);

        try {
            $this->entryStore()->update($collection, $current, $frontMatter, $body, $hash);
        } catch (SaveConflictException) {
            return $this->renderForm($collection, $blueprint, $form, $shown + ['notice' => lang('Content.conflict'), 'conflict' => true], 409);
        } catch (ContentException $e) {
            return $this->renderForm($collection, $blueprint, $form, $shown + ['notice' => $e->getMessage()]);
        }

        return $this->saved($collection, $entry->id);
    }

    /**
     * Makes a signed link to the entry as the site shows it, for anyone to open until it expires.
     *
     * @return RedirectResponse|string
     */
    public function previewLink(string $handle, string $id)
    {
        $this->requireEdit();

        $collection = $this->collection($handle);

        if (! $collection->previewable()) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $row = $this->entryStore()->read($collection, $id);

            if ($row === null) {
                throw PageNotFoundException::forPageNotFound();
            }

            $entry   = Entry::fromRow($row);
            $expires = Time::now()->getTimestamp() + PreviewLink::LIFETIME;
            $link    = PreviewLink::create($entry->id, $expires);
        } catch (ContentException $e) {
            return $this->failed($collection, $e);
        }

        return $this->render($this->viewPrefix . 'entry_preview', [
            'collection' => $collection,
            'entry'      => $entry,
            'link'       => $link,
            'expires'    => Time::createFromTimestamp($expires),
        ]);
    }

    /**
     * Moves an entry, and the pages below it, to the trash, unless there are more or fewer of them than the user was told.
     */
    public function delete(string $handle, string $id): RedirectResponse
    {
        if (! auth()->user()->can('content.delete')) {
            $this->deny();
        }

        $collection = $this->collection($handle);

        try {
            $found = $this->entryStore()->trash($collection, $id, (int) $this->request->getPost('descendants'));
        } catch (ContentException $e) {
            return $this->failed($collection, $e);
        }

        if (! $found) {
            throw PageNotFoundException::forPageNotFound();
        }

        return redirect()->to(route_to('content-list', $collection->handle))->with('message', lang('Content.trashed'));
    }

    /**
     * Renders Markdown for the markdown field's Preview tab. Raw HTML in it shows as text, because
     * this is the admin and the HTML is whatever has been typed into the box.
     */
    public function preview(): string
    {
        $this->requireEdit();

        // Only htmx sends this, and a page on another site can't make a browser add it to a form post.
        if ($this->request->getHeaderLine('HX-Request') !== 'true') {
            throw PageNotFoundException::forPageNotFound();
        }

        $markdown = $this->request->getPost('markdown');

        if (! is_string($markdown) || trim($markdown) === '') {
            return '<p class="text-muted">' . esc(lang('Content.previewEmpty')) . '</p>';
        }

        return (new GithubFlavoredMarkdownConverter(['html_input' => 'escape', 'allow_unsafe_links' => false]))->convert($markdown)->getContent();
    }

    /**
     * The card of a new block, with the inputs of its type, for a blocks field named `$field` in the form. The field's
     * menu fetches it with htmx, so the inputs are drawn by the same partials as the rest of the form. `count` and `max`
     * are how many blocks the field has and may have, and a field that has as many as it may gets nothing. `slot` is
     * set for a field that holds a single block.
     *
     * Which types the field allows isn't checked, because the form isn't known. Saving checks it.
     */
    public function block(string $field, string $type): string
    {
        $this->requireEdit();

        $max = (int) $this->request->getGet('max');

        if ($max > 0 && (int) $this->request->getGet('count') >= $max) {
            $this->response->setStatusCode(422);

            return '';
        }

        if (preg_match(Blueprint::NAME, $field) !== 1) {
            throw PageNotFoundException::forPageNotFound();
        }

        try {
            $blueprint = Blueprint::loadBlock(config('Content')->blueprintPath, $type);
        } catch (ContentException) {
            throw PageNotFoundException::forPageNotFound();
        }

        return view('Bonfire\Content\Views\block_card', [
            'name'       => "fields[{$field}]",
            'id'         => "field-{$field}",
            'key'        => BlocksField::newKey(),
            'block'      => BlocksField::emptyBlock($blueprint),
            'blueprint'  => $blueprint,
            'cardErrors' => [],
            'position'   => 0,
            'open'       => true,
            'slot'       => $this->request->getGet('slot') === '1',
            'disabled'   => false,
        ], ['saveData' => false]);
    }

    /**
     * @throws RedirectException
     */
    private function deny(): never
    {
        throw new RedirectException(redirect()->to(ADMIN_AREA)->with('error', lang('Bonfire.notAuthorized')));
    }

    /**
     * @throws RedirectException when the user can't write content
     */
    private function requireEdit(): void
    {
        if (! auth()->user()->can('content.edit')) {
            $this->deny();
        }
    }

    /**
     * @throws RedirectException when the user can't arrange content
     */
    private function requireStructure(): void
    {
        if (! auth()->user()->can('content.structure')) {
            $this->deny();
        }
    }

    /**
     * @throws PageNotFoundException when the collection has no structure
     */
    private function structured(string $handle): Collection
    {
        $collection = $this->collection($handle);

        if (! $collection->structure) {
            throw PageNotFoundException::forPageNotFound();
        }

        return $collection;
    }

    /**
     * The tree file as it is now. One that can't be read shows as a flat list, with the reason, and saving replaces it.
     *
     * @return array{Structure, string, string|null} the tree, the hash of the file and what is wrong with it
     */
    private function readTree(Collection $collection): array
    {
        $raw = Structure::raw(config('Content')->contentPath, $collection->handle);

        try {
            return [Structure::parse($raw), Structure::hash($raw), null];
        } catch (ContentException $e) {
            return [new Structure([]), Structure::hash($raw), $e->getMessage()];
        }
    }

    private function renderTree(Collection $collection, Structure $tree, string $hash, ?string $notice, bool $conflict = false, int $httpStatus = 200): string
    {
        $entries = array_column($this->titles($collection, true)->orderBy('id')->findAll(), null, 'id');

        $this->addSortableScript();

        $this->response->setStatusCode($httpStatus);

        return $this->render($this->viewPrefix . 'entry_tree', [
            'collection' => $collection,
            'nodes'      => $tree->arrange(array_column($entries, 'slug', 'id'))->nodes,
            'entries'    => $entries,
            'trashed'    => count(array_filter(array_column($entries, 'deleted_at'))),
            'hash'       => $hash,
            'notice'     => $notice,
            'conflict'   => $conflict,
        ]);
    }

    /**
     * What the entry_panel view, beside the collection's list and forms, shows: the tree of a structured collection, with
     * its trashed pages, or else every live entry in the collection's order. Only the index columns it shows are loaded.
     *
     * @return array<string, mixed>
     */
    private function panel(Collection $collection, ?string $current): array
    {
        if ($collection->structure) {
            $entries = $this->panelEntries($collection);
            $nodes   = $this->panelTree($collection, $entries)->nodes;
        } else {
            $entries = array_column($this->titles($collection, false)->orderBy($collection->sortField, $collection->sortDirection)->orderBy('id')->findAll(), null, 'id');
            $nodes   = array_map(static fn (string $id): array => ['id' => $id, 'children' => []], array_keys($entries));
        }

        $canDelete = auth()->user()->can('content.delete');
        $live      = array_keys(array_filter($entries, static fn (array $entry): bool => $entry['deleted_at'] === null));

        return [
            'collection' => $collection,
            'nodes'      => $nodes,
            'entries'    => $entries,
            'current'    => $current,
            'trashed'    => count($entries) - count($live),
            'canEdit'    => auth()->user()->can('content.edit'),
            'canDelete'  => $canDelete,
            'below'      => $canDelete ? $this->entryStore()->descendantCounts($collection, $live) : [],
        ];
    }

    /**
     * Every entry of a structured collection, trashed ones too, in id order, so that pages the tree file doesn't name
     * go last in the order the index gives them.
     *
     * @return array<string, array<string, mixed>> by id
     */
    private function panelEntries(Collection $collection): array
    {
        return array_column($this->titles($collection, true)->orderBy('id')->findAll(), null, 'id');
    }

    /**
     * The tree as the panel shows it: every entry once, trashed ones in their place.
     *
     * @param array<string, array<string, mixed>>|null $entries from panelEntries(), when they are loaded already
     */
    private function panelTree(Collection $collection, ?array $entries = null): Structure
    {
        $entries ??= $this->panelEntries($collection);

        return $this->readTree($collection)[0]->arrange(array_column($entries, 'slug', 'id'));
    }

    /**
     * A query for the index columns a tree of the collection's titles shows, for the tree editor and the panel.
     */
    private function titles(Collection $collection, bool $withTrashed): ContentEntryModel
    {
        $model = new ContentEntryModel();

        if ($withTrashed) {
            $model->withDeleted();
        }

        return $model->select('id, slug, title, status, deleted_at')->where('collection', $collection->handle);
    }

    /**
     * @throws PageNotFoundException
     */
    private function collection(string $handle): Collection
    {
        try {
            return Collection::load(config('Content')->contentPath, $handle);
        } catch (ContentException) {
            throw PageNotFoundException::forPageNotFound();
        }
    }

    /**
     * The blueprint a new entry uses: the one asked for, or else the collection's first.
     *
     * @throws ContentException when the collection doesn't offer it, or it can't be loaded
     */
    private function blueprintFor(Collection $collection, mixed $requested): Blueprint
    {
        $handle = is_string($requested) && $requested !== '' ? $requested : ($collection->blueprints[0] ?? null);

        if ($handle === null || ! in_array($handle, $collection->blueprints, true)) {
            throw new ContentException(lang('Content.noBlueprint'));
        }

        return Blueprint::load(config('Content')->blueprintPath, $collection->handle, $handle);
    }

    /**
     * An entry as its file holds it, and the blueprint of its form.
     *
     * @return array{array<string, int|string|null>, Entry, Blueprint}
     *
     * @throws ContentException
     * @throws PageNotFoundException when the collection has no such entry
     */
    private function load(Collection $collection, string $id, bool $orTrashed = false): array
    {
        $current = $this->entryStore()->read($collection, $id, $orTrashed);

        if ($current === null) {
            throw PageNotFoundException::forPageNotFound();
        }

        if ($current['blueprint'] === null) {
            throw new ContentException(lang('Content.noBlueprint'));
        }

        return [$current, Entry::fromRow($current), Blueprint::load(config('Content')->blueprintPath, $collection->handle, (string) $current['blueprint'])];
    }

    /**
     * Tidies and validates a post.
     *
     * @param array<array-key, mixed> $post
     *
     * @return array{array<string, string>, string, string|null, array<string, string>, bool} the values, the status, the publish date,
     *                                                                                        the errors and whether the user may not publish
     */
    private function check(EntryForm $form, array $post, string $currentStatus, ?string $currentAt): array
    {
        $values = $form->prepare($post);

        [$status, $publishedAt, $publishErrors, $denied] = $this->publishing($post, $currentStatus, $currentAt);

        return [$values, $status, $publishedAt, $form->validate($values) + $publishErrors, $denied];
    }

    /**
     * The status and publish date to save, whether the posted ones may be used, and the errors with them.
     * A field the form didn't post, such as a disabled one, stays as it is.
     * Publishing, and changing when an entry goes live, needs content.publish.
     *
     * @param array<array-key, mixed> $post
     *
     * @return array{string, string|null, array<string, string>, bool} the status, the publish date, the errors and whether the user may not publish
     */
    private function publishing(array $post, string $currentStatus, ?string $currentAt): array
    {
        $status = is_string($post['status'] ?? null) ? $post['status'] : $currentStatus;
        $at     = $currentAt;
        $errors = [];

        if (is_string($post['published_at'] ?? null)) {
            $posted = DateField::normalize($post['published_at'], true);
            $at     = $posted === '' ? null : $posted;
        }

        if (! in_array($status, ['draft', 'published'], true)) {
            $errors['status'] = lang('Content.invalidStatus');
        }

        // createFromFormat() accepts 2026-02-31 and gives March, so the date must come back as it went in.
        if ($at !== null && (DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $at) ?: null)?->format('Y-m-d H:i:s') !== $at) {
            $errors['published_at'] = lang('Content.invalidPublishedAt');
        }

        $denied = false;

        if ($errors === [] && ($at !== $currentAt || ($status === 'published' && $currentStatus !== 'published')) && ! auth()->user()->can('content.publish')) {
            $errors['status'] = lang('Content.cannotPublish');
            $denied           = true;
        }

        return [$status, $at, $errors, $denied];
    }

    /**
     * @param array<array-key, mixed> $frontMatter
     *
     * @return array<array-key, mixed>
     */
    private function withPublishing(array $frontMatter, string $status, ?string $publishedAt, ?string $currentAt): array
    {
        $frontMatter['status'] = $status;

        if ($publishedAt !== $currentAt) {
            if ($publishedAt === null) {
                unset($frontMatter['published_at']);
            } else {
                $frontMatter['published_at'] = $publishedAt;
            }
        }

        return $frontMatter;
    }

    /**
     * The parent a new entry was asked to go under, or null when none was, or the collection has no structure.
     */
    private function parentOf(Collection $collection, mixed $requested): ?string
    {
        return $collection->structure && is_string($requested) && $requested !== '' ? $requested : null;
    }

    private function entryStore(): EntryStore
    {
        return new EntryStore(config('Content')->contentPath);
    }

    private function saved(Collection $collection, string $id): RedirectResponse
    {
        return redirect()->to(route_to('content-edit', $collection->handle, $id))->with('message', lang('Bonfire.resourceSaved', [lang('Content.entry')]));
    }

    private function failed(Collection $collection, ContentException $e): RedirectResponse
    {
        // An alert doesn't escape what it shows, and this can name an entry.
        return redirect()->to(route_to('content-list', $collection->handle))->with('error', esc($e->getMessage()));
    }

    /**
     * @param array{values: array<string, string>, status: string, errors?: array<string, string>, entry?: Entry, hash?: string, publishedAt?: string, notice?: string, conflict?: bool, trashed?: bool, parent?: string|null} $shown
     */
    private function renderForm(Collection $collection, Blueprint $blueprint, EntryForm $form, array $shown, int $httpStatus = 200): string
    {
        $errors   = $shown['errors'] ?? [];
        $sections = $form->sections($shown['values'], $errors);
        $entry    = $shown['entry'] ?? null;

        $live      = $entry !== null && ! ($shown['trashed'] ?? false);
        $canDelete = $live && auth()->user()->can('content.delete');
        // Its counts give the form's delete its own. One that went to the trash since it was loaded has none, and the delete is refused.
        $panel = $this->panel($collection, $entry?->id);

        $this->response->setStatusCode($httpStatus);

        $this->addSortableScriptFor($form);

        return $this->render($this->viewPrefix . 'entry_form', [
            'collection'  => $collection,
            'blueprint'   => $blueprint,
            'sections'    => $sections,
            'entry'       => $entry,
            'hash'        => $shown['hash'] ?? '',
            'parent'      => $shown['parent'] ?? null,
            'status'      => $shown['status'],
            'publishedAt' => $shown['publishedAt'] ?? '',
            'errors'      => $errors,
            'notice'      => $shown['notice'] ?? null,
            'conflict'    => $shown['conflict'] ?? false,
            'canPublish'  => auth()->user()->can('content.publish'),
            'canPreview'  => $live && $collection->previewable(),
            'canDelete'   => $canDelete,
            'below'       => $canDelete ? $panel['below'][$entry->id] ?? 0 : 0,
            'panel'       => $panel,
        ]);
    }
}
