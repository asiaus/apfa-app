<?php
declare(strict_types=1);

use APFA\Engine\Runtime\MailboxStore;
?>
<?php if ($runLink !== null): ?>
    <section data-studio-panel-content="runs" aria-labelledby="studio-runs-title" hidden>
        <div class="studio-list-heading">
            <h2 id="studio-runs-title" tabindex="-1">Runs</h2>
            <?php if ($integrationLink !== null): ?>
                <?php if (($studioRuntimePage ?? null) === 'runs'): ?>
                    <button type="button" data-studio-show-dialog="new-run" aria-label="New run">New</button>
                <?php else: ?>
                    <a class="studio-list-new" href="<?= e($runLink . '&new=1') ?>" aria-label="New run">New</a>
                <?php endif; ?>
            <?php endif; ?>
        </div>
        <div data-studio-run-results="runs" data-run-link="<?= e($runLink) ?>" data-api="<?= e(apfa_api_base_url()) ?>" aria-live="polite"></div>
    </section>
    <section data-studio-panel-content="tasks" aria-labelledby="studio-tasks-title" hidden>
        <h2 id="studio-tasks-title" tabindex="-1">Pending tasks</h2>
        <ul data-studio-run-results="tasks" aria-live="polite"></ul>
    </section>
<?php endif; ?>
<?php if ($integrationLink !== null): ?>
    <?php
    if (!isset($connectionItems)) {
        $connectionStore = MailboxStore::configured();
        $connectionItems = $connectionStore?->list($returnTenant ?? $studioTenant, $principal->id) ?? [];
    }
    ?>
    <section data-studio-panel-content="connect" aria-labelledby="studio-connect-title" hidden>
        <div class="studio-list-heading">
            <h2 id="studio-connect-title" tabindex="-1">Connections</h2>
            <?php if ($connectionStore === null): ?>
                <a class="studio-list-new" href="<?= e($integrationLink . '#connected-senders') ?>">View connections</a>
            <?php elseif (($studioRuntimePage ?? null) === 'connect'): ?>
                <button type="button" data-studio-show-dialog="new-connection" aria-label="New connection">New</button>
            <?php else: ?>
                <a class="studio-list-new" href="<?= e($integrationLink . '&new=1') ?>" aria-label="New connection">New</a>
            <?php endif; ?>
        </div>
        <?php require __DIR__ . '/studio-connection-list.php'; ?>
    </section>
<?php endif; ?>
