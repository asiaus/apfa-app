<?php
declare(strict_types=1);
?>
<section class="studio-space-panel" data-studio-panel-content="space" aria-labelledby="studio-spaces-title" hidden>
    <h2 id="studio-spaces-title" tabindex="-1">Workspaces</h2>
    <?php if ($organizations): ?>
    <ul class="studio-space-list" aria-label="Available workspaces">
        <?php foreach ($organizations as $id => $label): ?>
            <li><a href="<?= e($studioDesigner . '/' . rawurlencode((string) $id) . '/0?navigation=space') ?>"<?= (string) $id === $studioTenant ? ' aria-current="page"' : '' ?>><?= e($label) ?></a></li>
        <?php endforeach; ?>
    </ul>
    <?php else: ?><p>No workspaces available.</p><?php endif; ?>
    <?php if ($unrestrictedOrganizations): ?>
    <form class="studio-space-open" action="<?= e($studioDesigner) ?>">
        <label>Organization ID <input name="organization" required maxlength="64" pattern="[A-Za-z0-9_.:\-]{1,64}"></label>
        <button type="submit">Open workspace</button>
        <p role="status" hidden></p>
    </form>
    <?php endif; ?>
</section>
