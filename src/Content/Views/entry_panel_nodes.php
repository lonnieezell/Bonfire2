<?php // One level of the collection panel. A trashed entry has no form to open, so its row isn't a link. ?>
<?php // Hiding a trashed entry hides only its own line. Pages below it move out to its level, and it stops being a list item. ?>
<?php foreach ($nodes as $node) : ?>
    <?php $entry = $entries[$node['id']] ?>
    <?php $trashed = $entry['deleted_at'] !== null ?>
    <?php $isCurrent = $node['id'] === $current ?>
    <li data-id="<?= esc($node['id'], 'attr') ?>" data-status="<?= esc($entry['status'], 'attr') ?>"<?= $isCurrent ? ' data-current' : '' ?><?= $trashed ? ' data-trashed :role="showTrashed ? null : \'none\'"' : '' ?> x-show="matches($el)">
        <?php // The line that hides has no d-flex, whose !important would beat x-show's display: none. ?>
        <div class="px-2 py-1 rounded<?= $isCurrent ? ' bg-body-secondary fw-semibold' : '' ?><?= $trashed ? ' text-muted" x-show="showTrashed" x-cloak' : '"' ?>>
            <div class="d-flex align-items-center gap-1">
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
        </div>
        <?php if ($node['children'] !== []) : ?>
            <ul class="list-unstyled<?= $trashed ? '" :class="{ \'ms-3\': showTrashed }"' : ' ms-3"' ?>>
                <?= view('Bonfire\Content\Views\entry_panel_nodes', ['collection' => $collection, 'nodes' => $node['children'], 'entries' => $entries, 'current' => $current, 'canEdit' => $canEdit], ['saveData' => false]) ?>
            </ul>
        <?php endif ?>
    </li>
<?php endforeach ?>
