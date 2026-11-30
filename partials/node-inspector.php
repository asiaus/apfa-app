<?php
declare(strict_types=1);
?>
<dialog id="node-inspector" aria-labelledby="node-inspector-heading">
    <header class="inspector-header">
        <h2 id="node-inspector-heading">Node inspector</h2>
        <button type="button" id="inspector-close" autofocus>Close</button>
    </header>
    <dl class="inspector-details">
        <div><dt>Title</dt><dd id="inspector-title"></dd></div>
        <div><dt>Node Key</dt><dd id="inspector-key"></dd></div>
        <div><dt>Type</dt><dd id="inspector-type"></dd></div>
    </dl>
    <form id="inspector-form">
        <label for="inspector-role">Swim-Lane Role (<code>role_key</code>)</label>
        <input id="inspector-role" type="text" autocomplete="off" maxlength="64"
            <?= $readOnly ? 'readonly' : 'list="inspector-role-options" aria-describedby="inspector-role-help" pattern="[A-Za-z0-9_.:\-]{1,64}"' ?>>
        <p id="inspector-role-label" class="inspector-help" aria-live="polite" hidden></p>
        <?php if (!$readOnly): ?>
            <datalist id="inspector-role-options"></datalist>
            <p id="inspector-role-help" class="inspector-help">Choose a suggested key or enter a custom key using letters, digits, dots, underscores, colons, or hyphens.</p>
            <p id="inspector-catalog-status" class="inspector-help" role="status"></p>
            <div class="inspector-buttons">
                <button type="submit" class="inspector-apply">Apply role</button>
                <button type="button" id="inspector-clear">Clear role (Unassigned)</button>
            </div>
        <?php else: ?>
            <p class="inspector-help">Read-only version</p>
        <?php endif; ?>
    </form>
</dialog>
