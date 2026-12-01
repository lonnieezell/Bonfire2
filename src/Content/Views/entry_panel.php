<?php // The current collection's entries, beside its list and forms. On narrow screens it folds away above the page. ?>
<style>
    @media (min-width: 992px) {
        /* Below the admin header, and under its menus, like the settings nav. */
        .bf-entry-panel { position: sticky; top: 76px; }
        /* The save bar centres on the whole row, as without the panel, so the toasts at the bottom right don't cover it. */
        .bf-entry-main .bf-floating-bar { margin-left: calc(-100% / 3); }
    }
</style>
<div class="bf-entry-panel mb-3" data-entry-panel x-data="{
    filter: '',
    showTrashed: false,
    // A row shows when its title, or one below it that is shown, has the filter in it.
    matches(row) {
        const term = this.filter.trim().toLowerCase();

        return term === '' || [...row.querySelectorAll('[data-title]')].some((title) =>
            (this.showTrashed || ! title.closest('li').hasAttribute('data-trashed')) && title.textContent.toLowerCase().includes(term));
    },
}">
    <button type="button" class="btn btn-outline-secondary w-100 d-lg-none mb-2" data-bs-toggle="collapse" data-bs-target="#entry-panel" aria-expanded="false" aria-controls="entry-panel">
        <i class="fas fa-sitemap" aria-hidden="true"></i> <?= esc($collection->title) ?>
    </button>
    <div class="collapse d-lg-block" id="entry-panel">
        <?php if ($canEdit) : ?>
            <a href="<?= url_to('content-new', $collection->handle) ?>" class="btn btn-sm btn-outline-primary w-100 mb-2" data-panel-new><i class="fas fa-plus" aria-hidden="true"></i> <?= lang('Content.newEntry') ?></a>
        <?php endif ?>
        <input type="search" class="form-control form-control-sm mb-2" x-model.debounce="filter" placeholder="<?= esc(lang('Content.panelFilter'), 'attr') ?>" aria-label="<?= esc(lang('Content.panelFilter'), 'attr') ?>" data-panel-filter>
        <?php if ($trashed > 0) : ?>
            <button type="button" class="btn btn-sm btn-outline-secondary mb-2" data-toggle-trashed @click="showTrashed = ! showTrashed" :aria-pressed="showTrashed"><?= lang('Content.showTrashed', [$trashed]) ?></button>
        <?php endif ?>
        <?php if ($canArrange) : ?>
            <?php // Why a move was refused, or why the tree file couldn't be read. ?>
            <div class="alert alert-danger small py-1 px-2 mb-2" role="alert" data-panel-notice<?= $notice === null ? ' hidden' : '' ?>><?= esc($notice ?? '') ?></div>
        <?php endif ?>
        <nav class="overflow-auto" style="max-height: calc(100vh - 76px - 7rem)" aria-label="<?= esc($collection->title, 'attr') ?>">
            <?php if ($nodes === []) : ?>
                <p class="text-muted small mb-0"><?= lang('Content.panelEmpty') ?></p>
            <?php else : ?>
                <ul class="list-unstyled mb-0" data-panel-tree<?php if ($canArrange) : ?> data-move-url="<?= url_to('content-structure-move', $collection->handle) ?>" data-hash="<?= esc($hash, 'attr') ?>"<?php endif ?>>
                    <?= view('Bonfire\Content\Views\entry_panel_nodes', ['collection' => $collection, 'nodes' => $nodes, 'entries' => $entries, 'current' => $current, 'canEdit' => $canEdit, 'canDelete' => $canDelete, 'canArrange' => $canArrange, 'below' => $below], ['saveData' => false]) ?>
                </ul>
            <?php endif ?>
        </nav>
    </div>
</div>
<?php if ($canArrange) : ?>
<script>
    // Saves each page dragged to a new place. Dragging waits while a move is saved, so each move is counted on the tree
    // as the server has it and sends the hash the last one returned. A refused move puts the page back with the reason.
    // When the tree changed elsewhere, the list reloads to show it. A form could have unsaved changes, so there the panel
    // says so with a link to reload, and pages can't be dragged until then.
    document.addEventListener('DOMContentLoaded', () => {
        const root = document.querySelector('[data-entry-panel] [data-move-url]');
        const notice = document.querySelector('[data-entry-panel] [data-panel-notice]');
        const reloads = ! document.querySelector('[data-entry-form]');
        const failed = <?= json_encode(lang('Content.structureMoveFailed'), JSON_HEX_TAG | JSON_HEX_AMP) ?>;

        if (! root) {
            return;
        }

        const lock = (locked) => {
            for (const list of [root, ...root.querySelectorAll('[data-children]')]) {
                Sortable.get(list)?.option('disabled', locked);
            }
        };

        const tell = (message) => {
            notice.textContent = message;
            notice.hidden = false;
        };

        const putBack = (event) => {
            // Dropped higher up the same list, the page it was in front of has moved down one.
            const shifted = event.from === event.to && event.newIndex < event.oldIndex ? 1 : 0;
            event.from.insertBefore(event.item, event.from.children[event.oldIndex + shifted] ?? null);
        };

        const save = async (event) => {
            const response = await fetch(root.dataset.moveUrl, {
                method: 'POST',
                headers: { 'X-Requested-With': 'XMLHttpRequest', [bfCsrf.meta.dataset.header]: bfCsrf.meta.content },
                body: new URLSearchParams({
                    id: event.item.dataset.id,
                    parent: event.to.closest('li[data-id]')?.dataset.id ?? '',
                    position: event.newIndex,
                    hash: root.dataset.hash,
                    // So that only a panel that reloads on a conflict leaves the message for the next page.
                    reload: reloads ? '1' : '',
                }),
            }).catch(() => null);
            const token = response?.headers.get(bfCsrf.meta.dataset.header);
            if (token) {
                bfCsrf.set(token);
            }
            const result = await response?.json().catch(() => null);

            if (response?.status === 409) {
                if (reloads) {
                    location.reload();
                    return;
                }

                putBack(event);
                tell(<?= json_encode(lang('Content.structureConflictForm'), JSON_HEX_TAG | JSON_HEX_AMP) ?>);
                const reload = document.createElement('a');
                reload.href = location.href;
                reload.textContent = <?= json_encode(lang('Content.structureReload'), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
                notice.append(' ', reload);
                return;
            }

            if (response?.ok && result?.hash) {
                // An error with a hash: the move was saved, but something after it failed.
                root.dataset.hash = result.hash;
                result.error ? tell(result.error) : (notice.hidden = true);
            } else {
                putBack(event);
                tell(result?.error ?? failed);
            }

            lock(false);
        };

        // SortableJS comes after the page's scripts, so this waits for DOMContentLoaded.
        bfTreeSortable(root, (event) => {
            if (event.from !== event.to || event.oldIndex !== event.newIndex) {
                lock(true);
                // Whatever goes wrong, the page goes back and dragging starts again.
                save(event).catch(() => {
                    putBack(event);
                    tell(failed);
                    lock(false);
                });
            }
        });
    });
</script>
<?= view('Bonfire\Content\Views\tree_sortable', [], ['saveData' => false]) ?>
<?php endif ?>
