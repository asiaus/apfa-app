<?php
declare(strict_types=1);

use APFA\Api\Controllers\ProcessController;

require_once __DIR__ . '/studio-catalog-filter.php';
require_once __DIR__ . '/studio-library-view.php';
require_once __DIR__ . '/studio-workspaces.php';
$studioController = new ProcessController(null, $principal);
$studioWorkspace = $studioController->workspace($tenant, 0);
$studioTree = $studioController->libraryTree();
$studioProcesses = $studioWorkspace['processes'];
$studioProcessTree = $studioWorkspace['tree'];
$studioProcessBase = $workspace;
$studioDesigner = 'ProcessFlow.php';
$studioTenant = $tenant;
$studioSelectedProcess = null;
$studioActivePath = [];
$studioHasFolderTools = false;
$studioCanCreate = $integrationLink !== null;
$studioCanAddFolder = false;
$studioCanCopyCurrent = false;
$studioCatalogUrl = $workspace . '0?catalog=1';
$standardSidebar = sidebarLibrary($studioTree, 'reference', $tenant);
$testSidebar = sidebarLibrary($studioTree, 'tests', $tenant);
$organizationSidebar = sidebarLibrary($studioTree, 'organizations', $tenant);
$studioTestUrl = $testSidebar ? $studioCatalogUrl . '#test-workflows-library' : null;
$studioOrganizationsUrl = $organizationSidebar ? $studioCatalogUrl . '#organization-workflows-library' : null;
$studioLocalCatalogSection = null;
$hostLabels = $principal->attributes['tenant_labels'] ?? null;
$unrestrictedOrganizations = $principal->tenantIds === null;
$organizations = studioWorkspaceOptions($studioController->organizationIds(), is_array($hostLabels) ? $hostLabels : null,
    $tenant, $unrestrictedOrganizations, $studioController->canReadTenant(...));
$studioWorkspaceName = $organizations[$tenant];
$studioAccount = $principal->id;
$workspaceUrl = $studioProcessBase;
$process_id = $activeVersion = $sourceTenant = null;
$preview = $libraryPreview = $orgPreview = $canEditWorkspace = false;
$activePath = [];
$catalogSection = 'template-library';
?>
<div class="studio-navigation" id="studio-navigation">
    <?php require __DIR__ . '/studio-launcher.php'; ?>
    <nav class="studio-rail" id="workspace-navigation" aria-label="Workspace" data-workspace="<?= e($tenant) ?>"
        data-account="<?= e($studioAccount) ?>" data-initial-panel="<?= e($studioRuntimePanel) ?>">
        <?php require __DIR__ . '/studio-panel-pin.php'; ?>
        <div data-studio-panel-content="home">
            <a class="studio-brand" href="<?= e($workspace . '0') ?>"><strong>APFA</strong> Personal workspace</a>
            <p class="studio-home-organization"><?= e($studioWorkspaceName) ?></p>
        </div>
        <?php require __DIR__ . '/studio-space-panel.php'; ?>
        <?php require __DIR__ . '/studio-process-links.php'; ?>
        <?php require __DIR__ . '/studio-catalog-panel.php'; ?>
        <details id="manage-workspace" data-studio-panel-content="history" hidden>
            <summary>Folders and version history</summary>
            <?php if ($studioCanCreate): ?><a href="<?= e($studioProcessBase . '0?navigation=history') ?>">Manage folders and versions</a><?php endif; ?>
            <?php renderLibrary($studioProcessTree, $studioProcessBase, true, [], null, null, $organizations, 'reference', false); ?>
        </details>
        <?php require __DIR__ . '/studio-runtime-panels.php'; ?>
    </nav>
</div>
<?php require __DIR__ . '/studio-nav-dialog.php'; ?>
