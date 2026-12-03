<?php
declare(strict_types=1);
?>
<dialog id="draft-test-dialog" class="studio-dialog" aria-labelledby="draft-test-title" aria-describedby="draft-test-description">
    <h2 id="draft-test-title">Test draft</h2>
    <p id="draft-test-description">Simulate the current draft, including unsaved edits. Use sample values. Closing this test clears its results.</p>
    <p class="draft-test-mode">Simulation only. No process run, messages, or records are created.</p>
    <form id="draft-test-form" autocomplete="off">
        <h3 id="draft-test-step" tabindex="-1">Test inputs</h3>
        <p id="draft-test-instructions" hidden></p>
        <dl id="draft-test-reads" class="tracker-values" hidden></dl>
        <div id="draft-test-fields"></div>
        <p id="draft-test-status" role="status"></p>
        <div id="draft-test-error" role="alert"></div>
        <div class="draft-test-actions">
            <button type="submit" class="primary" id="advance-draft-test">Start simulation</button>
            <button type="button" id="reset-draft-test" hidden>Reset test</button>
            <button type="button" id="stop-draft-test">Close</button>
        </div>
    </form>
    <section id="draft-test-trace" aria-labelledby="draft-test-path-title" hidden>
        <h3 id="draft-test-path-title">Simulated path</h3>
        <ol id="draft-test-path"></ol>
        <details id="draft-test-result" hidden>
            <summary>Final test variables</summary>
            <dl id="draft-test-values" class="tracker-values"></dl>
        </details>
    </section>
</dialog>
