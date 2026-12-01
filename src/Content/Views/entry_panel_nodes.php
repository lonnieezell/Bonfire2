<?php // One level of the collection panel. A trashed entry has no form to open, so its row isn't a link. ?>
<?php // Hiding a trashed entry hides only its own line. Pages below it move out to its level, and it stops being a list item. ?>
<?php foreach ($nodes as $node) : ?>
    <?php $entry = $entries[$node['id']] ?>
    <?php $trashed = $entry['deleted_at'] !== null ?>
    <?php $isCurrent = $node['id'] === $current ?>
    <?php $canAddChild = $collection->structure && $canEdit && ! $trashed ?>
    <li data-id="<?= esc($node['id'], 'attr') ?>" data-status="<?= esc($entry['status'], 'attr') ?>"<?= $isCurrent ? ' data-current' : '' ?><?= $trashed ? ' data-trashed :role="showTrashed ? null : \'none\'"' : '' ?> x-show="matches($el)">
        <?php // The line that hides has no d-flex, whose !important would beat x-show's display: none. ?>
        <div class="px-2 py-1 rounded<?= $isCurrent ? ' bg-body-secondary fw-semibold' : '' ?><?= $trashed ? ' text-muted" x-show="showTrashed" x-cloak' : '"' ?>>
            <div class="d-flex align-items-center gap-1">
            <?php if ($canArrange) : ?>
                <i class="fas fa-grip-vertical text-muted small" data-handle title="<?= esc(lang('Content.structureHandle'), 'attr') ?>" style="cursor: grab"></i>
            <?php endif ?>
            <?php if ($canEdit && ! $trashed) : ?>
                <a href="<?= url_to('content-edit', $collection->handle, $node['id']) ?>" class="text-truncate text-decoration-none" data-title<?= $isCurrent ? ' aria-current="page"' : '' ?>><?= esc($entry['title']) ?></a>
            <?php else : ?>
                <span class="text-truncate" data-title><?= esc($entry['title']) ?></span>
            <?php endif ?>
            <?php if ($entry['status'] !== 'published') : ?>
                <x-status tone="muted" label="<?= esc(lang('Content.statusDraft'), 'attr') ?>" />
            <?php endif ?>
            <?php if ($trashed) : ?>
                <x-status tone="muted" label="<?= esc(lang('Content.inTrash'), 'attr') ?>" />
            <?php elseif ($canAddChild || $canDelete) : ?>
                <span class="ms-auto d-flex align-items-center gap-2 fw-normal">
                <?php if ($canAddChild) : ?>
                    <?php $addLabel = esc(lang('Content.panelAddChild', [$entry['title']]), 'attr') ?>
                    <a href="<?= url_to('content-new', $collection->handle) ?>?parent=<?= esc($node['id'], 'url') ?>" class="link-secondary" data-panel-add-child title="<?= $addLabel ?>" aria-label="<?= $addLabel ?>"><i class="fas fa-plus" aria-hidden="true"></i></a>
                <?php endif ?>
                <?php if ($canDelete) : ?>
                    <?= view('Bonfire\Content\Views\entry_delete', ['handle' => $collection->handle, 'id' => $node['id'], 'below' => $below[$node['id']], 'label' => lang('Content.panelDelete', [$entry['title']])], ['saveData' => false]) ?>
                <?php endif ?>
                </span>
            <?php endif ?>
            </div>
        </div>
        <?php // Those who may arrange the tree get a list below every page, empty or not, to drop pages into. ?>
        <?php // Under a hidden trashed page it hides while empty, even once its last page is dragged out, so nothing is dropped where it can't be seen. ?>
        <?php if ($node['children'] !== [] || $canArrange) : ?>
            <ul class="list-unstyled<?= $trashed ? '" :class="{ \'ms-3\': showTrashed }"' : ' ms-3"' ?><?= $canArrange ? ' data-children style="min-height: 0.25rem"' : '' ?><?= $canArrange && $trashed ? ' x-show="showTrashed || $el.children.length > 0"' : '' ?>>
                <?= view('Bonfire\Content\Views\entry_panel_nodes', ['collection' => $collection, 'nodes' => $node['children'], 'entries' => $entries, 'current' => $current, 'canEdit' => $canEdit, 'canDelete' => $canDelete, 'canArrange' => $canArrange, 'below' => $below], ['saveData' => false]) ?>
            </ul>
        <?php endif ?>
    </li>
<?php endforeach ?>
