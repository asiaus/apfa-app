<?php
declare(strict_types=1);
?>
<dialog id="parcel-runs" aria-labelledby="parcel-runs-heading" data-version="<?= e($activeVersion) ?>"
    data-scope="<?= e(rawurlencode($tenant_id) . '/' . $process_id) ?>" data-tracker="<?= e($runTracker) ?>">
    <form method="dialog" class="inspector-header">
        <h2 id="parcel-runs-heading">Parcel quote runs</h2>
        <button type="submit">Close</button>
    </form>
    <?php if ($canRunParcel): ?>
        <form id="parcel-run-form">
            <label for="parcel-weight">Parcel weight (kg)</label>
            <div class="parcel-run-input">
                <input id="parcel-weight" type="number" min="1" max="50" step="1" required
                    aria-describedby="parcel-weight-help parcel-weight-error">
                <button type="submit" class="primary">Run process</button>
            </div>
            <p id="parcel-weight-help" class="inspector-help">Enter a whole number from 1 to 50.</p>
            <p id="parcel-weight-error" class="inspector-help" role="alert"></p>
        </form>
    <?php endif; ?>
    <p id="parcel-run-status" role="status"></p>
    <section id="parcel-receipt" aria-label="Execution details" aria-live="polite" hidden>
        <h3 id="parcel-receipt-title"></h3>
        <p id="parcel-receipt-quote" hidden></p>
        <ul id="parcel-receipt-steps"></ul>
        <p id="parcel-recovery" hidden>
            Check whether the receiver acted before starting another run.
            <a id="parcel-inspect-step">Inspect published step</a>
        </p>
        <p><a id="parcel-open-case" hidden>Open case tracker</a></p>
    </section>
    <section aria-labelledby="parcel-history-heading">
        <h3 id="parcel-history-heading">Execution history</h3>
        <p id="parcel-history-status" role="status"></p>
        <ul id="parcel-history"></ul>
    </section>
</dialog>
