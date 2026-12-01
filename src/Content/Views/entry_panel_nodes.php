<?php // One level of the collection panel. A trashed entry has no form to open, so its row isn't a link. Hiding it hides only its own row, not the pages below it. ?>
<?php foreach ($nodes as $node) : ?>
    <?php $entry = $entries[$node['id']] ?>
    <?php $trashed = $entry['deleted_at'] !== null ?>
    <?php $isCurrent = $node['id'] === $current ?>
    <li data-id="<?= esc($node['id'], 'attr') ?>" data-status="<?= esc($entry['status'], 'attr') ?>"<?= $isCurrent ? ' data-current' : '' ?><?= $trashed ? ' data-trashed' : '' ?> x-show="matches($el)">
        <div class="d-flex align-items-center gap-1 px-2 py-1 rounded<?= $isCurrent ? ' bg-body-secondary fw-semibold' : '' ?><?= $trashed ? ' text-muted" x-show="showTrashed" x-cloak' : '"' ?>>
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
            <?php endif ?>
        </div>
        <?php if ($node['children'] !== []) : ?>
            <ul class="list-unstyled ms-3">
                <?= view('Bonfire\Content\Views\entry_panel_nodes', ['collection' => $collection, 'nodes' => $node['children'], 'entries' => $entries, 'current' => $current, 'canEdit' => $canEdit], ['saveData' => false]) ?>
            </ul>
        <?php endif ?>
    </li>
<?php endforeach ?>
