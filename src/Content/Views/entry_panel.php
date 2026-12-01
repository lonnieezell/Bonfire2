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
        <nav class="overflow-auto" style="max-height: calc(100vh - 76px - 7rem)" aria-label="<?= esc($collection->title, 'attr') ?>">
            <?php if ($nodes === []) : ?>
                <p class="text-muted small mb-0"><?= lang('Content.panelEmpty') ?></p>
            <?php else : ?>
                <ul class="list-unstyled mb-0" data-panel-tree>
                    <?= view('Bonfire\Content\Views\entry_panel_nodes', ['collection' => $collection, 'nodes' => $nodes, 'entries' => $entries, 'current' => $current, 'canEdit' => $canEdit, 'canDelete' => $canDelete, 'below' => $below], ['saveData' => false]) ?>
                </ul>
            <?php endif ?>
        </nav>
    </div>
</div>
