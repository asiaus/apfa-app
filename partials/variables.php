<?php
declare(strict_types=1);
?>
<dialog id="studio-variables" class="studio-dialog" aria-labelledby="studio-variables-heading">
    <form method="dialog" class="inspector-header">
        <h2 id="studio-variables-heading">Variables</h2>
        <button>Close</button>
    </form>
    <form id="studio-variables-form">
        <label>Process inputs
            <textarea id="studio-input-definitions" rows="3" <?= $readOnly ? 'readonly' : '' ?>></textarea>
        </label>
        <?php if (!$readOnly): ?>
            <p>One field per line. Use <code>key : type : optional label</code>. Types are text, integer, number, and boolean.</p>
        <?php endif; ?>
        <h3>Step reads and writes</h3>
        <div id="studio-step-definitions"></div>
        <p id="studio-variable-error" role="alert"></p>
        <?php if (!$readOnly): ?><button class="primary">Apply variables</button><?php endif; ?>
    </form>
</dialog>
<?php if ($useVariableStart): ?>
    <dialog id="studio-run-inputs" class="studio-dialog" aria-labelledby="studio-run-inputs-heading">
        <form method="dialog" class="inspector-header">
            <h2 id="studio-run-inputs-heading">Run process</h2>
            <button>Close</button>
        </form>
        <form id="studio-run-inputs-form">
            <div id="studio-runtime-fields" class="studio-fields"></div>
            <p id="studio-run-input-error" role="alert"></p>
            <button class="primary">Start run</button>
        </form>
    </dialog>
<?php endif; ?>
