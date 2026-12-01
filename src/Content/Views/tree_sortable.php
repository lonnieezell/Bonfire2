<script>
    // Makes a list and those inside it draggable. Without SortableJS (a blocked CDN) they can't be moved, but a save still posts them as they are.
    // After a drop, onEnd gets SortableJS's event. By default the list tells the form it changed.
    const bfTreeSortable = (root, onEnd = (event) => event.from.dispatchEvent(new Event('input', { bubbles: true }))) => {
        if (typeof Sortable === 'undefined') {
            return;
        }

        for (const list of [root, ...root.querySelectorAll('[data-children]')]) {
            Sortable.create(list, {
                group: 'bf-content-tree',
                handle: '[data-handle]',
                animation: 150,
                fallbackOnBody: true,
                swapThreshold: 0.65,
                onEnd,
            });
        }
    };
</script>
