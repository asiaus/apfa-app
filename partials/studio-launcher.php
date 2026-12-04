<?php
declare(strict_types=1);

use APFA\Api\Controllers\AdministrationController;

$studioItems = [
    ['Home', 'APFA', 'APFA home and workspace overview', 'M3 16l7-12 7 12m-11-4h8M10 4v-2M3 16H1m16 0h2', null, 'home'],
    ['Workspace', 'Space', 'Switch between workspaces', 'M2 4h16v12H2zM2 8h16M7 8v8', null, 'space'],
    ['Your processes', 'Processes', 'Find a process or browse its folders', 'M5 2h7l4 4v12H5zM12 2v5h4M8 11h5m-5 3h5', null, 'processes'],
    ['Folders and version history', 'History', 'Manage folders and view process versions', 'M2 7V4h6l2 2h8v11H2zM10 9v3l2 1', $studioHasFolderTools ? null : $studioProcessBase . '0?navigation=history', 'history'],
    ['Template library', 'Templates', 'Browse and preview workflow templates', 'M3 4h4v13H3zm5 0h4v13H8zm5 1 3-1 3 12-3 1z', $studioCatalogUrl, 'template-library'],
];
if (isset($studioReturnHome)) {
    $studioItems[0][4] = $studioReturnHome;
    $studioItems[1][4] = $studioReturnHome . (str_ends_with($studioReturnHome, '/0') ? '?navigation=space' : '');
    $studioItems[2][4] = $studioReturnHome . (str_ends_with($studioReturnHome, '/0') ? '?navigation=processes' : '');
    $studioItems[3][4] = $studioReturnHome . (str_ends_with($studioReturnHome, '/0') ? '?navigation=history' : '');
}
if ($runLink !== null) {
    $studioItems[] = ['Runs', 'Runs', 'View workflow runs by status', 'M4 3h12v14H4zM8 7l5 3-5 3z', $runLink, 'runs'];
    $studioItems[] = ['Pending tasks', 'Tasks', 'View tasks assigned to you', 'M4 4h12v14H4zM7 2h6v4H7zM7 12l2 2 4-4', $runLink . '&view=tasks', 'tasks'];
}
if ($integrationLink !== null) {
    $studioItems[] = ['Connect', 'Connect', 'Manage your email sender connections', 'M7 2v5m6-5v5M5 7h10v3a5 5 0 0 1-10 0zM10 15v3', $integrationLink, 'connect'];
}
$studioExtraItems = [];
if ($studioTestUrl !== null) {
    $studioExtraItems[] = ['Test workflows', 'Tests', 'Preview example and test workflows', 'M7 2h6m-5 0v6l-5 8q-1 2 1 2h12q2 0 1-2l-5-8V2M6 13h8', $studioTestUrl, 'test-workflows-library'];
}
if ($studioOrganizationsUrl !== null) {
    $studioExtraItems[] = ['Other organizations', 'Orgs', 'Browse workflows shared by other organizations', 'M3 18V7h7v11m0 0V3h7v15M1 18h18M6 10h1m-1 3h1m6-7h1m-1 3h1', $studioOrganizationsUrl, 'organization-workflows-library'];
}
if ($adminLink !== null) {
    $studioExtraItems[] = ['Super Process Admin', 'Admin', 'Manage Standard workflows and versions', 'M10 2l7 3v5c0 4-3 7-7 8-4-1-7-4-7-8V5zm-3 8 2 2 4-5', $adminLink];
}
if ((new AdministrationController())->canManageUsers($principal ?? null)) {
    $currentWorkspace = $returnTenant ?? ($studioTenant !== '' && $studioTenant !== '__library__' ? $studioTenant : null);
    $administrationLink = dirname($studioDesigner) . '/administration.php'
        . ($currentWorkspace === null ? '' : '?workspace=' . rawurlencode($currentWorkspace));
    $studioExtraItems[] = ['Administration', 'Users', 'Manage local users and workspace roles', 'M7 9a3 3 0 1 0 0-6 3 3 0 0 0 0 6zm-5 8v-2a5 5 0 0 1 10 0v2zm13-12a2.5 2.5 0 0 1 0 5m0 2a4 4 0 0 1 3 4v1', $administrationLink];
}
$studioRenderItem = static function (array $item) use ($activeDestination, $studioLocalCatalogSection, $studioHasFolderTools): void {
    [$label, $short, $description, $path, $url] = $item;
    $target = $item[5] ?? null;
    if ($url === null && $target === null) { return; }
    $catalog = in_array($target, ['template-library', 'test-workflows-library', 'organization-workflows-library'], true);
    $hover = ($target === 'history' && !$studioHasFolderTools) || in_array($target, ['runs', 'tasks', 'connect'], true);
    $current = $activeDestination === $label || ($catalog && $studioLocalCatalogSection === $target);
    $tag = $url === null ? 'button' : 'a';
    ?>
    <<?= $tag ?> class="studio-launch-item" aria-label="<?= e($label) ?>" title="<?= e($description) ?>"
        <?= $url === null ? 'type="button" data-studio-panel="' . e($target) . '" aria-controls="workspace-navigation" aria-expanded="false"' : 'href="' . e($url) . '"' ?>
        <?= $catalog ? 'data-open-catalog="' . e($target) . '"' : '' ?>
        <?= $hover ? 'data-hover-panel="' . e($target) . '"' : '' ?><?= $current ? ' aria-current="page"' : '' ?>>
        <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?= e($path) ?>"/></svg>
        <span aria-hidden="true"><?= e($short) ?></span>
    </<?= $tag ?>>
    <?php
};
?>
<nav class="studio-launcher" id="studio-launcher" aria-label="Studio destinations">
    <?php foreach ($studioItems as $item) { $studioRenderItem($item); } ?>
    <?php if ($studioExtraItems): ?>
    <details class="studio-launch-more">
        <summary class="studio-launch-item" aria-label="More destinations" title="More Studio destinations">
            <svg class="studio-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><circle cx="4" cy="10" r="1.5"/><circle cx="10" cy="10" r="1.5"/><circle cx="16" cy="10" r="1.5"/></svg>
            <span aria-hidden="true">More</span>
        </summary>
        <div class="studio-launch-extra"><?php foreach ($studioExtraItems as $item) { $studioRenderItem($item); } ?></div>
    </details>
    <?php endif; ?>
    <?php if ($studioAccount !== null): ?>
    <details class="studio-launch-more studio-account">
        <summary class="studio-launch-item" aria-label="User account" title="User account and sign out">
            <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><circle cx="10" cy="6" r="3"/><path d="M3 18v-2a7 7 0 0 1 14 0v2z"/></svg>
            <span aria-hidden="true">Account</span>
        </summary>
        <div class="studio-launch-extra studio-account-menu">
            <strong><?= e($studioAccount) ?></strong>
            <a href="<?= e($studioReturnHome ?? $studioProcessBase . '0') ?>">Personal workspace</a>
            <?php if ($signOutUrl === null): ?><small>Sign-in managed by your organization.</small><?php endif; ?>
            <?php require __DIR__ . '/studio-destinations.php'; ?>
        </div>
    </details>
    <?php endif; ?>
</nav>
