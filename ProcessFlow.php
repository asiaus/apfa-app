<?php
declare(strict_types=1);

// Never let PHP warnings reach the page.
ini_set('display_errors', '0');
ini_set('log_errors', '1');
header('Cache-Control: private, no-store');

// BPMN constants are loaded locally. Fetching and eval()-ing code from the API is gone (S3).
require_once dirname(__DIR__) . '/bootstrap.php';

use APFA\Api\Auth\CreatorSession;
use APFA\Api\Auth\StudioSession;
use APFA\Api\Auth\WorkflowPolicy;
use APFA\Api\Controllers\ProcessController;
use APFA\Api\ServiceRegistry;
use APFA\Engine\Auth\AuthenticationException;
use APFA\Engine\Auth\AuthRequest;
use APFA\Engine\Auth\AuthorizationException;
use APFA\Engine\NodeGraphics;
use APFA\Engine\ProcessNotFoundException;
use APFA\Engine\ProcessRepository;
use APFA\Engine\Runtime\Channels\WebhookDestination;
use APFA\Engine\Runtime\MailboxStore;
use APFA\Engine\BPMN;

// Standalone installs: the creator needs a login session (APFA_CREATOR_PASSWORD_HASH). Its writes
// then authenticate with that session cookie plus a CSRF token, never with an API key in JS.
// Without the setting a host application is expected to sign users in (APFA_HOST_BOOTSTRAP).
$creator_login = CreatorSession::isEnabled();

/** Escape a value for HTML text or a quoted attribute. */
function e($value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Encode a value as a JavaScript literal that is safe inside a <script> block. */
function js($value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
}

/** An opaque tenant key (1-64 characters of A-Z a-z 0-9 _ . : -), or null. */
function to_tenant_id($value): ?string
{
    if (!is_string($value) || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $value) !== 1) {
        return null;
    }
    return $value;
}

/** A non-negative integer id, or null. */
function to_id($value): ?int
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    return $id === false ? null : $id;
}

/** Example shown in empty gateway condition fields. */
const CONDITION_PLACEHOLDER = '{"var":"amount","op":"gt","value":1000}';

$api_base_url = apfa_api_base_url();

// URL: ProcessFlow.php/{tenant_id}/{process_id}. A single segment is a process id in the
// tenant named by APFA_DEFAULT_TENANT_ID (D1: the tenant is required by the API).
$segments = array_values(array_filter(explode('/', trim((string) ($_SERVER['PATH_INFO'] ?? ''), '/')), static fn (string $s): bool => $s !== ''));
$tenant_id = null;
$process_id = null;
if (count($segments) >= 2) {
    $tenant_id = to_tenant_id($segments[0]);
    $process_id = to_id($segments[1]);
} elseif (count($segments) === 1) {
    $tenant_id = to_tenant_id(apfa_env('APFA_DEFAULT_TENANT_ID'));
    $process_id = to_id($segments[0]);
}

$choosingWorkspace = $segments === [] && !isset($_GET['library']) && !isset($_GET['standard_admin']);
if ($segments === [] && isset($_GET['catalog']) && !isset($_GET['standard_admin'])) {
    $choosingWorkspace = false;
    $tenant_id = ProcessRepository::LIBRARY_TENANT;
}
$process_id = $process_id ?: null;
$standardAdmin = isset($_GET['standard_admin']);
$standardEdit = $standardAdmin && isset($_GET['edit']) && !isset($_GET['version']);
$libraryPreview = ($standardAdmin && !$standardEdit) || isset($_GET['library']);
$selectedVersion = isset($_GET['version']) ? to_id($_GET['version']) : null;
if (isset($_GET['version']) && !$selectedVersion) {
    http_response_code(400);
    exit('Invalid version');
}

$hostBootstrap = apfa_env('APFA_HOST_BOOTSTRAP');
if ($hostBootstrap !== null) {
    require $hostBootstrap;
}
$principal = null;
try {
    $principal = ServiceRegistry::authProvider()->authenticate(
        AuthRequest::fromGlobals($_SERVER, $_COOKIE, '/Process/getLibraryTree'));
} catch (AuthenticationException | AuthorizationException) {
    // The public reference library is available without a Creator principal.
}
$csrf_token = StudioSession::csrfToken($principal);
if ($creator_login && $csrf_token === null && $principal === null
    && ($standardAdmin || (!$libraryPreview && $tenant_id !== ProcessRepository::LIBRARY_TENANT))) {
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/apfa-app/ProcessFlow.php');
    $login_url = rtrim(str_replace('\\', '/', dirname($script)), '/') . '/login.php';
    $return_to = $script . (string) ($_SERVER['PATH_INFO'] ?? '');
    $query = (string) ($_SERVER['QUERY_STRING'] ?? '');
    header('Location: ' . $login_url . '?next=' . rawurlencode($return_to . ($query === '' ? '' : '?' . $query)), true, 303);
    exit;
}
$canAdministerStandard = WorkflowPolicy::canEditStandardLayout($principal);
if ($standardAdmin && (!$canAdministerStandard || isset($_GET['source']) || $tenant_id !== ProcessRepository::LIBRARY_TENANT)) {
    http_response_code(403);
    exit('Standard layout administration access denied.');
}
$controller = new ProcessController(null, $principal);
$returnTenant = $standardAdmin ? to_tenant_id($_GET['workspace'] ?? null) : $tenant_id;
if ($returnTenant === ProcessRepository::LIBRARY_TENANT || ($returnTenant !== null && !$controller->canReadTenant($returnTenant))) {
    $returnTenant = null;
}
$canEditWorkspace = $standardEdit || ($tenant_id !== null && $tenant_id !== ProcessRepository::LIBRARY_TENANT
    && $controller->canWriteTenant($tenant_id));
$sourceTenant = $libraryPreview ? ProcessRepository::LIBRARY_TENANT : $tenant_id;
if (isset($_GET['source'])) {
    $sourceTenant = to_tenant_id($_GET['source']);
    if ($sourceTenant === null || $sourceTenant === ProcessRepository::LIBRARY_TENANT
        || !$controller->canReadTenant($sourceTenant)) {
        http_response_code(403);
        exit('Source tenant access denied');
    }
}
$orgPreview = isset($_GET['source']);
$readOnly = $libraryPreview || $orgPreview || $selectedVersion !== null
    || !$canEditWorkspace;
$designer = (string) $_SERVER['SCRIPT_NAME'];
$adminBase = $designer . '/' . ProcessRepository::LIBRARY_TENANT . '/';
$tree = $standardAdmin ? (new ProcessRepository())->libraryTree() : $controller->libraryTree();
$workspace = $tenant_id !== null && ($standardAdmin || $controller->canReadTenant($tenant_id))
    ? $controller->workspace($tenant_id, $process_id ?? 0) : null;
$usableFolder = static fn (array $item): bool => !$item['is_executable']
    && ($item['is_public_pool'] || in_array($tenant_id, $item['folder_tenants'], true));
$categories = [];
foreach ($tree as $item) {
    if ($item['process_level'] === 1 && $usableFolder($item)) {
        $item['children'] = array_values(array_filter($item['children'],
            static fn (array $child): bool => $child['process_level'] === 2 && $usableFolder($child)));
        $categories[] = $item;
    }
}
require __DIR__ . '/partials/studio-library-view.php';
require __DIR__ . '/partials/studio-catalog-filter.php';
require __DIR__ . '/partials/studio-workspaces.php';

$editableOrganizations = $controller->organizationIds();
$unrestrictedOrganizations = $principal !== null && $principal->tenantIds === null;
$hostLabels = $principal?->attributes['tenant_labels'] ?? null;
$organizations = studioWorkspaceOptions($editableOrganizations, is_array($hostLabels) ? $hostLabels : null, $tenant_id,
    $unrestrictedOrganizations, $controller->canReadTenant(...));
$studioWorkspaceName = $standardAdmin ? 'Standard library' : ($organizations[$tenant_id] ?? null);
$preview = $libraryPreview || $orgPreview;
$entryPath = libraryPath($preview ? $tree : ($workspace['tree'] ?? []), $process_id);
$referencePath = $entryPath === [] ? libraryPath($tree, $process_id) : $entryPath;
$entry = $referencePath === [] ? null : $referencePath[count($referencePath) - 1];
$activePath = array_column($entryPath, 'id');
$standardSidebar = sidebarLibrary($tree, 'reference', $tenant_id);
$testSidebar = sidebarLibrary($tree, 'tests', $tenant_id);
$organizationSidebar = sidebarLibrary($tree, 'organizations', $tenant_id);
$sourceVersion = $selectedVersion;
$hasSourceVersion = false;
if (!$libraryPreview) {
    foreach ($entry['versions'] ?? [] as $version) {
        if ($version['tenant_id'] !== $sourceTenant || $version['status'] === 'archived') {
            continue;
        }
        if ($selectedVersion !== null) {
            $hasSourceVersion = $hasSourceVersion
                || ($version['status'] === 'published' && $version['version'] === $selectedVersion);
            continue;
        }
        $hasSourceVersion = true;
        if ($version['status'] === 'draft') {
            $sourceVersion = 'draft';
            break;
        }
    }
}
$canClone = !$standardAdmin && $canEditWorkspace && $entry !== null && ($libraryPreview ? $entry['can_clone'] : $hasSourceVersion);
$workspaceUrl = $designer . '/' . rawurlencode($tenant_id ?? ProcessRepository::LIBRARY_TENANT) . '/';
$workspaceHome = $tenant_id === null ? $designer : $workspaceUrl . '0';
$returnHome = $returnTenant === null ? $designer : $designer . '/' . rawurlencode($returnTenant) . '/0';
$adminContext = $returnTenant === null ? '' : '&workspace=' . rawurlencode($returnTenant);
$hasProcess = $process_id !== null;
$catalogOpen = !$standardAdmin && ($preview || isset($_GET['catalog']));
$catalogSection = match (true) {
    $catalogOpen && $preview && (bool) libraryPath($testSidebar, $process_id) => 'test-workflows-library',
    $catalogOpen && $orgPreview && (bool) libraryPath($organizationSidebar, $process_id) => 'organization-workflows-library',
    default => 'template-library',
};
$first_activity = BPMN::MAX_INT_ID;
$activeVersion = null;
$activities_data = array();

if (!is_null($tenant_id) && !is_null($process_id))
{
    try {
        $definition = $controller->readProcess($sourceTenant, $process_id,
            $selectedVersion === null && $sourceVersion === 'draft', $selectedVersion);
    } catch (AuthenticationException | AuthorizationException | ProcessNotFoundException $error) {
        if ($error instanceof AuthenticationException) {
            header('WWW-Authenticate: Bearer realm="apfa"');
        }
        http_response_code(match (true) {
            $error instanceof AuthenticationException => 401,
            $error instanceof AuthorizationException => 403,
            default => 404,
        });
        exit(e($error->getMessage()));
    }
    $activeVersion = $definition->version;
    $first_activity = $definition->start_node->next_node->id;
    $activities_data = array_map(static fn (array $row): object => (object) $row, $definition->raw_node_list);
    usort($activities_data, static fn (object $a, object $b): int =>
        [$a->editor_order ?? PHP_INT_MAX, $a->id] <=> [$b->editor_order ?? PHP_INT_MAX, $b->id]);
}
elseif (!is_null($process_id))
{
    echo '<script language="javascript">';
    echo 'alert('.js('A tenant id is required. Open ProcessFlow.php/{tenant_id}/{process_id}.').')';
    echo '</script>';
}

$start_activities = array(
    (object)array("id"=>"0", "title"=>"START", "is_gateway"=>"0", "activity_text"=>"START", "next_activity_id"=>$first_activity,
        "next_activity_id_on_false"=>"", "flow_direction"=>"0", "flow_direction_on_false"=>"",
        "role_key"=>"", "role"=>""));

$end_activities = array((object)array("id"=>"2147483647", "title"=>"END", "is_gateway"=>"0", "activity_text"=>"END", "next_activity_id"=>"",
        "next_activity_id_on_false"=>"", "flow_direction"=>"", "flow_direction_on_false"=>"",
        "role_key"=>"", "role"=>""));

$activities = array_merge($start_activities, $activities_data, $end_activities);
$json_activities = json_encode($activities);

$graphics = new NodeGraphics();
$diagram = '';
if (isset($definition)) {
    $definition->associateNodeGraphics($graphics);
    $definition->drawNodes();
    $definition->drawLinks($graphics);
    $diagram = $definition->getNodesHTTP() . $definition->getLinksHTTP();
}

$processState = $activeVersion === null ? 'Draft' :
    (($workspace['has_draft'] ?? false) && !$readOnly ? 'Draft' : 'Published') . ' · v' . $activeVersion;
if ($preview) {
    $processState = 'Read-only preview';
} elseif ($readOnly) {
    $processState .= ' · Read-only';
}
$publishedView = !$standardAdmin && !$preview && ($definition->status ?? null) === 'published' && $activeVersion !== null
    && in_array($activeVersion, $workspace['versions'] ?? [], true);
$showRunHistory = $publishedView && in_array('parcel_quote', array_column($activities_data, 'browser_run'), true);
$canRun = $publishedView && $csrf_token !== null && $canEditWorkspace
    && $activeVersion === max($workspace['versions']);
$useVariableStart = $canRun && (!$showRunHistory || !empty($definition->variables['inputs']));
$canRunParcel = $canRun && !$useVariableStart;
$canTestDraft = $hasProcess && !$readOnly && !$standardAdmin && $csrf_token !== null;
$runTracker = dirname($designer) . '/run.php?tenant=' . rawurlencode((string) $tenant_id);
$integrations = dirname($designer) . '/integrations.php?tenant=' . rawurlencode((string) $tenant_id);
$connectionStore = null;
$emailSenders = [];
if (!$standardAdmin && $csrf_token !== null && $tenant_id !== null && $canEditWorkspace) {
    $connectionStore = MailboxStore::configured();
    $emailSenders = $connectionItems = $connectionStore?->list((string) $tenant_id, $principal->id) ?? [];
}

?>

<!DOCTYPE html>
<html lang="en">
<head>
<title><?= $standardAdmin ? 'Super Process Admin' : 'Personal workspace' ?> · APFA</title>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="icon" href="data:,">
<style> 

<?php 
$fileList = array( 'apfa.css', 'container-0-home.css', 'container-1-navbar.css', 'container-2-sidebar.css', 'container-8-modal.css', 'container-6-table.css', 'container-7-svg-button.css', 'container-9-workspace.css', 'container-10-drawer.css');
$fileList[] = 'container-12-variables.css';
$fileList[] = 'container-14-studio.css';
$fileList[] = 'container-15-navigation.css';
if ($canTestDraft) { $fileList[] = 'container-13-draft-test.css'; }

$dirPath = 'css/';
foreach($fileList as $fileName)
{
    include_once(__DIR__.'/'.$dirPath.$fileName);
}

echo str_replace('<', '', $graphics->publishCSS());
?>

</style>

<script src="<?= e(dirname($designer) . '/js/jquery-3.5.1.min.js') ?>"></script>
<script src="<?= e(dirname($designer) . '/js/connector-routing.js?v=shared-branch-label') ?>"></script>
<script src="<?= e(dirname($designer) . '/js/process-view.js') ?>"></script>
<script src="<?= e(dirname($designer) . '/js/studio-run-lists.js') ?>" defer></script>
<script src="<?= e(dirname($designer) . '/js/studio-shell.js') ?>" defer></script>
<script src="<?= e(dirname($designer) . '/js/node-inspector.js?v=action-pins') ?>"></script>
<script src="<?= e(dirname($designer) . '/js/variable-controls.js') ?>"></script>
<script src="<?= e(dirname($designer) . '/js/variables.js') ?>"></script>
<?php if ($canTestDraft): ?><script src="<?= e(dirname($designer) . '/js/draft-test.js') ?>"></script><?php endif; ?>
<?php if ($showRunHistory): ?><script src="<?= e(dirname($designer) . '/js/parcel-runs.js') ?>" defer></script><?php endif; ?>

</head>

<body class="studio studio-body studio-designer">
<a class="studio-skip" href="#content-area-0">Skip to main content</a>

<svg preserveAspectRatio="xMidYMid meet" style="display: none;">
    <symbol id="delete" viewBox="0 0 24 24">
        <path d="M14.12 10.47L12 12.59l-2.13-2.12l-1.41 1.41L10.59 14l-2.12 2.12l1.41 1.41L12 15.41l2.12 2.12l1.41-1.41L13.41 14l2.12-2.12l-1.41-1.41M15.5 4l-1-1h-5l-1 1H5v2h14V4h-3.5M6 19a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V7H6v12M8 9h8v10H8V9z"></path>
    </symbol>
</svg>
<svg preserveAspectRatio="xMidYMid meet" style="display: none;">
    <symbol id="activity-add" viewBox="0 0 24 24">
        <path d="M21 15v3h3v2h-3v3h-2v-3h-3v-2h3v-3h2m-7 3H3V6h16v7h2V6c0-1.11-.89-2-2-2H3a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h11v-2z"></path>
    </symbol>
</svg>

<svg preserveAspectRatio="xMidYMid meet" style="display: none;">
    <symbol id="gateway-add" viewBox="0 0 24 24">
        <path d="M12 2c-.5 0-1 .19-1.41.59l-8 8c-.79.78-.79 2.04 0 2.82l8 8c.78.79 2.04.79 2.82 0l.75-.75a5.13 5.1 0 0 1-1.5-1.5l-.75.75l-8-8l8-8l8 8l-.75.75a5.13 5.1 0 0 1 1.5 1.5l.75-.75c.79-.78.79-2.04  0-2.82l-8-8c-0.41-.4-.91-0.59-1.41-.59M15.65 12.69v3h-3v2h3v3h2v-3h3v-2h-3v-3h-2z">
	</path>
</symbol>
</svg>

<svg preserveAspectRatio="xMidYMid meet" style="display: none;">
    <symbol id="chart-refresh" viewBox="0 0 16 16">
	<path d="M2.6 5.6C3.5 3.5 5.6 2 8 2c3 0 5.4 2.2 5.9 5h2c-.5-3.9-3.8-7-7.9-7c-3 0-5.6 1.6-6.9 4.1L0 3v4h4L2.6 5.6z"/><path d="M16 9h-4.1l1.5 1.4c-.9 2.1-3 3.6-5.5 3.6C5 14 2.5 11.8 2 9H0c.5 3.9 3.9 7 7.9 7c3 0 5.6-1.7 7-4.1L16 13V9z">
	</path>
    </symbol>
</svg>

<?php
    $svg_delete = '
    <div class="svg-button delete">
        <svg class="button" width="24" height="24"><use xlink:href="#delete"></use></svg>
        <div class="suggestion-box">Delete</div>
    </div>';
    $svg_activity_add = '
    <div class="svg-button activity-add">
        <svg class="button" width="18" height="18"><use xlink:href="#activity-add"></use></svg>
        <div class="suggestion-box">Add activity</div>
    </div>';
    $svg_gateway_add = '
    <div class="svg-button gateway-add">
        <svg class="button" width="18" height="18"><use xlink:href="#gateway-add"></use></svg>
        <div class="suggestion-box">Add gateway</div>
    </div>';
    $svg_chart_refresh = '
    <div class="svg-button chart-refresh">
        <svg class="button" width="24" height="24"><use xlink:href="#chart-refresh"></use></svg>
        <div class="suggestion-box">Refresh Chart</div>
    </div>';
?>

<?php
$studioProcessBase = $workspaceUrl;
$studioTenant = (string) $tenant_id;
$studioDesigner = $designer;
$studioCanCreate = $canEditWorkspace || $standardAdmin;
$studioCanAddFolder = $canEditWorkspace && !$standardAdmin;
$studioCanCopyCurrent = $canClone && !$preview;
$navigationRequest = $_GET['navigation'] ?? '';
$draftLanding = $navigationRequest === 'draft-landing' && !$readOnly && !$standardAdmin && ($definition->status ?? null) === 'draft';
$studioInitialPanel = $draftLanding ? 'processes' : match ($navigationRequest) {
    'history' => 'history',
    'space' => 'space',
    'processes', 'rename', 'delete' => $standardAdmin ? 'history' : 'processes',
    default => match (true) {
        $standardAdmin => 'home',
        $catalogOpen => 'catalog',
        $choosingWorkspace => 'space',
        default => '',
    },
};
$studioHasFolderTools = true;
$studioCatalogUrl = $returnHome . '?catalog=1';
$returnCatalog = $standardAdmin && $returnTenant !== null ? $controller->libraryTree() : null;
$studioTestUrl = ($returnCatalog === null ? $testSidebar : sidebarLibrary($returnCatalog, 'tests', $returnTenant))
    ? $studioCatalogUrl . '#test-workflows-library' : null;
$studioOrganizationsUrl = ($returnCatalog === null ? $organizationSidebar : sidebarLibrary($returnCatalog, 'organizations', $returnTenant))
    ? $studioCatalogUrl . '#organization-workflows-library' : null;
$studioLocalCatalogSection = $catalogOpen ? $catalogSection : null;
$studioReturnHome = $standardAdmin ? $returnHome : null;
$showWorkspaceTools = $csrf_token !== null && $returnTenant !== null;
$runLink = $showWorkspaceTools ? dirname($designer) . '/run.php?tenant=' . rawurlencode($returnTenant) : null;
$integrationLink = $showWorkspaceTools && $controller->canWriteTenant($returnTenant) ? dirname($designer) . '/integrations.php?tenant=' . rawurlencode($returnTenant) : null;
$adminLink = $canAdministerStandard ? $adminBase . '0?standard_admin=1' . $adminContext : null;
$activeDestination = $standardAdmin ? 'Super Process Admin' : null;
$studioAccount = $principal?->id;
$signOutUrl = in_array($principal?->attributes['auth'] ?? null, ['creator_session', 'local_directory'], true)
    ? dirname($designer) . '/login.php' : null;
$studioCsrf = $csrf_token;
?>
<div class="studio-navigation" id="studio-navigation">
<?php require __DIR__ . '/partials/studio-launcher.php'; ?>
<nav class="studio-rail" id="workspace-navigation" aria-label="Workspace" data-initial-panel="<?= e($studioInitialPanel) ?>"
    data-workspace="<?= e($studioTenant) ?>" data-account="<?= e($studioAccount ?? '') ?>"
    <?= $draftLanding ? 'data-draft-landing' : '' ?>
    <?= $navigationRequest === 'processes' && $hasProcess ? 'data-focus-process' : '' ?>>
    <?php require __DIR__ . '/partials/studio-panel-pin.php'; ?>
    <div data-studio-panel-content="home">
    <a class="studio-brand" href="<?= e($standardAdmin ? $returnHome : $workspaceHome) ?>"><strong>APFA</strong> Personal workspace</a>
    <?php if ($studioWorkspaceName !== null): ?><p class="studio-home-organization"><?= e($studioWorkspaceName) ?></p><?php endif; ?>
    </div>
    <?php require __DIR__ . '/partials/studio-space-panel.php'; ?>
    <?php
    $studioProcesses = $workspace['processes'] ?? [];
    $studioProcessTree = $workspace['tree'] ?? [];
    $studioSelectedProcess = $preview ? null : $process_id;
    $studioActivePath = $preview ? [] : $activePath;
    require __DIR__ . '/partials/studio-process-links.php';
    ?>
    <details class="secondary-panel" id="manage-workspace" data-studio-panel-content="history" hidden>
    <summary>Folders and version history</summary>
    <button type="button" id="new-category"<?= $studioCanAddFolder ? '' : ' hidden' ?>>Add folder</button>
    <?php renderLibrary($workspace['tree'] ?? [], $workspaceUrl, true, $preview ? [] : $activePath, $sourceTenant, $activeVersion, $organizations); ?>
    </details>
    <?php if (!$standardAdmin) { require __DIR__ . '/partials/studio-catalog-panel.php'; } ?>
    <?php require __DIR__ . '/partials/studio-runtime-panels.php'; ?>
</nav>
</div>
<?php require __DIR__ . '/partials/studio-nav-dialog.php'; ?>
<dialog id="studio-process-origin" aria-labelledby="studio-process-origin-title" class="studio-create-choice">
    <h2 id="studio-process-origin-title">New Process</h2>
    <div class="studio-create-options">
        <button type="button" id="choose-template-process">Start from a template</button>
        <button type="button" id="choose-blank-process" class="primary">Create from blank</button>
        <button type="button" data-close-dialog>Cancel</button>
    </div>
</dialog>
<dialog id="process-modal" aria-labelledby="create-process-heading">
    <form id="create-process">
        <h2 id="create-process-heading">New Process</h2>
        <label>Process Name <input name="name" maxlength="255" required autofocus></label>
        <details id="choose-folder">
        <summary>Library / Folders</summary>
        <label>Category <select id="process-category"></select></label>
        <label id="inline-category-name" hidden>New category name <input name="category_name" maxlength="255" disabled></label>
        <label>Group <select name="parent_id"></select></label>
        <label id="inline-group-name" hidden>New group name <input name="group_name" maxlength="255" disabled></label>
        </details>
        <button type="button" id="cancel-create">Cancel</button>
        <button type="submit" class="primary">Create draft</button>
    </form>
</dialog>

<dialog id="category-modal">
    <form id="create-category">
        <h2>Add folder</h2>
        <label>Folder type <select name="process_level">
            <option value="1">Category</option>
            <option value="2">Group</option>
        </select></label>
        <label id="category-parent" hidden>Parent category <select name="parent_id" disabled></select></label>
        <label>Name <input name="name" maxlength="255" required></label>
        <button type="button" data-close-dialog>Cancel</button>
        <button type="submit">Add folder</button>
    </form>
</dialog>

<dialog id="delete-process-modal" aria-labelledby="delete-process-heading">
    <form id="delete-process">
        <h2 id="delete-process-heading">Delete version?</h2>
        <p id="delete-process-warning"></p>
        <p id="delete-process-progress" role="status"></p>
        <p id="delete-process-error" class="studio-error" role="alert" hidden></p>
        <input type="hidden" name="process_id">
        <input type="hidden" name="version">
        <button type="button" data-close-dialog autofocus>Cancel</button>
        <button type="submit" class="destructive">Delete version</button>
    </form>
</dialog>

<dialog id="rename-process-modal">
    <form id="rename-process">
        <h2>Rename process</h2>
        <input type="hidden" name="process_id">
        <label>Process name <input name="name" maxlength="255" required></label>
        <button type="button" data-close-dialog>Cancel</button>
        <button type="submit">Rename process</button>
    </form>
</dialog>

<dialog id="clone-modal" aria-labelledby="clone-process-heading" aria-describedby="copy-description">
    <form id="clone-process">
        <h2 id="clone-process-heading">Use this template</h2>
        <p id="copy-description">Create a separate, editable draft in <?= e($studioWorkspaceName ?? 'your workspace') ?>.</p>
        <label>Process name <input name="name" maxlength="255" required autofocus></label>
        <button type="button" id="cancel-clone">Cancel</button>
        <button type="submit" class="primary">Create draft</button>
    </form>
</dialog>

<header class="top-bar studio-workflow<?= $hasProcess ? ' studio-workflow-compact' : '' ?>">
    <div class="studio-workflow-nav">
        <a class="studio-brand" href="<?= e($standardAdmin ? $returnHome : $workspaceHome) ?>"><strong>APFA</strong> Personal workspace</a>
        <?php require __DIR__ . '/partials/studio-nav-toggle.php'; ?>
    </div>
    <?php if ($studioWorkspaceName !== null && !$standardAdmin && !$hasProcess): ?>
        <div class="studio-home-context">
            <a class="studio-workspace-context" href="<?= e($workspaceHome) ?>" title="Open workspace overview"><?= e($studioWorkspaceName) ?></a>
            <?php if ($runLink !== null && !$preview && !$choosingWorkspace): ?>
                <a class="studio-button studio-home-tasks" href="<?= e($runLink . '&view=tasks#tracker-inbox-heading') ?>">Pending tasks</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($standardAdmin && !$hasProcess): ?>
        <h1 id="standard-admin-heading">Super Process Admin</h1>
    <?php endif; ?>
    <?php if ($hasProcess): ?>
    <div class="studio-workflow-identity">
    <div class="studio-workflow-title">
        <?php if ($standardAdmin): ?><h2 title="<?= e($entry['name'] ?? 'Process') ?>"><?= e($entry['name'] ?? 'Process') ?></h2>
        <?php else: ?><h1<?= $draftLanding ? ' id="studio-draft-title" tabindex="-1"' : '' ?> title="<?= e($entry['name'] ?? 'Process') ?>"><?= e($entry['name'] ?? 'Process') ?></h1><?php endif; ?>
    </div>
    <div class="studio-workflow-meta">
        <?php if ($standardAdmin): ?><span id="standard-admin-heading" class="studio-eyebrow">Super Process Admin</span>
        <?php elseif ($studioWorkspaceName !== null): ?>
        <a class="studio-workspace-context" href="<?= e($workspaceHome) ?>"><?= e($studioWorkspaceName) ?></a>
        <?php endif; ?>
        <span class="process-state" id="process-state" data-tone="<?= !$preview && ($definition->status ?? '') === 'published' ? 'published' : 'default' ?>"><?= e($standardAdmin && !$standardEdit ? 'Published Standard v' . $activeVersion : $processState) ?></span>
        <?php if ($preview && !$standardAdmin && $activeVersion !== null): ?><span class="studio-version">v<?= e($activeVersion) ?></span><?php endif; ?>
        <span id="dirty-flag" class="dirty-flag" role="status" hidden>Unsaved changes</span>
        <button type="button" id="problem-count" hidden title="Show validation issues"></button>
    </div>
    </div>
    <div class="studio-workflow-actions">
    <?php if (!$preview || $standardAdmin): ?>
        <?php $displayedVersion = $standardAdmin && !$standardEdit ? $activeVersion : $selectedVersion; ?>
        <select id="version-switch" aria-label="Open version" title="Open version">
            <option value=""><?= ($workspace['has_draft'] ?? false) ? 'Draft' : ($standardAdmin ? 'Edit next version' : 'Current process') ?></option>
            <?php foreach ($workspace['versions'] ?? [] as $version): ?>
            <option value="<?= e($version) ?>"<?= (int) $version === $displayedVersion ? ' selected' : '' ?>>Published v<?= e($version) ?></option>
            <?php endforeach; ?>
        </select>
    <?php endif; ?>
    <?php if ($hasProcess && !$readOnly): ?>
    <div class="workspace-actions" role="group" aria-label="Draft actions">
        <button type="button" id="save-draft" class="studio-ribbon-icon" aria-label="Save draft" title="Save draft">
            <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M3 3h11l3 3v11H3zm3 0v5h7V3M6 17v-6h8v6"/></svg>
        </button>
        <?php if ($canTestDraft): ?>
        <button type="button" id="test-draft" class="studio-ribbon-icon" aria-label="Test draft" title="Test draft" aria-haspopup="dialog">
            <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M7 3h6m-5 0v5l-4 7a1 1 0 0 0 1 2h10a1 1 0 0 0 1-2l-4-7V3m-6 9h8"/></svg>
        </button>
        <?php endif; ?>
        <button type="button" id="publish-process"<?= $canRun ? '' : ' class="primary"' ?>>Publish</button>
    </div>
    <?php endif; ?>
    <div class="workspace-actions studio-process-tools">
        <?php if ($useVariableStart): ?><button type="button" id="start-browser-run" class="primary">Run Process</button><?php endif; ?>
        <?php if ($canAdministerStandard && $libraryPreview && !$standardAdmin && $hasProcess): ?>
            <a class="studio-button<?= $canClone ? '' : ' primary' ?>" href="<?= e($adminBase . $process_id . '?standard_admin=1' . $adminContext
                . ($activeVersion === null ? '' : '&version=' . $activeVersion)) ?>">Edit Standard layout</a>
        <?php endif; ?>
        <?php if ($standardAdmin && $hasProcess): ?>
            <a class="studio-button" href="<?= e($adminBase . '0?standard_admin=1' . $adminContext) ?>">Standard workflows</a>
            <?php if (!$standardEdit): ?>
            <a class="studio-button" href="<?= e($adminBase . $process_id . '?standard_admin=1&edit=1' . $adminContext) ?>"><?= ($workspace['has_draft'] ?? false) ? 'Open draft' : 'Edit next version' ?></a>
            <button type="button" id="save-standard-layout" class="primary" disabled>Save layout</button>
            <button type="button" id="discard-standard-layout" class="studio-ribbon-icon" aria-label="Discard changes" title="Discard changes">
                <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m8 4-4 4 4 4M4 8h8a4 4 0 0 1 0 8H8"/></svg>
            </button>
            <a class="studio-button" href="<?= e(($returnTenant === null ? $adminBase : $designer . '/' . rawurlencode($returnTenant) . '/') . $process_id . '?library=1') ?>">Open public preview</a>
            <?php elseif (!empty($workspace['versions'])): ?>
            <a class="studio-button" href="<?= e($adminBase . $process_id . '?standard_admin=1' . $adminContext) ?>">Open published layout</a>
            <?php endif; ?>
        <?php endif; ?>
        <?php if (!$preview && $selectedVersion !== null && $canEditWorkspace): ?>
        <a class="studio-button" href="<?= e($workspaceUrl . $process_id) ?>"><?= ($workspace['has_draft'] ?? false) ? 'Open draft' : 'Edit process' ?></a>
        <?php endif; ?>
        <?php if ($showRunHistory): ?>
            <button type="button" id="open-run"<?= $canRunParcel ? ' class="primary"' : '' ?>><?= $canRunParcel ? 'Run' : 'Execution history' ?></button>
            <?php require __DIR__ . '/partials/parcel-runs.php'; ?>
        <?php endif; ?>
	<button type="button" id="clone-from-library" class="primary"<?= $canClone && $preview ? '' : ' hidden' ?>>Use this template</button>
    </div>
    </div>
    <?php endif; ?>
    <span id="save-status" class="studio-save-status" role="status"></span>
</header>
<main id="content-area-0" class="content-area <?= $readOnly ? 'read-only' : '' ?>" tabindex="-1">
    <div class="studio-content-grid">
    <div class="studio-content">
    <?php if ($choosingWorkspace && !$hasProcess): ?>
    <section class="studio-panel">
        <h1>Choose an organization</h1>
        <p>Open an organization to see its processes, runs, and connections.</p>
        <?php if ($organizations): ?>
        <ul class="studio-start-workspaces">
            <?php foreach ($organizations as $id => $name): ?>
                <li><a class="studio-button" href="<?= e($designer . '/' . rawurlencode((string) $id) . '/0?navigation=space') ?>"><?= e($name) ?></a></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php if ($unrestrictedOrganizations): ?><button type="button" data-studio-open-space>Open another organization</button><?php endif; ?>
        <?php if (!$organizations && !$unrestrictedOrganizations): ?><p>No workspaces available.</p><?php endif; ?>
    </section>
    <?php elseif (!$hasProcess && !$standardAdmin): ?>
    <section class="empty-workspace studio-panel">
        <h1><?= empty($workspace['processes']) ? 'No processes yet' : 'Personal workspace' ?></h1>
        <p class="workspace-intro"><?= empty($workspace['processes']) ? 'Give a procedure you do regularly a name. Add the steps you follow, then publish it when it’s ready to run.' : 'Open one of your processes to continue, or create a new one.' ?></p>
        <div class="workspace-actions">
            <?php if (empty($workspace['processes'])): ?>
            <button type="button" id="browse-templates" class="primary">Start from a template</button>
            <button type="button" id="new-process"<?= $canEditWorkspace ? '' : ' hidden' ?>>+ New Process</button>
            <?php else: ?>
            <button type="button" id="new-process" class="primary"<?= $canEditWorkspace ? '' : ' hidden' ?>>+ New Process</button>
            <button type="button" id="browse-templates"<?= $canEditWorkspace ? '' : ' class="primary"' ?>>Start from a template</button>
            <?php endif; ?>
        </div>
        <?php if ($csrf_token !== null && $tenant_id !== null && $tenant_id !== ProcessRepository::LIBRARY_TENANT
            && $controller->canReadTenant($tenant_id)): ?>
            <div class="practice-run">
                <button type="button" id="start-sample" aria-describedby="sample-outcome">Try a sample run</button>
                <p id="sample-outcome">Approve a practice request or send it back, then see the result in the case tracker. The sample uses fictional data and sends nothing outside Studio.</p>
                <p id="sample-error" role="alert" hidden></p>
                <p id="sample-status" role="status"></p>
            </div>
        <?php endif; ?>
        <?php if (!empty($workspace['processes'])): ?>
        <button type="button" data-studio-open-processes>Browse processes</button>
        <?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($standardAdmin && !$hasProcess): ?>
    <section class="studio-panel standard-catalog" aria-labelledby="standard-catalog-heading">
        <div class="section-heading">
            <h2 id="standard-catalog-heading">Standard workflows</h2>
            <button type="button" id="new-process"<?= $hasProcess ? '' : ' class="primary"' ?>>+ New Process</button>
        </div>
        <label for="standard-process-search">Search Standard templates</label>
        <input id="standard-process-search" type="search" aria-controls="standard-process-list" autocomplete="off">
        <p id="standard-process-search-status" role="status"></p>
        <details open id="standard-process-list">
            <summary>Standard templates</summary>
            <?php
            $renderStandard = static function (array $items, string $folder = '') use (&$renderStandard, $adminBase, $adminContext): void {
                foreach ($items as $item) {
                    if (!$item['is_executable']) {
                        echo '<section data-standard-folder><h3>' . e($item['name']) . '</h3>';
                        $renderStandard($item['children'], ltrim($folder . ' / ' . $item['name'], ' /'));
                        echo '</section>';
                        continue;
                    }
                    $url = $adminBase . $item['id'] . '?standard_admin=1' . $adminContext;
                    $statuses = array_column($item['versions'], 'status');
                    ?>
                    <div data-standard-template data-folder="<?= e($folder) ?>">
                        <a href="<?= e($url . (in_array('published', $statuses, true) ? '' : '&edit=1')) ?>"><?= e($item['name']) ?></a>
                        <button type="button" data-standard-edit="<?= e($url . '&edit=1') ?>" aria-label="<?= e('Edit ' . $item['name']) ?>">Edit</button>
                        <button type="button" class="delete-library-process" data-process-id="<?= e($item['id']) ?>"
                            data-process-name="<?= e($item['name']) ?>" data-version="" aria-label="<?= e('Delete ' . $item['name']) ?>">Delete</button>
                    </div>
                    <?php
                }
            };
            $renderStandard($workspace['tree'] ?? []);
            ?>
        </details>
    </section>
    <?php endif; ?>
    <section<?= $hasProcess ? '' : ' hidden' ?>>
    <?php if ($standardAdmin && $hasProcess): ?>
    <details class="studio-panel standard-management">
        <summary>Manage this process</summary>
        <div class="workspace-actions">
            <button type="button" class="rename-library-process" data-process-id="<?= e($process_id) ?>" data-process-name="<?= e($entry['name'] ?? '') ?>">Rename process</button>
            <button type="button" class="delete-library-process" data-process-id="<?= e($process_id) ?>"
                data-process-name="<?= e($entry['name'] ?? '') ?>" data-version="<?= e($activeVersion) ?>"
                data-version-label="<?= ($definition->status ?? '') === 'draft' ? 'draft' : 'version ' . e($activeVersion) ?>">Delete version</button>
            <button type="button" class="delete-library-process" data-process-id="<?= e($process_id) ?>"
                data-process-name="<?= e($entry['name'] ?? '') ?>" data-version="">Delete process</button>
        </div>
    </details>
    <?php endif; ?>
    <div id="validation-banner" class="validation-banner" role="region" aria-label="Process validation" tabindex="-1" hidden></div>
    <span id="validation-status" class="visually-hidden" role="status"></span>
    <div class="editor-columns">
    <section class="preview-panel" aria-labelledby="preview-heading">
    <div class="section-heading studio-preview-controls" role="group" aria-label="Process editor controls">
        <h2 id="preview-heading" tabindex="-1">Process preview</h2>
        <?php foreach ([
            'auto-arrange-preview' => ['Auto-arrange preview', 'M2 3h5v5H2zm11 0h5v5h-5zm0 9h5v5h-5zM7 5.5h6M10 6v8.5h3'],
            'classic-layout' => ['Classic layout', 'M3 5h5v5H3zm9 5h5v5h-5zM8 7.5h6.5V10'],
            'show-full-workflow' => ['Show full workflow', 'M7 3H3v4m10-4h4v4M3 13v4h4m10-4v4h-4'],
        ] as $id => [$label, $path]): ?>
        <label class="preview-toggle" title="<?= e($label) ?>"><input type="checkbox" id="<?= e($id) ?>"<?= $id === 'classic-layout' && $standardAdmin ? ' checked' : '' ?>>
            <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="<?= e($path) ?>"/></svg>
            <span class="visually-hidden"><?= e($label) ?></span>
        </label>
        <?php endforeach; ?>
        <?php if (!$readOnly || $standardAdmin && $hasProcess): ?>
        <button type="button" class="studio-preview-icon" id="arrange-layout" aria-label="Arrange layout" title="Arrange layout">
            <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M3 3h14v14H3zm0 7h14M10 3v14m-5-5 2 2m0-2v2H5"/></svg>
        </button>
        <?php endif; ?>
        <?php if (!$readOnly || $standardAdmin): ?>
        <button type="button" class="studio-preview-icon" id="apply-grid-placement" aria-label="Use grid directions in Classic" title="Use grid directions in Classic" hidden>
            <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M4 3h8v4m4 2v8H8v-4m-4-4h9m-3-3 3 3-3 3"/></svg>
        </button>
        <?php endif; ?>
        <?php if (!$readOnly): ?><?= $svg_chart_refresh ?><?php endif; ?>
    </div>
    <div id="layout-toolbar" class="layout-toolbar" hidden>
        <button type="button" id="undo-layout" disabled>Undo</button>
        <button type="button" id="extend-grid-above">Add row above</button>
        <button type="button" id="extend-grid-below">Add row below</button>
        <button type="button" id="save-layout"><?= $standardEdit ? 'Save grid layout' : ($standardAdmin ? 'Apply grid directions to Classic' : 'Save layout') ?></button>
        <?php if ($standardEdit): ?>
        <button type="button" id="apply-manual-grid">Apply grid directions to Classic</button>
        <?php endif; ?>
        <button type="button" id="cancel-layout">Cancel</button>
        <span id="layout-status" role="status">Drag a step to an empty grid cell.</span>
    </div>
    <div id="preview-status" role="status"></div>
    <?php
    $diagramId = 'content-flow-chart';
    $diagramMarkup = $diagram;
    require __DIR__ . '/partials/process-diagram.php';
    ?>
    </section>
    <section class="steps-panel" aria-labelledby="steps-heading">
        <div class="section-heading">
            <h2 id="steps-heading" tabindex="-1">Steps</h2>
            <button type="button" id="show-all-steps" hidden>Show all steps</button>
            <button type="button" id="open-studio-variables" aria-haspopup="dialog">Variables</button>
            <details id="add-step"<?= $readOnly ? ' hidden' : '' ?>>
                <summary>Add step</summary>
                <button type="button" id="add-manual">Manual Task</button>
                <button type="button" id="add-decision">Decision (Yes/No)</button>
            </details>
        </div>
        <div id="step-start"></div>
        <div id="work-steps">
            <ol class="step-card-list" data-step-group="all"></ol>
            <div class="step-neighborhood" hidden>
                <section class="step-neighborhood-current" aria-labelledby="selected-step-heading">
                    <h3 id="selected-step-heading">Selected activity</h3>
                    <ol data-step-group="current"></ol>
                </section>
                <section class="step-neighborhood-previous" aria-labelledby="previous-steps-heading">
                    <h3 id="previous-steps-heading">Previous activities</h3>
                    <ol data-step-group="previous"></ol>
                    <p>No previous activities.</p>
                </section>
                <section class="step-neighborhood-next" aria-labelledby="next-steps-heading">
                    <h3 id="next-steps-heading">Next activities</h3>
                    <ol data-step-group="next"></ol>
                    <p>No next activities.</p>
                </section>
                <section class="step-neighborhood-other" aria-labelledby="other-steps-heading" hidden>
                    <h3 id="other-steps-heading">Other activities</h3>
                    <ol class="step-card-list" data-step-group="other"></ol>
                </section>
            </div>
        </div>
    </section>
    </div>
    <details id="advanced-editor"<?= $standardAdmin ? ' open' : '' ?>>
    <summary>Advanced controls</summary>
    <p>Classic placement directions are editable here. In a grid view, use <strong>Use grid directions in Classic</strong> to copy the displayed directions into the classic settings.</p>
    <div class="advanced-table" tabindex="0" role="region" aria-label="Advanced controls table">
    <?php
        echo '<table id="table-activities">
        <tbody id="tbody-activities">
            <tr id="title-row">
                <th style="border: 0px; background-color: rgba(0,0,0,0);"></th>
                <th><strong>ID</strong></th>
                <th><strong>Title</strong></th>
                <th><strong>Is Gateway</strong></th>
                <th><strong>Next Id</strong></th>
                <th><strong>Next Id (False)</strong></th>
                <th><strong>Next Element Placement</strong></th>
                <th><strong>No Branch Placement</strong></th>
                <th><strong>Condition</strong><br>(gateway, JSON rule)</th>
                <th>Role</th>
            </tr>';

        foreach ($activities as $row)
        {
            //$row = (object)$row;
            echo '
            <tr id="row_id-'.e($row->id).'" data-role-key="'.e($row->role_key ?? '').'" data-role-label="'.e($row->role ?? '').'"
                data-browser-run="'.e($row->browser_run ?? '').'" data-hooks="'.e(json_encode($row->hooks ?? [], JSON_THROW_ON_ERROR)).'">
                <td style="border: 0px; background-color: rgba(0,0,0,0);">';
            if ($row->id <> 0 && $row->id <> BPMN::MAX_INT_ID) echo $svg_delete;
            echo '
                </td>
                <td><input type="number" id="id-'.e($row->id).'" name="id-'.e($row->id).'" min="0" max="'.BPMN::MAX_INT_ID.'" value="'.e($row->id).'" readonly /></td>
                <td><input type="text"  id="title-'.e($row->id).'" name="title-'.e($row->id).'" value="'.e($row->title).'" /></td>
                <td>
                    <select id="is_gateway-'.e($row->id).'" name="is_gateway-'.e($row->id).'">  
                        <option value="0" '.(($row->is_gateway==0)?'selected':'').'>No</option>
                        <option value="1" '.(($row->is_gateway==1)?'selected':'').'>Yes</option>
                    </select>
                </td>';
            echo '
                <td>';
            if($row->id <> BPMN::MAX_INT_ID)
            {
                echo '<input type="number" id="next_activity_id-'.e($row->id).'" name="next_activity_id-'.e($row->id).'" value="'.e($row->next_activity_id).'" />';
                echo $svg_activity_add;
                echo $svg_gateway_add;
            };
            echo '
                <td>';
            if ($row->is_gateway==1)
            {
                echo '<input type="number" id="next_activity_id_on_false-'.e($row->id).'" name="next_activity_id_on_false-'.e($row->id).'" value="'.e($row->next_activity_id_on_false).'" />';
                echo $svg_activity_add;
                echo $svg_gateway_add;
            }
            {
                echo '';
            }
            echo '
                </td>
                <td>';
            if($row->id <> BPMN::MAX_INT_ID)
            {
                echo '<select id="flow_direction-'.e($row->id).'" name="flow_direction-'.e($row->id).'">
	                <option value=0 '.(($row->flow_direction==0)?'selected':'').'> Right (&rarr;)
                    <option value=45 '.(($row->flow_direction==45)?'selected':'').'> Right Up (&rarr;&uarr;)
                    <option value=-315 '.(($row->flow_direction==-315)?'selected':'').'> Up Right (&#8625;)
                    <option value=90 '.(($row->flow_direction==90)?'selected':'').'> Up (&uarr;)
                    <option value=135 '.(($row->flow_direction==135)?'selected':'').'> Up Left (&#8624;)
                    <option value=-225 '.(($row->flow_direction==-225)?'selected':'').'> Left Up (&uarr;&larr;)
                    <option value=180 '.(($row->flow_direction==180)?'selected':'').'> Left (&larr;)
                    <option value=225 '.(($row->flow_direction==225)?'selected':'').'> Left Down (&darr;&larr;)
                    <option value=-135 '.(($row->flow_direction==-135)?'selected':'').'> Down Left(&#8629;)
                    <option value=270 '.(($row->flow_direction==270)?'selected':'').'> Down (&darr;)
                    <option value=315 '.(($row->flow_direction==315)?'selected':'').'> Down Right (&#8627;)
                    <option value=-45 '.(($row->flow_direction==-45)?'selected':'').'> Right Down (&#8628;)
                </select>';
            }
            echo '</td>
                <td>';
	    if($row->is_gateway==1)
	    {
		    echo '<select id="flow_direction_on_false-'.e($row->id).'" name="flow_direction_on_false-'.e($row->id).'">
                <option value=0 '.(($row->flow_direction_on_false==0)?'selected':'').'> Right (&rarr;)
                <option value=45 '.(($row->flow_direction_on_false==45)?'selected':'').'> Right Up (&rarr;&uarr;)
                <option value=-315 '.(($row->flow_direction_on_false==-315)?'selected':'').'> Up Right (&#8625;)
                <option value=90 '.(($row->flow_direction_on_false==90)?'selected':'').'> Up (&uarr;)
                <option value=135 '.(($row->flow_direction_on_false==135)?'selected':'').'> Up Left (&#8624;)
                <option value=-225 '.(($row->flow_direction_on_false==-225)?'selected':'').'> Left Up (&uarr;&larr;)
                <option value=180 '.(($row->flow_direction_on_false==180)?'selected':'').'> Left (&larr;)
                <option value=225 '.(($row->flow_direction_on_false==225)?'selected':'').'> Left Down (&darr;&larr;)
                <option value=-135 '.(($row->flow_direction_on_false==-135)?'selected':'').'> Down Left(&#8629;)
                <option value=270 '.(($row->flow_direction_on_false==270)?'selected':'').'> Down (&darr;)
                <option value=315 '.(($row->flow_direction_on_false==315)?'selected':'').'> Down Right (&#8627;)
                <option value=-45 '.(($row->flow_direction_on_false==-45)?'selected':'').'> Right Down (&#8628;)
            </select>';
	    }
 	    echo '</td>
                <td>';
            if ($row->is_gateway==1)
            {
                // UC-07: declarative rule for the TRUE branch (see APFALib/Runtime/ConditionEvaluator.php).
                echo '<input type="text" class="condition-expr" id="condition_expr-'.e($row->id).'" name="condition_expr-'.e($row->id).'" maxlength="512" placeholder="e.g. '.e(CONDITION_PLACEHOLDER).'" value="'.e($row->condition_expr ?? '').'" />';
            }
            echo '</td><td class="inspector-row-actions">';
            if ($row->id != 0 && $row->id != BPMN::MAX_INT_ID) {
                $roleKey = $row->role_key ?? '';
                echo '<span class="node-role-badge" title="'.e($roleKey).'"'.($roleKey === '' ? ' hidden' : '').'>'
                    .e($row->role ?? $row->role_key ?? '').'</span>'
                    .'<button type="button" class="inspect-node" aria-haspopup="dialog">Inspect</button>';
            }
            echo '</td></tr>';
        }        
        echo '</tbody>
    </table></br>';
    ?>
    
    <div class="svg-button" id="append-activity" role="button" tabindex="0">
        <svg class="button" width="36" height="36"><use xlink:href="#activity-add"></use></svg>
        <div class="suggestion-box">Add activity at the end</div>
    </div>
    <div class="svg-button" id="append-gateway" role="button" tabindex="0">
        <svg class="button" width="36" height="36"><use xlink:href="#gateway-add"></use></svg>
        <div class="suggestion-box">Add gateway at the end</div>
    </div>
    </div>
    </details>
    </section>
    </div>
    </div>
</main>
<?php if ($hasProcess) {
    require __DIR__ . '/partials/node-inspector.php';
    require __DIR__ . '/partials/variables.php';
} ?>
<?php if ($canTestDraft) { require __DIR__ . '/partials/draft-test.php'; } ?>

<script>
const MAX_INT_ID = <?= (int) BPMN::MAX_INT_ID ?>;
const APFA_API_BASE_URL = <?= js($api_base_url) ?>;
const TENANT_ID = <?= js($tenant_id) ?>;
const PROCESS_ID = <?= js($process_id) ?>;
const ACTIVE_VERSION = <?= js($activeVersion) ?>;
let VARIABLE_SETTINGS = <?= js(['inputs' => $definition->variables['inputs'] ?? [],
    'steps' => (object) ($definition->variables['steps'] ?? [])]) ?>;
const RUN_INPUTS = VARIABLE_SETTINGS.inputs;
let variablesChanged = false;
const SOURCE_TENANT = <?= js($sourceTenant) ?>;
const SOURCE_VERSION = <?= js($sourceVersion) ?>;
const SOURCE_NAME = <?= js($entry['name'] ?? '') ?>;
const WORKSPACE_NAMES = <?= js(array_column($workspace['processes'] ?? [], 'name')) ?>;
let HAS_DRAFT = <?= js($workspace['has_draft'] ?? false) ?>;
const READ_ONLY = <?= js($readOnly) ?>;
const STANDARD_ADMIN = <?= js($standardAdmin && !$standardEdit) ?>;
const STANDARD_WORKSPACE = <?= js($standardAdmin) ?>;
const ADMIN_CONTEXT = <?= js($adminContext) ?>;
const STANDARD_LAYOUT_REVISION = <?= js($standardAdmin ? ($definition->layoutRevision ?? null) : null) ?>;
const SAVED_LAYOUT_CELLS = <?= js(array_column(array_filter($activities_data, static fn (object $node): bool =>
    isset($node->layout_cell)), 'layout_cell', 'id')) ?>;
const SAVED_TERMINAL_COLUMNS = <?= js($definition->terminal_columns ?? []) ?>;
const SAVED_END_ROW = <?= js($definition->end_row ?? 0) ?>;
const FOLDERS = <?= js($categories) ?>;
// Per-session CSRF token (null when a host application handles sign-in). Not a credential:
// the API also needs the HttpOnly session cookie, which scripts cannot read.
const CSRF_TOKEN = <?= js($csrf_token) ?>;
const CONDITION_PLACEHOLDER = <?= js(CONDITION_PLACEHOLDER) ?>;
var deleted_node_ids = [];
class ProcessNode {
    constructor(id = null, title = null, is_gateway = null, next_activity_id = null, next_activity_id_on_false = null, flow_direction = null, flow_direction_on_false = null, condition_expr = undefined) {
        this.id = (id?parseInt(id):id);
        this.title = title;
        this.is_gateway = is_gateway?parseInt(is_gateway):is_gateway;
        this.next_activity_id = next_activity_id?parseInt(next_activity_id):next_activity_id;
        this.next_activity_id_on_false = next_activity_id_on_false?parseInt(next_activity_id_on_false):next_activity_id_on_false;
        this.flow_direction = flow_direction?parseInt(flow_direction):flow_direction;
        this.flow_direction_on_false = flow_direction_on_false?parseInt(flow_direction_on_false):flow_direction_on_false;
        // Only gateway rows carry a condition; undefined leaves the field out of the JSON.
        if (condition_expr !== undefined) { this.condition_expr = condition_expr; }
    }
}

// The value of a row's field, found by its name prefix (e.g. "title-") rather than by column
// position, so rows with and without the gateway columns read the same way. undefined = no field.
function rowField(row, name) {
    var field = $(row).find('[name^="' + name + '-"]').filter(function(){
        return this.name.slice(0, name.length + 1) === name + '-';
    }).first();
    return field.length ? field.val() : undefined;
}

// Row element IDs and node keys stay stable when the displayed sequence changes.
const activityIds = new Map();
function stableNodeId(row) {
    return Number($(row).attr('id').slice('row_id-'.length));
}

function stableTarget(value) {
    if (value == null || value === '') { return value; }
    return activityIds.get(Number(value)) ?? '';
}

function createNodeFromRow(row)
{
    var id = stableNodeId(row);
    var is_gateway = rowField(row, 'is_gateway');
    if (id == MAX_INT_ID)
    {
        return(new ProcessNode(id, rowField(row, 'title'), is_gateway));
    }
    if (parseInt(is_gateway))
    {
        var condition = rowField(row, 'condition_expr');
        return(new ProcessNode(id, rowField(row, 'title'), is_gateway,
                               stableTarget(rowField(row, 'next_activity_id')), stableTarget(rowField(row, 'next_activity_id_on_false')),
                               rowField(row, 'flow_direction'), rowField(row, 'flow_direction_on_false'),
                               condition === undefined ? undefined : condition.trim()));
    }
    return(new ProcessNode(id, rowField(row, 'title'), is_gateway, stableTarget(rowField(row, 'next_activity_id')), null,
                           rowField(row, 'flow_direction'), null));
}

// Kept for callers that pass a row's inputs: the row is looked up from the first cell.
function createNodeFromRowCells(rc)
{
    return createNodeFromRow($(rc).first().closest("tr"));
}

// All task and gateway rows (START and END are sentinels owned by the engine).
function nodeRows(context_tbody)
{
    return $(context_tbody).children("tr[id^=row_id-]").filter(function(){
        return this.id !== 'row_id-0' && this.id !== 'row_id-' + MAX_INT_ID;
    });
}

function createNodeList(context_tbody)
{
    return nodeRows(context_tbody).map(function(){
        const node = createNodeFromRow(this);
        if (this.dataset.roleChanged === 'true') { node.role_key = this.dataset.roleKey || null; }
        if (this.dataset.hooksChanged === 'true') { node.hooks = JSON.parse(this.dataset.hooks); }
        return node;
    }).get();
}

$(document).ready(function(){
    context_tbody = $("#tbody-activities");
    const linkInputs = () => context_tbody.find('input[name^="next_activity_id-"], input[name^="next_activity_id_on_false-"]');

    function useStableTargets() {
        linkInputs().each(function () { this.value = stableTarget(this.value); });
    }

    function sequenceActivities() {
        const displayIds = new Map([[MAX_INT_ID, MAX_INT_ID]]);
        activityIds.clear();
        activityIds.set(MAX_INT_ID, MAX_INT_ID);
        nodeRows(context_tbody).each(function (index) {
            const key = stableNodeId(this);
            const id = index + 1;
            displayIds.set(key, id);
            activityIds.set(id, key);
            $(this).find('[name^="id-"]').val(id);
        });
        linkInputs().each(function () {
            if (this.value !== '') { this.value = displayIds.get(Number(this.value)) ?? ''; }
        });
    }

    sequenceActivities();
    node_list = createNodeList(context_tbody);
    max_node_id = 0;
    var dirty = false;
    function showCatalog() {
        document.getElementById('studio-navigation').dispatchEvent(new Event('studio:open-catalog'));
    }
    $('#browse-templates').on('click', showCatalog);
    $('#version-switch').on('change', function () {
        location.assign(location.pathname + (STANDARD_WORKSPACE
            ? '?standard_admin=1' + ADMIN_CONTEXT + (this.value ? '&version=' + encodeURIComponent(this.value) : '&edit=1')
            : (this.value ? '?version=' + encodeURIComponent(this.value) : '')));
    });
    const categorySelect = $('#process-category');
    const groupSelect = $('#create-process [name="parent_id"]');
    const standaloneParent = $('#create-category [name="parent_id"]');
    function fillFolders(select, folders, newLabel) {
        select.empty();
        for (const folder of folders) {
            select.append(new Option(folder.name + (folder.is_public_pool ? ' (Standard)' : ' (Org)'), folder.id));
        }
        if (newLabel) { select.append(new Option(newLabel, 'new')); }
    }
    function showFolderField(label, show) {
        const field = $(label).prop('hidden', !show);
        const folder = field.closest('#choose-folder');
        field.find(':input').prop({ disabled: !show, required: show && (!folder.length || folder.prop('open')) });
    }
    function updateGroups() {
        const category = FOLDERS.find(folder => String(folder.id) === categorySelect.val());
        showFolderField('#inline-category-name', !category);
        groupSelect.prop('disabled', !category);
        fillFolders(groupSelect, category?.children ?? [], 'Create a new group');
        showFolderField('#inline-group-name', groupSelect.val() === 'new');
    }
    fillFolders(categorySelect, FOLDERS, 'Create a new category');
    fillFolders(standaloneParent, FOLDERS);
    const defaultCategory = FOLDERS.find(folder => folder.children.some(group => !group.is_public_pool))
        ?? FOLDERS.find(folder => folder.children.length);
    const defaultGroup = defaultCategory?.children.find(group => !group.is_public_pool)
        ?? defaultCategory?.children[0];
    if (defaultCategory) { categorySelect.val(String(defaultCategory.id)); }
    categorySelect.on('change', updateGroups);
    groupSelect.on('change', () => showFolderField('#inline-group-name', groupSelect.val() === 'new'));
    updateGroups();
    if (defaultGroup) { groupSelect.val(String(defaultGroup.id)); }
    $('#choose-folder').on('toggle', function () {
        $(this).find('input').each((_, input) => { input.required = this.open && !input.disabled; });
    });
    const processOrigin = document.getElementById('studio-process-origin');
    const processForm = document.getElementById('process-modal');
    const navigationRequest = new URLSearchParams(location.search);
    function openProcessOrigin() {
        const navigation = document.getElementById('studio-navigation-dialog');
        if (navigation.open) { navigation.close(); }
        (STANDARD_WORKSPACE ? processForm : processOrigin).showModal();
    }
    $('#new-process, [data-studio-create]').on('click', openProcessOrigin);
    $('#choose-blank-process').on('click', () => {
        processOrigin.close();
        processForm.showModal();
    });
    $('#choose-template-process').on('click', () => {
        processOrigin.close();
        showCatalog();
    });
    if (<?= js($canEditWorkspace || $standardAdmin) ?> && navigationRequest.get('navigation') === 'new') {
        openProcessOrigin();
    }
    $('#cancel-create').click(() => document.querySelector('#process-modal').close());
    $('#create-process').submit(function (event) {
        event.preventDefault();
        let data = {name: this.elements.name.value, tenant_id: TENANT_ID};
        if (this.querySelector('#choose-folder').open) {
            data = {...data, ...Object.fromEntries(new FormData(this))};
            if (data.parent_id === 'new') { data.parent_id = categorySelect.val(); }
        } else if (defaultGroup) {
            data.parent_id = defaultGroup.id;
        } else {
            const personal = FOLDERS.find(folder => folder.name === 'Personal');
            if (personal) { data.parent_id = personal.id; }
            else { data.category_name = 'Personal'; }
            data.group_name = 'My processes';
        }
        const submit = $(this).find(':submit').prop('disabled', true);
        apfaWrite('createProcess', data, 'Create failed').done(result => {
            location.assign(<?= js($designer) ?> + '/' + encodeURIComponent(data.tenant_id) + '/' + result.data.process_id
                + (STANDARD_WORKSPACE ? '?standard_admin=1&edit=1' + ADMIN_CONTEXT : '?navigation=draft-landing'));
        }).always(() => submit.prop('disabled', false));
    });
    $('#new-category, [data-studio-add-folder]').click(() => document.querySelector('#category-modal').showModal());
    $('#create-category [name="process_level"]').on('change', function () {
        showFolderField('#category-parent', this.value === '2');
    });
    $('[data-close-dialog]').click(function () { this.closest('dialog').close(); });
    $('#create-category').submit(function (event) {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(this));
        data.tenant_id = TENANT_ID;
        data.process_level = Number(data.process_level);
        const submit = $(this).find(':submit').prop('disabled', true);
        apfaWrite('createCategory', data, 'Could not add folder')
            .done(() => location.reload()).always(() => submit.prop('disabled', false));
    });
    const treeNodes = [...document.querySelectorAll('details[data-library-key]')];
    const storageKey = 'apfa.openLibrary.' + TENANT_ID;
    try {
        const saved = new Set(JSON.parse(sessionStorage.getItem(storageKey) || '[]'));
        for (const detail of treeNodes) {
            detail.open = detail.open || saved.has(detail.dataset.libraryKey);
            detail.addEventListener('toggle', () => {
                try {
                    sessionStorage.setItem(storageKey, JSON.stringify(
                        treeNodes.filter(node => node.open).map(node => node.dataset.libraryKey)
                    ));
                } catch { /* Navigation also restores the selected branch on the server. */ }
            });
        }
    } catch { /* Storage may be unavailable in a host frame. */ }
    $('.rename-library-process').click(function (event) {
        event.preventDefault();
        const dialog = document.querySelector('#rename-process-modal');
        const form = dialog.querySelector('form');
        form.elements.process_id.value = this.dataset.processId;
        form.elements.name.value = this.dataset.processName;
        dialog.showModal();
    });
    $('#rename-process').submit(function (event) {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(this));
        const submit = $(this).find(':submit').prop('disabled', true);
        apfaWrite('renameProcess', { ...data, tenant_id: TENANT_ID }, 'Rename failed')
            .done(() => location.reload()).always(() => submit.prop('disabled', false));
    });
    $('.delete-library-process').click(function () {
        this.closest('.studio-delete-list')?.hidePopover();
        $('#delete-process-error').empty().prop('hidden', true);
        const dialog = document.querySelector('#delete-process-modal');
        const form = dialog.querySelector('form');
        form.elements.process_id.value = this.dataset.processId;
        form.elements.version.value = this.dataset.version;
        const finalVersion = this.dataset.last === '1';
        const entireProcess = this.dataset.version === '';
        $(form).find(':submit').text(entireProcess ? 'Delete process' : 'Delete version');
        $('#delete-process-heading').text(entireProcess ? 'Delete process and all versions?' : (finalVersion ? 'Delete final version and process?' : 'Delete version?'));
        $('#delete-process-warning').text(entireProcess ? 'Permanently delete ' + this.dataset.processName + ' and all its Standard versions?'
            : 'Permanently delete ' + this.dataset.versionLabel + ' of ' + this.dataset.processName
            + '? ' + (finalVersion ? 'Deleting the final version also removes the process. ' : '') + 'This action cannot be undone.');
        dialog.showModal();
    });
    const requestedAction = navigationRequest.get('navigation');
    if (requestedAction === 'rename' || requestedAction === 'delete') {
        const rowActions = document.querySelectorAll('#studio-process-results .' + requestedAction + '-library-process');
        const action = [...rowActions].find(button => Number(button.dataset.processId) === PROCESS_ID
            && (requestedAction === 'rename' || button.dataset.version === navigationRequest.get('manage_version')));
        navigationRequest.delete('navigation');
        navigationRequest.delete('manage_version');
        const query = navigationRequest.toString();
        history.replaceState(history.state, '', location.pathname + (query ? '?' + query : '') + location.hash);
        action?.click();
    }
    $('#delete-process').submit(function (event) {
        event.preventDefault();
        const process_id = Number(this.elements.process_id.value);
        const version = Number(this.elements.version.value);
        const submit = $(this).find(':submit').prop('disabled', true);
        const target = version ? {version} : {all_versions: true};
        $('#delete-process-progress').text('Deleting…');
        const error = $('#delete-process-error').empty().prop('hidden', true);
        apfaWrite('deleteProcess', {tenant_id: TENANT_ID, process_id, ...target}, 'Delete failed', error).done(result => {
            if (STANDARD_WORKSPACE) {
                setDirty(false);
                const next = result.data.next_version;
                location.assign(<?= js($adminBase) ?> + (next === null ? '0' : process_id) + '?standard_admin=1' + ADMIN_CONTEXT
                    + (next === 'draft' ? '&edit=1' : ''));
                return;
            }
            if (process_id !== PROCESS_ID || <?= js($preview) ?> || (!result.data.deleted_process && version !== ACTIVE_VERSION)) {
                location.reload();
                return;
            }
            setDirty(false);
            const base = <?= js($workspaceUrl) ?>;
            const next = result.data.next_version;
            if (next === null) {
                location.assign(base + '0');
            } else {
                location.assign(base + process_id + (next === 'draft' ? '' : '?version=' + encodeURIComponent(next)));
            }
        }).always(() => {
            submit.prop('disabled', false);
            $('#delete-process-progress').empty();
        });
    });
    $('#is_gateway-0, #is_gateway-' + MAX_INT_ID + ', .read-only table input, .read-only table select').prop('disabled', true);
    var selected_node_id = null;
    let neighborhoodId = null;
    let previewTimer;
    let previewRequest;
    const previewChart = document.getElementById('content-flow-chart');
    const diagramView = ProcessView.diagram(previewChart);
    let previewMarkup = previewChart.innerHTML;
    let renderedNodes = createNodeList(context_tbody);
    let renderedFirst = stableTarget($('#next_activity_id-0').val());
    let diagramSelectionTimer;
    let writing = false;
    let savedCells = new Map(Object.entries(SAVED_LAYOUT_CELLS).map(([id, cell]) => [Number(id), cell]));
    for (const [type, id] of [['start', 0], ['end', MAX_INT_ID]]) {
        if (Number.isInteger(SAVED_TERMINAL_COLUMNS[type])) {
            savedCells.set(id, {column: SAVED_TERMINAL_COLUMNS[type], row: id === 0 ? 0 : SAVED_END_ROW});
        }
    }
    let arranging = false;
    <?php if ($canTestDraft): ?>
    initDraftTest({
        endpoint: APFA_API_BASE_URL + '/Process/testDraft', tenant: TENANT_ID, process: PROCESS_ID, csrf: CSRF_TOKEN,
        snapshot() {
            const nodes = nodeRows(context_tbody).map(function () {
                const {id, title, is_gateway, next_activity_id, next_activity_id_on_false, condition_expr} = createNodeFromRow(this);
                return {id, title, is_gateway, next_activity_id, next_activity_id_on_false, condition_expr,
                    hooks: JSON.parse(this.dataset.hooks || '[]')};
            }).get();
            const tasks = new Set(nodes.filter(node => node.is_gateway === 0).map(node => String(node.id)));
            return {first_node: stableTarget($('#next_activity_id-0').val()), nodes,
                variables: {inputs: VARIABLE_SETTINGS.inputs,
                    steps: Object.fromEntries(Object.entries(VARIABLE_SETTINGS.steps).filter(([id]) => tasks.has(id)))}};
        },
    });
    <?php endif; ?>
    let layoutCells;
    let previewGrid;
    let layoutUndo = [];
    let refreshStandardLayoutSave = () => {};
    let firstGridRow = -2;
    let lastGridRow = 2;
    let drag;

    function destinationLabel(name, gateway) {
        if (!gateway) { return 'What happens next?'; }
        return name === 'next_activity_id_on_false' ? 'If the answer is no' : 'If the answer is yes';
    }

    function destinationField(id, name, label) {
        const select = $('<select>', {id: 'step-' + name + '-' + id, 'data-link': name, disabled: READ_ONLY})
            .on('change', function () {
                $('#' + name + '-' + id).val(this.value).trigger('change');
            });
        return $('<label>').text(label).append(select);
    }

    function syncStepFields() {
        const rows = nodeRows(context_tbody).get();
        const names = rows.map((row, index) => rowField(row, 'title').trim() || 'Unnamed step ' + (index + 1));
        $('#step-start, #work-steps .work-step').each(function () {
            const id = Number(this.dataset.node ?? 0);
            const row = rowForNode(id);
            $(this).find('.step-name').val(rowField(row, 'title'));
            $(this).find('select[data-link]').each(function () {
                const target = rowField(row, this.dataset.link);
                $(this).empty().append(new Option('Choose a destination', ''));
                rows.forEach((_, index) => {
                    const name = names[index];
                    const label = names.indexOf(name) === names.lastIndexOf(name) ? name : name + ' (step ' + (index + 1) + ')';
                    this.add(new Option(label, index + 1));
                });
                this.add(new Option('Finish process', MAX_INT_ID));
                this.value = target || '';
                if (this.selectedIndex === -1) { this.value = ''; }
            });
        });
    }

    function renderSteps() {
        $('#step-start').empty().append(destinationField(0, 'next_activity_id', 'First step'));
        $('#work-steps .work-step').remove();
        const list = $('#work-steps [data-step-group="all"]');
        nodeRows(context_tbody).each(function (index) {
            const id = stableNodeId(this);
            const gateway = rowField(this, 'is_gateway') === '1';
            const card = $('<li>', {class: 'work-step', 'data-node': id, value: index + 1});
            const title = $('<input>', {id: 'step-title-' + id, type: 'text', class: 'step-name', maxlength: 255, readonly: READ_ONLY})
                .on('input', function () {
                    $('#title-' + id).val(this.value);
                    tableChanged();
                });
            card.append($('<div>', {class: 'inspector-step-actions'}).append(
                $('<span>', {class: 'step-kind', text: stepKind(this, gateway)}),
                $('<span>', {class: 'node-role-badge', hidden: !this.dataset.roleKey,
                    text: this.dataset.roleLabel || this.dataset.roleKey || '', title: this.dataset.roleKey || ''}),
                $('<button>', {type: 'button', class: 'inspect-node', 'aria-haspopup': 'dialog', text: 'Inspect'})
            ));
            card.append($('<label>').text(gateway ? 'Question' : 'Step name').append(title));
            const destinations = $('<div>', {class: 'step-destinations'});
            for (const name of ['next_activity_id', ...(gateway ? ['next_activity_id_on_false'] : [])]) {
                destinations.append(destinationField(id, name, destinationLabel(name, gateway)));
                if (!READ_ONLY) {
                    const caption = gateway
                        ? (name === 'next_activity_id_on_false' ? 'Insert on no branch' : 'Insert on yes branch')
                        : 'Insert after this step';
                    const insertMenu = $('<details>', {class: 'step-insert'}).append($('<summary>').text(caption));
                    for (const [kind, isDecision] of [['Manual task', false], ['Decision', true]]) {
                        insertMenu.append($('<button>', {type: 'button', text: kind}).on('click', () => {
                            insertOnLink($('#' + name + '-' + id), isDecision, true);
                        }));
                    }
                    destinations.append(insertMenu);
                }
            }
            list.append(card.append(destinations));
        });
        syncStepFields();
        if (selected_node_id !== null) { selectNode(selected_node_id); }
        arrangeStepCards();
    }

    function stepKind(row, gateway) {
        const hooks = JSON.parse(row.dataset.hooks || '[]');
        if (gateway) { return hooks.some(hook => hook.channel === 'guest_approval') ? 'Email approval' : 'Decision'; }
        const automatic = hooks.filter(hook => hook.execution_mode === 'automatic');
        if (!automatic.length) { return 'Manual task'; }
        const action = automatic.some(hook => hook.channel === 'webhook') ? 'Webhook'
            : automatic.some(hook => hook.channel === 'local_record') ? 'Local record' : 'Automatic task';
        return hooks.some(hook => hook.execution_mode === 'manual') ? action + ' + manual task' : action;
    }

    $('#work-steps').on('focusin click', '.work-step', function () {
        if (selected_node_id !== Number(this.dataset.node)) { selectNode(Number(this.dataset.node), 'table'); }
    });

    // A new id is one higher than any id in the table or removed in this session, so it is
    // never reused before the next save (UC-06).
    function nextNodeId() {
        nodeRows(context_tbody).each(function(){
            var id = stableNodeId(this);
            if (id > max_node_id) { max_node_id = id; }
        });
        deleted_node_ids.forEach(function(id){ if (id > max_node_id) { max_node_id = id; } });
        return ++max_node_id;
    }

    function setDirty(value) {
        dirty = value;
        $("#dirty-flag").prop("hidden", !value);
        $('#publish-process').prop('disabled', writing || arranging || (!HAS_DRAFT && !dirty));
    }

    function setWriting(value) {
        writing = value;
        $('#save-draft').prop('disabled', value || arranging);
        $('#test-draft').prop('disabled', value);
        $('#publish-process').prop('disabled', value || arranging || (!HAS_DRAFT && !dirty));
        $('#content-area-0 .editor-columns, #advanced-editor').prop('inert', value);
    }

    function tableChanged() {
        node_list = createNodeList(context_tbody);
        $('#work-steps .work-step').each(function () {
            const row = rowForNode(Number(this.dataset.node))[0];
            if (row) { $(this).find('.step-kind').text(stepKind(row, rowField(row, 'is_gateway') === '1')); }
        });
        $('#save-status').empty();
        setDirty(true);
        syncStepFields();
        const problems = validateTable();
        renderValidation(problems);
        clearTimeout(previewTimer);
        previewRequest?.abort();
        if (problems.length) {
            $('#preview-status').text('Showing the last preview. Fix the highlighted issues to update it.');
        } else {
            $('#preview-status').text('Updating preview…');
            previewTimer = setTimeout(func_refresh_chart, 300);
        }
    }

    func_on_change = function(){
        if (this.name.startsWith('is_gateway-')) {
            const row = $(this).closest('tr');
            const id = stableNodeId(row);
            const cells = buildNodeRow(id, this.value === '1', MAX_INT_ID, MAX_INT_ID).children();
            for (const index of [5, 7, 8]) {
                const cell = cells.eq(index);
                row.children().eq(index).replaceWith(cell);
                wireRow(cell);
            }
            renderSteps();
        }
        tableChanged();
    };

    function linkValue(input) {
        var value = parseInt($(input).val(), 10);
        return isNaN(value) ? MAX_INT_ID : value;
    }

    // UC-06: remove a row and point every link to it at its successor, so no link dangles.
    // A gateway can go only when at most one branch leads somewhere other than END (or both
    // branches lead to the same node); otherwise one leg would be orphaned.
    func_delete = function(){
        var cur_row = $(this).closest("tr");
        var cur_node = createNodeFromRow(cur_row);
        var next_id = cur_node.next_activity_id || MAX_INT_ID;
        var next_id_on_false = cur_node.next_activity_id_on_false || MAX_INT_ID;
        if (next_id == cur_node.id) next_id = MAX_INT_ID;                       // a self-loop leads nowhere
        if (next_id_on_false == cur_node.id) next_id_on_false = MAX_INT_ID;     // D10

        var successor = next_id;
        if (cur_node.is_gateway)
        {
            if (next_id != MAX_INT_ID && next_id_on_false != MAX_INT_ID && next_id != next_id_on_false)
            {
                alert('Cannot delete gateway ' + cur_node.id + ': both branches lead to other nodes. Delete the activities on one branch first.');
                return;
            }
            successor = (next_id != MAX_INT_ID) ? next_id : next_id_on_false;
        }

        useStableTargets();
        cur_row.siblings().find('input[name^="next_activity_id"]').each(function(){
            if (parseInt(this.value, 10) === cur_node.id) { this.value = successor; }
        });

        /* to create undo-redo pattern */

        if (selected_node_id === cur_node.id) { clearSelection(); }
        cur_row.remove();
        if (cur_node.id && deleted_node_ids.indexOf(cur_node.id) < 0) deleted_node_ids.push(cur_node.id);
        sequenceActivities();
        renderSteps();
        tableChanged();
    };

    // Flow directions offered in the "Location Next Box" selects (same values as the rows the
    // server renders; see BPMN.php for the angle convention).
    const FLOW_DIRECTIONS = [
        [0, 'Right (→)'], [45, 'Right Up (→↑)'], [-315, 'Up Right (↱)'], [90, 'Up (↑)'],
        [135, 'Up Left (↰)'], [-225, 'Left Up (↑←)'], [180, 'Left (←)'], [225, 'Left Down (↓←)'],
        [-135, 'Down Left (↵)'], [270, 'Down (↓)'], [315, 'Down Right (↳)'], [-45, 'Right Down (↴)']
    ];
    const SVG_DELETE = <?= js($svg_delete) ?>;
    const SVG_ACTIVITY_ADD = <?= js($svg_activity_add) ?>;
    const SVG_GATEWAY_ADD = <?= js($svg_gateway_add) ?>;

    function directionSelect(name, id, selected) {
        var select = $('<select>', {id: name + '-' + id, name: name + '-' + id});
        FLOW_DIRECTIONS.forEach(function(d){
            select.append($('<option>', {value: d[0], text: d[1], selected: d[0] === selected}));
        });
        return select;
    }

    function nextCell(name, id, target) {
        return $('<td>')
            .append($('<input>', {type: 'number', id: name + '-' + id, name: name + '-' + id, min: 0, max: MAX_INT_ID, value: target}))
            .append(SVG_ACTIVITY_ADD)
            .append(SVG_GATEWAY_ADD);
    }

    // A table row in the same shape as the rows rendered by PHP above.
    // Titles are set through jQuery (text/value), never concatenated into HTML.
    function buildNodeRow(id, is_gateway, next_id, next_id_on_false) {
        var row = $('<tr>', {id: 'row_id-' + id});
        row.append($('<td>', {style: 'border: 0px; background-color: rgba(0,0,0,0);'}).append(SVG_DELETE));
        row.append($('<td>').append($('<input>', {type: 'number', id: 'id-' + id, name: 'id-' + id, min: 0, max: MAX_INT_ID, value: id, readonly: true})));
        row.append($('<td>').append($('<input>', {type: 'text', id: 'title-' + id, name: 'title-' + id,
            value: (is_gateway ? 'New gateway ' : 'New activity ') + id})));
        var gateway_select = $('<select>', {id: 'is_gateway-' + id, name: 'is_gateway-' + id});
        gateway_select.append($('<option>', {value: 0, text: 'No', selected: !is_gateway}));
        gateway_select.append($('<option>', {value: 1, text: 'Yes', selected: is_gateway}));

        row.append($('<td>').append(gateway_select));
        row.append(nextCell('next_activity_id', id, next_id));
        row.append(is_gateway ? nextCell('next_activity_id_on_false', id, next_id_on_false) : $('<td>'));
        row.append($('<td>').append(directionSelect('flow_direction', id, 0)));
        row.append($('<td>').append(is_gateway ? directionSelect('flow_direction_on_false', id, 270) : null));
        row.append($('<td>').append(is_gateway ? $('<input>', {type: 'text', 'class': 'condition-expr', id: 'condition_expr-' + id,
            name: 'condition_expr-' + id, maxlength: 512, placeholder: 'e.g. ' + CONDITION_PLACEHOLDER, value: ''}) : null));
        row.append($('<td>', {class: 'inspector-row-actions'}).append(
            $('<span>', {class: 'node-role-badge', hidden: true}),
            $('<button>', {type: 'button', class: 'inspect-node', 'aria-haspopup': 'dialog', text: 'Inspect'})
        ));
        return row;
    }

    function wireRow(row) {
        row.find("select, input").change(func_on_change);
        row.find(".svg-button.delete").click(func_delete);
        row.find(".svg-button.activity-add").click(func_add_activity);
        row.find(".svg-button.gateway-add").click(func_add_gateway);
        if (!READ_ONLY) {
            row.find('.svg-button').each(function () {
                $(this).attr({role: 'button', tabindex: '0', 'aria-label': $(this).find('.suggestion-box').text()});
            });
        }
    }

    // UC-06: the "+" buttons sit right after a next-node input. The new node gets the next free id,
    // its row goes right after the clicked row, the clicked link now points to it, and it points
    // to the old target (on both branches for a gateway).
    function insertOnLink(link_input, is_gateway, simple = false) {
        var cur_row = link_input.closest("tr");
        if (link_input.length === 0 || cur_row.length === 0) { return; }
        var id = nextNodeId();
        useStableTargets();
        var old_target = linkValue(link_input);
        link_input.val(id);
        var new_row = buildNodeRow(id, is_gateway, old_target, old_target);
        cur_row.after(new_row);
        wireRow(new_row);
        sequenceActivities();
        renderSteps();
        tableChanged();
        selectNode(id, 'table');
        if (simple) { $('#work-steps [data-node="' + id + '"] .step-name').focus().select(); }
        else { new_row.find("#title-" + id).focus().select(); }
    }

    // Add step extends the last step's main path when it ends the process. Advanced append
    // retains its existing behavior of inserting before END on all incoming links.
    function appendBeforeEnd(is_gateway, simple = false) {
        var id = nextNodeId();
        useStableTargets();
        const lastRow = nodeRows(context_tbody).last();
        const lastId = lastRow.length ? stableNodeId(lastRow[0]) : 0;
        const links = simple ? $('#next_activity_id-' + lastId) : linkInputs();
        links.each(function(){
            if (parseInt(this.value, 10) === MAX_INT_ID) { this.value = id; }
        });
        var new_row = buildNodeRow(id, is_gateway, MAX_INT_ID, MAX_INT_ID);
        if (simple) { new_row.find('[name^="title-"]').val(is_gateway ? 'Is the work ready?' : 'New task'); }
        context_tbody.children("#row_id-" + MAX_INT_ID).before(new_row);
        wireRow(new_row);
        sequenceActivities();
        renderSteps();
        tableChanged();
        selectNode(id, 'table');
        if (simple) { $('#work-steps [data-node="' + id + '"] .step-name').focus().select(); }
        else { new_row.find("#title-" + id).focus().select(); }
    }

    func_add_activity = function(){ insertOnLink($(this).prevAll('input').first(), false); };
    func_add_gateway = function(){ insertOnLink($(this).prevAll('input').first(), true); };

    // ---------------------------------------------------------------------------------------
    // UC-12: two-way selection between the diagram (#node{id}) and the table (#row_id-{id}).
    // ---------------------------------------------------------------------------------------
    function rowForNode(id) {
        return context_tbody.children('#row_id-' + id);
    }

    function clearSelection() {
        selected_node_id = null;
        diagramView.mark(null, 'apfa-selected');
        context_tbody.children("tr.apfa-selected").removeClass("apfa-selected");
        $('#work-steps .apfa-selected').removeClass('apfa-selected');
        $('#content-flow-chart .preview-dimmed').removeClass('preview-dimmed');
    }

    function arrangeStepCards() {
        const container = document.getElementById('work-steps');
        const groups = Object.fromEntries([...container.querySelectorAll('[data-step-group]')]
            .map(list => [list.dataset.stepGroup, list]));
        const cards = [...container.querySelectorAll('.work-step')].sort((a, b) => a.value - b.value);
        const current = cards.find(card => Number(card.dataset.node) === neighborhoodId);
        if (!current) { neighborhoodId = null; }
        const incoming = new Set();
        const outgoing = new Set();
        if (current) {
            for (const node of renderedNodes) {
                const id = Number(node.id);
                const targets = [Number(node.next_activity_id)];
                if (Number(node.is_gateway) === 1) { targets.push(Number(node.next_activity_id_on_false)); }
                if (id === neighborhoodId) { targets.forEach(target => outgoing.add(target)); }
                else if (targets.includes(neighborhoodId)) { incoming.add(id); }
            }
        }

        const ordered = {all: [], current: [], previous: [], next: [], other: []};
        for (const card of cards) {
            const id = Number(card.dataset.node);
            if (!current) { ordered.all.push(card); }
            else if (card === current) { ordered.current.push(card); }
            else if (incoming.has(id)) {
                ordered.previous.push(card);
                if (outgoing.has(id)) { ordered.next.push(id); }
            } else if (outgoing.has(id)) { ordered.next.push(card); }
            else { ordered.other.push(card); }
        }

        const focused = document.activeElement;
        for (const [name, items] of Object.entries(ordered)) {
            const list = groups[name];
            for (const [index, item] of items.entries()) {
                let element = item;
                if (typeof item === 'number') {
                    element = list.querySelector('[data-related-node="' + item + '"]');
                    if (!element) {
                        element = document.createElement('li');
                        element.dataset.relatedNode = item;
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.addEventListener('click', () => {
                            container.querySelector('.work-step[data-node="' + item + '"] .step-name')?.focus();
                        });
                        element.append(button);
                    }
                    const label = 'Go to ' + (rowField(rowForNode(item), 'title').trim() || 'activity ' + item);
                    if (element.firstElementChild.textContent !== label) { element.firstElementChild.textContent = label; }
                }
                if (list.children[index] !== element) { list.insertBefore(element, list.children[index] ?? null); }
            }
            // Cards in other lists are moved by their destination group.
            for (const reference of list.querySelectorAll('[data-related-node]')) {
                if (!items.includes(Number(reference.dataset.relatedNode))) { reference.remove(); }
            }
        }
        container.querySelector('.step-neighborhood').hidden = !current;
        groups.all.hidden = Boolean(current);
        groups.other.parentElement.hidden = ordered.other.length === 0;
        for (const name of ['previous', 'next']) { groups[name].nextElementSibling.hidden = ordered[name].length > 0; }
        document.getElementById('show-all-steps').hidden = !current;
        if (container.contains(focused) && focused !== document.activeElement) { focused.focus({preventScroll: true}); }
    }

    function showAllSteps() {
        neighborhoodId = null;
        clearSelection();
        arrangeStepCards();
    }
    $('#show-all-steps').on('click', () => {
        showAllSteps();
        document.getElementById('steps-heading').focus();
    });

    function updatePreviewFocus() {
        const chart = document.getElementById('content-flow-chart');
        const focusId = chart.querySelector('#node' + selected_node_id)
            && !document.getElementById('show-full-workflow').checked ? selected_node_id : null;
        const neighbors = new Set([focusId]);
        // The rendered IDs pair each segment and arrowhead with its endpoints.
        // Read the displayed graph so an invalid edit cannot change the last valid preview's focus.
        for (const link of chart.querySelectorAll('[id^="link"]')) {
            const endpoints = /^link(?:arr_)?(\d+)_(\d+)_[12]$/.exec(link.id);
            if (!endpoints) { continue; }
            const from = Number(endpoints[1]);
            const to = Number(endpoints[2]);
            const connected = from === focusId || to === focusId;
            if (connected) { neighbors.add(from); neighbors.add(to); }
            link.classList.toggle('preview-dimmed', focusId !== null && !connected);
        }
        for (const box of chart.querySelectorAll('.process-box')) {
            box.classList.toggle('preview-dimmed', focusId !== null && !neighbors.has(Number(box.id.slice(4))));
        }
    }

    $('#show-full-workflow').on('change', updatePreviewFocus);

    // Chart clicks reveal the card. Advanced actions can still reveal the table row.
    function selectNode(id, from) {
        if (!Number.isInteger(id)) { return; }
        clearSelection();
        selected_node_id = id;
        var row = rowForNode(id);
        const box = diagramView.mark(id, 'apfa-selected');
        row.addClass("apfa-selected");
        updatePreviewFocus();
        const card = $('#work-steps [data-node="' + id + '"]').addClass('apfa-selected');
        if (from === 'diagram' || from === 'chart') {
            const step = id === 0 ? document.getElementById('step-start') : card[0];
            const target = from === 'diagram' && $('#advanced-editor').prop('open') ? row[0] : step;
            target?.scrollIntoView({block: 'center', inline: 'nearest'});
        }
        if (from === 'table' && box) { diagramView.reveal(box); }
    }

    $("#content-flow-chart").on("click", ".process-box", function(event){
        if (arranging) { return; }
        const id = Number(this.id.slice(4));
        clearTimeout(diagramSelectionTimer);
        selectNode(id);
        neighborhoodId = id;
        arrangeStepCards();
        if (event.detail === 1) {
            // Keep the node under the pointer while a second click can open its inspector.
            diagramSelectionTimer = setTimeout(() => {
                if (selected_node_id === id) { selectNode(id, 'chart'); }
            }, 500);
        }
    });
    previewChart.addEventListener('click', event => {
        if (!arranging && !event.target.closest('.process-box')) { showAllSteps(); }
    });
    previewChart.addEventListener('focusin', event => {
        if (arranging) { return; }
        const box = event.target.closest('.process-box');
        if (!box) { return; }
        const id = Number(box.id.slice(4));
        if (id !== selected_node_id) { selectNode(id); }
        if (id !== neighborhoodId) {
            neighborhoodId = id;
            arrangeStepCards();
        }
    });

    context_tbody.on("click focusin", "tr[id^=row_id-]", function(event){
        if ($(event.target).closest(".svg-button").length) { return; }   // add/delete buttons handle themselves
        var id = stableNodeId(this);
        if (id !== selected_node_id) { selectNode(id, 'table'); }
    });

    // ---------------------------------------------------------------------------------------
    // UC-13: validation of the table as it is now. It runs after every change and before Publish,
    // and the server checks the saved draft again when publishing.
    // ---------------------------------------------------------------------------------------
    function validateTable() {
        var problems = [];
        var rows = nodeRows(context_tbody);
        var nodes = {};
        rows.each(function(){
            var id = parseInt(rowField(this, 'id'), 10);
            var title = rowField(this, 'title') || '';
            if (isNaN(id) || id <= 0 || id >= MAX_INT_ID) {
                problems.push({node: null, text: 'Row "' + title + '" has no valid id.'});
                return;
            }
            if (nodes[id]) {
                problems.push({node: id, text: 'Id ' + id + ' is used by more than one row.'});
                return;
            }
            var is_gateway = parseInt(rowField(this, 'is_gateway'), 10) === 1;
            var next = rowField(this, 'next_activity_id');
            var next_on_false = rowField(this, 'next_activity_id_on_false');
            nodes[id] = {
                title: title,
                is_gateway: is_gateway,
                next: (next === undefined || next === '') ? null : Number(next),
                next_on_false: (next_on_false === undefined || next_on_false === '') ? null : Number(next_on_false),
                condition: rowField(this, 'condition_expr')
            };
        });
        var label = function(id){ return nodes[id]?.title ? '“' + nodes[id].title + '”' : 'Step ' + id; };
        var exists = function(id){ return id === MAX_INT_ID || nodes[id] !== undefined; };

        var first = $("#next_activity_id-0").val();
        var first_id = (first === undefined || first === '') ? null : Number(first);
        if (first_id === null || isNaN(first_id)) {
            problems.push({node: 0, field: 'next_activity_id', text: 'Choose the first step.'});
        } else if (!exists(first_id)) {
            problems.push({node: 0, field: 'next_activity_id', text: 'Choose an existing step to start the process.'});
        }

        Object.keys(nodes).forEach(function(key){
            var id = parseInt(key, 10), n = nodes[key];
            if (!n.title.trim()) {
                problems.push({node: id, field: 'title', text: n.is_gateway ? 'Enter a question for this decision.' : 'Enter a name for this step.'});
            }
            if (!exists(n.next)) {
                problems.push({node: id, field: 'next_activity_id', text: label(id) + ': Choose what happens '
                    + (n.is_gateway ? 'if the answer is yes.' : 'next. Select a step or Finish process.')});
            }
            if (n.is_gateway) {
                if (!exists(n.next_on_false)) {
                    problems.push({node: id, field: 'next_activity_id_on_false', text: label(id) + ': Choose what happens if the answer is no.'});
                }
                if (n.condition !== undefined && n.condition.trim() !== '') {
                    var rule = null;
                    try { rule = JSON.parse(n.condition); } catch (e) { rule = null; }
                    if (rule === null || typeof rule !== 'object' || Array.isArray(rule)) {
                        problems.push({node: id, field: 'condition_expr', text: label(id) + ': Fix the condition rule in Advanced controls, or clear it for a manual decision.'});
                    }
                }
            }
        });

        // Reachability from START, following both gateway branches.
        var seen = {}, queue = (first_id !== null && !isNaN(first_id)) ? [first_id] : [];
        while (queue.length) {
            var cur = queue.shift();
            if (seen[cur] || !nodes[cur]) { continue; }
            seen[cur] = true;
            [nodes[cur].next, nodes[cur].is_gateway ? nodes[cur].next_on_false : null].forEach(function(t){
                if (t !== null && !isNaN(t) && !seen[t]) { queue.push(t); }
            });
        }
        Object.keys(nodes).forEach(function(key){
            var id = parseInt(key, 10);
            if (!seen[id]) {
                problems.push({node: id, text: label(id) + ': Choose this as the first step or connect another step to it.'});
            }
        });
        return problems;
    }

    function showBanner() { $('#validation-banner').trigger('focus'); }
    $("#problem-count").click(showBanner);

    // Clicking a problem selects the step and focuses the control that needs attention.
    function renderValidation(problems, heading) {
        var banner = $("#validation-banner").empty().removeClass("ok warn");
        $('#work-steps, #step-start, #advanced-editor').find('[aria-invalid]').removeAttr('aria-invalid aria-describedby');
        $('.step-error').remove();
        const count = problems.length + (problems.length === 1 ? ' problem' : ' problems');
        $("#problem-count").text(count).prop("hidden", problems.length === 0);
        const status = problems.length ? count + ' to fix before publishing.' : (heading || '');
        $('#publish-process').attr('aria-describedby', problems.length ? 'validation-status' : null);
        const announcement = $('#validation-status');
        if (announcement.text() !== status) { announcement.text(status); }
        if (problems.length === 0) {
            banner.addClass("ok").text(heading || '').prop("hidden", !heading);
            return;
        }
        banner.addClass("warn").prop("hidden", false);
        banner.append($('<strong>').text(heading || 'Fix these issues before publishing'));
        var list = $('<ul>');
        problems.forEach(function(p, index){
            var item = $('<li>');
            if (p.node !== null && p.node !== undefined) {
                const id = p.node === 0 ? 0 : activityIds.get(p.node);
                const card = id === 0 ? $('#step-start') : $('#work-steps [data-node="' + id + '"]');
                const advanced = p.field === 'condition_expr';
                const field = advanced ? $('#condition_expr-' + id)
                    : card.find(p.field && p.field !== 'title' ? '[data-link="' + p.field + '"]' : '.step-name');
                if (!card.length || !field.length) {
                    list.append(item.text(p.text));
                    return;
                }
                const errorId = 'step-error-' + index;
                const descriptions = [field.attr('aria-describedby'), errorId].filter(Boolean).join(' ');
                field.attr({'aria-invalid': 'true', 'aria-describedby': descriptions});
                const error = $('<p>', {id: errorId, class: 'step-error', text: p.text});
                if (advanced) { card.append(error); } else { field.closest('label').after(error); }
                item.append($('<button>', {type: 'button', text: p.text}).on('click', () => {
                    selectNode(id, 'diagram');
                    if (advanced) { $('#advanced-editor').prop('open', true); }
                    field.trigger('focus');
                }));
            } else {
                item.text(p.text);
            }
            list.append(item);
        });
        banner.append(list);
    }

    // The server's 422 errors ([{code, node_key|from, message}]) in the same banner.
    function renderServerErrors(heading, errors) {
        renderValidation((errors || []).map(function(e){
            var key = e.node_key !== undefined ? e.node_key : e.from;
            var id = parseInt(key, 10);
            const title = rowField(rowForNode(id), 'title');
            const node = title === undefined ? null : Number(rowField(rowForNode(id), 'id'));
            if (e.code === 'invalid_condition' && node !== null) {
                return {node, field: 'condition_expr', text: '“' + title + '”: Fix the condition rule in Advanced controls, or clear it for a manual decision.'};
            }
            return {node, text: (title ? '“' + title + '”: ' : '') + (e.message || e.code)};
        }), heading);
        if (!errors || errors.length === 0) {
            $("#validation-banner").removeClass("ok").addClass("warn");
        }
    }

    function placementControls() {
        return context_tbody.find('select[name^="flow_direction-"], select[name^="flow_direction_on_false-"]');
    }

    function gridPlacements(grid) {
        const nodes = new Map(renderedNodes.map(node => [node.id, node]));
        return placementControls().get().map(control => {
            const row = control.closest('tr');
            const id = stableNodeId(row);
            const node = nodes.get(id);
            const noBranch = control.name.startsWith('flow_direction_on_false-');
            const target = id === 0 ? renderedFirst : noBranch
                ? node?.next_activity_id_on_false : node?.next_activity_id;
            const from = grid.cells.get(id);
            const to = grid.cells.get(target);
            return {
                control, id, target,
                currentTarget: stableTarget(rowField(row, noBranch ? 'next_activity_id_on_false' : 'next_activity_id')),
                dx: from && to ? Math.sign(to.column - from.column) : null,
                dy: from && to ? Math.sign(to.row - from.row) : null
            };
        });
    }

    function updatePlacementTable(grid) {
        const showingGrid = Boolean(grid?.columnWidth);
        context_tbody.find('.grid-placement').remove();
        placementControls().prop('hidden', showingGrid);
        $('#apply-grid-placement').prop('hidden', !showingGrid || arranging);
        if (!showingGrid) { return; }
        for (const {control, dx, dy} of gridPlacements(grid)) {
            const horizontal = dx > 0 ? 'Right' : dx < 0 ? 'Left' : '';
            const vertical = dy > 0 ? 'Down' : dy < 0 ? 'Up' : '';
            const label = dx === null ? 'Unavailable' : [horizontal, vertical].filter(Boolean).join(' / ') || 'Same step';
            $(control).after($('<span>', {class: 'grid-placement', text: label}));
        }
    }

    function gridDirections() {
        if (!previewGrid?.columnWidth) { return null; }
        const placements = gridPlacements(previewGrid);
        if (placements.some(({id, target, currentTarget}) => id !== 0 && target !== currentTarget)) {
            return null;
        }
        const angles = [
            [{horizontal: -225, vertical: 135}, {horizontal: 90, vertical: 90}, {horizontal: 45, vertical: -315}],
            [{horizontal: 180, vertical: 180}, null, {horizontal: 0, vertical: 0}],
            [{horizontal: 225, vertical: -135}, {horizontal: 270, vertical: 270}, {horizontal: -45, vertical: 315}]
        ];
        const directions = new Map();
        for (const {control, id, target, dx, dy} of placements) {
            if (id === 0 || dx === null || (dx === 0 && dy === 0)) { continue; }
            const points = previewChart.querySelector('#linkarr_' + id + '_' + target + '_1 polyline')?.points;
            const verticalFirst = points?.numberOfItems > 1 && points.getItem(0).x === points.getItem(1).x;
            directions.set(control, String(angles[dy + 1][dx + 1][verticalFirst ? 'vertical' : 'horizontal']));
        }
        return directions;
    }

    function copyGridDirections() {
        if (writing) { return false; }
        const directions = gridDirections();
        if (!directions) {
            $('#preview-status').text('Wait for the preview to reflect your latest connections before copying directions.');
            return false;
        }
        let changed = false;
        for (const [control, angle] of directions) {
            if (control.value !== angle) {
                control.value = angle;
                changed = true;
            }
        }
        if (changed) {
            if (STANDARD_ADMIN) {
                $('#auto-arrange-preview').prop('checked', false);
                $('#classic-layout').prop('checked', true);
            }
            tableChanged();
            $('#save-status').text(STANDARD_ADMIN ? 'Classic directions copied. Save layout to apply them.'
                : 'Classic directions updated. Save draft to keep them.');
        } else if (!STANDARD_ADMIN || !$('#save-status').text()) {
            $('#save-status').text('Classic directions already match the grid.');
        }
        return true;
    }

    $('#apply-grid-placement').on('click', function () {
        if (!arranging) { copyGridDirections(); }
    });

    function renderPreview() {
        const focusedNode = diagramView.focusedNode();
        const scrollTop = previewChart.scrollTop;
        const scrollLeft = previewChart.scrollLeft;
        previewChart.innerHTML = previewMarkup;
        const autoArrange = $('#auto-arrange-preview').prop('checked');
        const classic = $('#classic-layout').prop('checked');
        const cells = arranging ? layoutCells : (!autoArrange && !classic && savedCells.size ? savedCells : undefined);
        previewGrid = autoArrange || cells
            ? DiagramConnectors.draw(previewChart, renderedNodes, autoArrange, cells, arranging ? firstGridRow : -2)
            : undefined;
        updatePlacementTable(previewGrid);
        if (arranging && previewGrid?.columnWidth) {
            previewChart.style.setProperty('--grid-column', previewGrid.columnWidth + 'px');
            previewChart.style.setProperty('--grid-row', previewGrid.rowHeight + 'px');
            for (const id of previewGrid.cells.keys()) {
                const box = previewChart.querySelector('#node' + id);
                box.tabIndex = 0;
                if (id === 0) { box.title = 'Move left or right along row 0'; }
            }
            const grid = previewChart.querySelector('.preview-connectors');
            const cells = [...previewGrid.cells.values()];
            grid.setAttribute('width', Math.max(Number(grid.getAttribute('width')),
                (Math.max(...cells.map(cell => cell.column)) + 2) * previewGrid.columnWidth));
            const bottomRow = Math.max(lastGridRow, ...cells.map(cell => cell.row));
            grid.setAttribute('height', Math.max(Number(grid.getAttribute('height')),
                (bottomRow - previewGrid.topRow + 1) * previewGrid.rowHeight));
            const rowLabels = document.createElement('div');
            rowLabels.className = 'layout-row-labels';
            for (let row = previewGrid.topRow; row <= bottomRow; row++) {
                const label = document.createElement('span');
                label.textContent = 'Row ' + row;
                rowLabels.append(label);
            }
            previewChart.append(rowLabels);
            previewChart.scrollTo(scrollLeft, scrollTop);
            diagramView.restoreFocus(focusedNode);
            return;
        }
        if (!arranging) {
            diagramView.enableNodeFocus(id => id !== 0 && id !== MAX_INT_ID && rowForNode(id).length > 0);
        }
        if (selected_node_id !== null) { selectNode(selected_node_id, focusedNode === undefined ? 'table' : undefined); }
        else {
            const start = previewChart.querySelector('#node0');
            if (start) { diagramView.reveal(start); }
        }
        diagramView.restoreFocus(focusedNode);
        if (neighborhoodId !== null) { arrangeStepCards(); }
    }

    $('#auto-arrange-preview, #classic-layout').on('change', function () {
        if (this.checked) {
            $('#auto-arrange-preview, #classic-layout').not(this).prop('checked', false);
        }
        renderPreview();
    });

    function setArranging(value) {
        arranging = value;
        previewChart.classList.toggle('arranging-layout', value);
        $('#arrange-layout').prop('hidden', value);
        $('#layout-toolbar').prop('hidden', !value);
        $('.steps-panel, #advanced-editor .advanced-table, #auto-arrange-preview, #classic-layout, #show-full-workflow').prop('inert', value);
        setWriting(false);
        renderPreview();
        refreshStandardLayoutSave();
    }

    $('#arrange-layout').on('click', function () {
        if (writing) { return; }
        clearTimeout(previewTimer);
        previewRequest?.abort();
        layoutUndo = [];
        firstGridRow = -2;
        lastGridRow = 2;
        layoutCells = new Map($('#auto-arrange-preview').prop('checked') && previewGrid?.columnWidth
            ? previewGrid.cells : savedCells);
        $('#undo-layout').prop('disabled', true);
        $('#layout-status').text('Drag a step to an empty grid cell.');
        setArranging(true);
        if (!previewGrid?.columnWidth) {
            setArranging(false);
            $('#preview-status').text('Complete the workflow connections before arranging the layout.');
            return;
        }
        layoutCells = new Map(previewGrid.cells);
        previewChart.scrollTop = Math.max(0,
            (.5 - previewGrid.topRow) * previewGrid.rowHeight - previewChart.clientHeight / 2);
    });

    $('#extend-grid-above, #extend-grid-below').on('click', function () {
        if (this.id === 'extend-grid-above') {
            firstGridRow = Math.max(-500, previewGrid.topRow - 1);
            renderPreview();
            previewChart.scrollTop = 0;
        } else {
            lastGridRow = Math.min(500, Math.max(lastGridRow, ...[...layoutCells.values()].map(cell => cell.row)) + 1);
            renderPreview();
            previewChart.scrollTop = previewChart.scrollHeight;
        }
    });

    function dropCell(event, id) {
        const rect = previewChart.getBoundingClientRect();
        return {
            column: Math.max(0, Math.min(500, Math.floor((event.clientX - rect.left - previewChart.clientLeft
                + previewChart.scrollLeft) / previewGrid.columnWidth))),
            row: id === 0 ? 0 : Math.max(-500, Math.min(500, previewGrid.topRow + Math.floor((event.clientY - rect.top - previewChart.clientTop
                + previewChart.scrollTop) / previewGrid.rowHeight)))
        };
    }

    function moveLayoutStep(id, cell) {
        const previous = layoutCells.get(id);
        if (previous.column === cell.column && previous.row === cell.row) { return; }
        if ([...layoutCells.values()].some(other => other.column === cell.column && other.row === cell.row)) {
            $('#layout-status').text('That cell is occupied. Choose an empty cell.');
            return;
        }
        layoutUndo.push({id, previous});
        layoutCells.set(id, cell);
        renderPreview();
        if (!previewGrid?.columnWidth) {
            layoutUndo.pop();
            layoutCells.set(id, previous);
            renderPreview();
            $('#layout-status').text('There is no clear connection from that cell. Try another one.');
            return;
        }
        $('#undo-layout').prop('disabled', false);
        if (STANDARD_ADMIN) {
            $('#save-status').empty();
            refreshStandardLayoutSave();
        } else {
            $('#layout-status').text('Step moved. Save layout to keep the change.');
        }
        previewChart.querySelector('#node' + id)?.focus({preventScroll: true});
    }

    previewChart.addEventListener('pointerdown', event => {
        const box = event.target.closest('.process-box');
        if (!arranging || writing || !previewGrid?.columnWidth || event.button !== 0 || !box) { return; }
        const id = Number(box.id.slice(4));
        if (!layoutCells.has(id)) { return; }
        event.preventDefault();
        drag = {id, pointer: event.pointerId};
        previewChart.setPointerCapture(event.pointerId);
        box.classList.add('layout-dragging');
    });
    previewChart.addEventListener('pointermove', event => {
        if (drag?.pointer !== event.pointerId) { return; }
        const {column, row} = dropCell(event, drag.id);
        previewChart.style.setProperty('--drop-column', column);
        previewChart.style.setProperty('--drop-row', row - previewGrid.topRow);
        previewChart.classList.add('layout-drop-visible');
    });
    previewChart.addEventListener('pointerup', event => {
        if (drag?.pointer !== event.pointerId) { return; }
        const {id} = drag;
        drag = null;
        previewChart.classList.remove('layout-drop-visible');
        previewChart.querySelector('.layout-dragging')?.classList.remove('layout-dragging');
        const rect = previewChart.getBoundingClientRect();
        if (event.clientX >= rect.left && event.clientX < rect.right
            && event.clientY >= rect.top && event.clientY < rect.bottom) {
            moveLayoutStep(id, dropCell(event, id));
        }
    });
    previewChart.addEventListener('lostpointercapture', () => {
        drag = null;
        previewChart.classList.remove('layout-drop-visible');
        previewChart.querySelector('.layout-dragging')?.classList.remove('layout-dragging');
    });
    previewChart.addEventListener('keydown', event => {
        const offsets = {ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1]};
        const offset = offsets[event.key];
        const id = Number(event.target.id.slice(4));
        const cell = arranging && !writing && layoutCells.get(id);
        if (!offset || !cell) { return; }
        event.preventDefault();
        if (id === 0 && offset[1]) {
            $('#layout-status').text('Start stays on row 0. Move left or right.');
            return;
        }
        const column = cell.column + offset[0];
        const row = cell.row + offset[1];
        if (column >= 0 && column <= 500 && Math.abs(row) <= 500) { moveLayoutStep(id, {column, row}); }
    });
    $('#undo-layout').on('click', function () {
        const change = layoutUndo.pop();
        if (!change) { return; }
        layoutCells.set(change.id, change.previous);
        this.disabled = layoutUndo.length === 0;
        $('#layout-status').text('Last move undone.');
        if (STANDARD_ADMIN) { $('#save-status').empty(); }
        renderPreview();
        refreshStandardLayoutSave();
    });
    $('#cancel-layout').on('click', () => { setArranging(false); $('#arrange-layout').trigger('focus'); });
    function applyManualGridToClassic() {
        if (!copyGridDirections()) { return; }
        $('#auto-arrange-preview').prop('checked', false);
        $('#classic-layout').prop('checked', true);
        setArranging(false);
        clearTimeout(previewTimer);
        func_refresh_chart();
        $('#arrange-layout').trigger('focus');
    }
    $('#apply-manual-grid').on('click', applyManualGridToClassic);
    $('#save-layout').on('click', function () {
        if (STANDARD_ADMIN) {
            applyManualGridToClassic();
            return;
        }
        if (writing) { return; }
        const cells = new Map(layoutCells);
        setWriting(true);
        saveDraft(cells).done(() => {
            savedCells = cells;
            $('#auto-arrange-preview, #classic-layout').prop('checked', false);
            $('#save-status').text('Layout saved to draft');
            setArranging(false);
            $('#arrange-layout').trigger('focus');
        }).always(() => setWriting(false));
    });

    func_refresh_chart = function(){
        node_list = createNodeList(context_tbody);   // include rows added or edited since the last change event
        const previewNodes = node_list;
        const previewFirst = stableTarget($('#next_activity_id-0').val()) || MAX_INT_ID;
        acTVTs_json = JSON.stringify([
            {id: 0, next_activity_id: previewFirst},
            ...node_list
        ]);
        previewRequest?.abort();
        previewRequest = $.ajax({
            url: APFA_API_BASE_URL + '/Process/getProcessDiagram',
            method: 'POST', contentType: 'application/json', dataType: 'html', data: acTVTs_json
        }).done(function (result, status, xhr) {
            previewMarkup = result;
            renderedNodes = previewNodes;
            renderedFirst = previewFirst;
            renderPreview();
            $('#preview-status').text(xhr.getResponseHeader('X-APFA-Dangling-Links')
                ? 'Some missing destinations are shown as Finish process.' : '');
        }).fail(function (xhr, status) {
            if (status !== 'abort') { $('#preview-status').text('Could not update preview. The last preview is still shown.'); }
        });
    };

    // POST a JSON write to the API with the session's CSRF token. A 401 means the login session
    // expired: send the user to the login page and back to this process afterwards. Validation
    // errors (422 with an errors list) are shown in the banner as well.
    let inspector;
    function apfaWrite(action, payload, failure_text, errorTarget) {
        var headers = {};
        if (CSRF_TOKEN !== null) { headers['X-CSRF-Token'] = CSRF_TOKEN; }
        return $.ajax({
            url: APFA_API_BASE_URL + '/Process/' + action,
            method: 'POST',
            contentType: 'application/json',
            dataType: 'json',
            headers: headers,
            data: JSON.stringify(payload)
        })
        .fail(function(xhr){
            var body = xhr.responseJSON || {};
            var message = body.message ? body.message : (xhr.status + " " + xhr.statusText);
            if (xhr.status === 401 && CSRF_TOKEN !== null) {
                alert(failure_text + ": " + message);
                window.location.reload();
                return;
            }
            if (errorTarget) { errorTarget.text(failure_text + ': ' + message).prop('hidden', false); }
            if (Array.isArray(body.errors) && body.errors.length) {
                renderServerErrors(failure_text + ': ' + message, body.errors);
                showBanner();
                const hookErrors = body.errors.filter(error => error.code === 'invalid_hook' && error.field);
                if (hookErrors.length && inspector) {
                    const node = Number(hookErrors[0].node_key);
                    inspector.showActionErrors(node, hookErrors.filter(error => Number(error.node_key) === node));
                    return;
                }
            }
            if (!errorTarget) { alert(failure_text + ": " + message); }
        });
    }

    async function startBrowserRun(button, context, errorTarget) {
        button.disabled = true;
        errorTarget.textContent = 'Starting process…';
        try {
            const response = await fetch(APFA_API_BASE_URL + '/Runtime/start', {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-CSRF-Token': CSRF_TOKEN},
                body: JSON.stringify({tenant_id: TENANT_ID, process_id: PROCESS_ID, version: ACTIVE_VERSION,
                    correlation_key: 'studio-' + crypto.randomUUID(), initial_context: context}),
            });
            const result = await response.json();
            if (!response.ok) { throw new Error(result.message); }
            location.assign(<?= js($runTracker) ?> + '&case=' + encodeURIComponent(result.data.execution_id));
        } catch (error) {
            errorTarget.textContent = error.message;
            button.disabled = false;
        }
    }
    function openRunInputs() {
        studioVariables.formFields(document.getElementById('studio-runtime-fields'), RUN_INPUTS);
        document.getElementById('studio-run-input-error').textContent = '';
        document.getElementById('studio-run-inputs').showModal();
    }
    $('#start-browser-run').on('click', function () {
        if (RUN_INPUTS.length === 0) {
            startBrowserRun(this, {}, document.getElementById('save-status'));
            return;
        }
        openRunInputs();
    });
    <?php if ($canRun && ($_GET['run'] ?? null) === '1'): ?>
    {
        const url = new URL(location.href);
        url.searchParams.delete('run');
        history.replaceState(history.state, '', url);
        <?php if ($useVariableStart): ?>
        openRunInputs();
        <?php else: ?>
        document.getElementById('open-run').click();
        <?php endif; ?>
    }
    <?php endif; ?>
    $('#studio-run-inputs-form').on('submit', function (event) {
        event.preventDefault();
        startBrowserRun(this.querySelector('button[type="submit"], button:not([type])'),
            studioVariables.values(document.getElementById('studio-runtime-fields'), RUN_INPUTS),
            document.getElementById('studio-run-input-error'));
    });
    $('#start-sample').on('click', async function () {
        this.disabled = true;
        $('#sample-error').prop('hidden', true);
        $('#sample-status').text('Starting sample run…');
        try {
            const response = await fetch(APFA_API_BASE_URL + '/Creator/startSample/' + encodeURIComponent(TENANT_ID), {
                method: 'POST',
                headers: {'Content-Type': 'application/json', 'X-CSRF-Token': CSRF_TOKEN},
                body: '{}',
            });
            const result = await response.json();
            if (!response.ok) { throw new Error(result.message); }
            location.assign(<?= js($runTracker) ?> + '&case=' + encodeURIComponent(result.data.execution_id));
        } catch (error) {
            $('#sample-status').empty();
            $('#sample-error').text(error.message).prop('hidden', false);
            this.disabled = false;
        }
    });

    // D1: save the current table as a draft. Every node is sent as modified, rows removed
    // with the delete button are sent as deleted_nodes, and the START row's next node as first_node.
    function saveDraft(cells) {
        node_list = createNodeList(context_tbody);
        const invalidLinks = linkInputs().filter(function () { return stableTarget(this.value) === ''; });
        if (invalidLinks.length) {
            renderValidation(validateTable());
            $('#save-status').text('Fix the marked connections before saving.');
            showBanner();
            return $.Deferred().reject().promise();
        }
        var payload = {
            tenant_id: TENANT_ID,
            process_id: PROCESS_ID,
            first_node: stableTarget($('#next_activity_id-0').val()),
            nodes: node_list.map((node, index) => ({...node, modified: true, editor_order: index + 1,
                layout_cell: cells?.get(node.id)})),
            deleted_nodes: deleted_node_ids.filter(function(id){
                return !node_list.some(function(n){ return n.id == id; });
            })
        };
        if (cells) {
            payload.terminal_columns = {};
            for (const [type, id] of [['start', 0], ['end', MAX_INT_ID]]) {
                if (cells.has(id)) { payload.terminal_columns[type] = cells.get(id).column; }
            }
            if (cells.has(MAX_INT_ID)) { payload.end_row = cells.get(MAX_INT_ID).row; }
        }
        if (variablesChanged) {
            const tasks = new Set(node_list.filter(node => Number(node.is_gateway) === 0).map(node => String(node.id)));
            payload.variables = {inputs: VARIABLE_SETTINGS.inputs,
                steps: Object.fromEntries(Object.entries(VARIABLE_SETTINGS.steps).filter(([id]) => tasks.has(id)))};
        }
        return apfaWrite('saveProcessData', payload, 'Save failed', $('#save-status'))
        .done(function(){
            deleted_node_ids = [];
            variablesChanged = false;
            nodeRows(context_tbody).removeAttr('data-role-changed data-hooks-changed');
            if (!HAS_DRAFT) { $('#process-state').text('Draft').attr('data-tone', 'default'); }
            HAS_DRAFT = true;
            setDirty(false);
        });
    }

    func_save_draft = function(){
        if (TENANT_ID === null || PROCESS_ID === null || writing) { return; }
        const firstSave = !HAS_DRAFT;
        setWriting(true);
        $('#save-status').text('Saving draft…');
        saveDraft().done(function(){
            $('#save-status').text('Draft saved');
            if (firstSave) { location.reload(); }
        }).always(() => setWriting(false));
    };

    // UC-13: check the table first and stop with the problems listed in the banner; the server
    // validates the saved draft again (links, FALSE branches, reachability, conditions).
    // Unsaved edits are saved as the draft before publishing, after the user agrees.
    func_publish = function(){
        if (TENANT_ID === null || PROCESS_ID === null || writing) { return; }
        var problems = validateTable();
        renderValidation(problems);
        if (problems.length) {
            showBanner();
            return;
        }
        var question = dirty
            ? "Save your changes and publish this process?"
            : "Publish this draft?";
        if (!confirm(question)) { return; }
        setWriting(true);
        $('#save-status').text('Publishing…');
        var publish = function(){
            apfaWrite('publishProcess', {tenant_id: TENANT_ID, process_id: PROCESS_ID}, 'Publish failed', $('#save-status'))
            .done(function(result){
                renderValidation([], "Published" + (result.data && result.data.version ? " as version " + result.data.version : "") + ".");
                location.assign(location.pathname + (STANDARD_WORKSPACE ? '?standard_admin=1' + ADMIN_CONTEXT + '&version=' : '?version=')
                    + encodeURIComponent(result.data.version));
            }).always(() => setWriting(false));
        };
        if (dirty) { saveDraft().done(publish).fail(() => setWriting(false)); } else { publish(); }
    };

    const cloneModal = document.querySelector('#clone-modal');
    let cloneSource;
    $('#clone-from-library, #copy-process, [data-catalog-clone]').click(function () {
        $('#clone-process-heading').text(this.id === 'copy-process' ? 'Make a copy' : 'Use this template');
        cloneSource = this.dataset.catalogClone
            ? {id: Number(this.dataset.catalogClone), name: this.dataset.templateName, tenant: '__library__', version: null}
            : {id: PROCESS_ID, name: SOURCE_NAME, tenant: SOURCE_TENANT, version: SOURCE_VERSION};
        const names = new Set(WORKSPACE_NAMES.map(name => name.toLowerCase()));
        let name = cloneSource.name;
        if (cloneSource.tenant === TENANT_ID || names.has(name.toLowerCase())) {
            for (let copy = 1; ; copy++) {
                const suffix = ' (Copy ' + copy + ')';
                name = Array.from(cloneSource.name).slice(0, 255 - suffix.length).join('') + suffix;
                if (!names.has(name.toLowerCase())) { break; }
            }
        }
        cloneModal.querySelector('[name="name"]').value = name;
        cloneModal.showModal();
    });
    $('#cancel-clone').click(() => cloneModal.close());
    $('#clone-process').submit(function (event) {
        event.preventDefault();
        const submit = $(this).find(':submit').prop('disabled', true);
        apfaWrite('cloneFromLibrary', {
            tenant_id: TENANT_ID,
            process_id: cloneSource.id,
            source_tenant_id: cloneSource.tenant,
            source_version: cloneSource.version,
            name: this.elements.name.value
        }, 'Clone failed').done(result => {
            location.assign(<?= js($workspaceUrl) ?> + result.data.process_id + '?navigation=draft-landing');
        }).always(() => submit.prop('disabled', false));
    });

    wireRow(context_tbody);
    $(".content-area .svg-button.chart-refresh").attr({role: 'button', tabindex: '0', 'aria-label': 'Refresh preview'}).click(func_refresh_chart);
    $('.content-area').on('keydown', '.svg-button[role="button"]', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this.click();
        }
    });

    $("#append-activity").click(function(){ appendBeforeEnd(false); });

    $("#append-gateway").click(function(){ appendBeforeEnd(true); });

    $('#add-manual, #add-decision').click(function () {
        $('#add-step').prop('open', false);
        appendBeforeEnd(this.id === 'add-decision', true);
    });

    $("#save-draft").click(func_save_draft);

    $("#publish-process").click(func_publish);

    renderPreview();
    renderSteps();
    if (PROCESS_ID !== null) {
        inspector = initNodeInspector({
            chart: document.getElementById('content-flow-chart'),
            diagramView,
            getRow: id => id === 0 || id === MAX_INT_ID ? null : rowForNode(id)[0],
            getTitle: row => rowField(row, 'title'),
            isGateway: row => rowField(row, 'is_gateway') === '1',
            getKind: row => stepKind(row, rowField(row, 'is_gateway') === '1'),
            selectNode,
            tableChanged,
            canOpen: () => !writing && !arranging,
            catalogUrl: APFA_API_BASE_URL + '/Process/getAvailableRoles/' + encodeURIComponent(TENANT_ID),
            parcelUrl: <?= js(WebhookDestination::isParcel(WebhookDestination::PARCEL_URL) ? WebhookDestination::PARCEL_URL : '') ?>,
        });
        const linkedStep = new URLSearchParams(location.search).get('step');
        if (<?= js($selectedVersion !== null) ?> && /^[1-9]\d{0,9}$/.test(linkedStep ?? '')) {
            inspector.openAt(Number(linkedStep));
        }
        initStudioVariables({
            rows: () => nodeRows(context_tbody).get().map(row => ({
                id: stableNodeId(row),
                title: rowField(row, 'title'),
                hooks: JSON.parse(row.dataset.hooks || '[]'),
                rule: row.querySelector('[name^="condition_expr-"]'),
            })),
            current: () => VARIABLE_SETTINGS,
            readOnly: READ_ONLY,
            inspect: id => inspector.openAt(id),
            changed: values => {
                VARIABLE_SETTINGS = values;
                variablesChanged = true;
                $('#save-status').empty();
                setDirty(true);
            },
        });
    }
    if (!READ_ONLY) { renderValidation(validateTable()); }
    setDirty(false);

    if (STANDARD_WORKSPACE) {
        $('[data-standard-edit]').on('click', function () { location.assign(this.dataset.standardEdit); });
        if (document.getElementById('standard-process-search')) {
            ProcessView.filterTemplates({
            input: document.getElementById('standard-process-search'),
            list: document.getElementById('standard-process-list'),
            items: '[data-standard-template]',
            status: document.getElementById('standard-process-search-status'),
            folders: '[data-standard-folder]',
            });
        }
        if (STANDARD_ADMIN && PROCESS_ID !== null) {
            const controls = placementControls().get().filter(control => stableNodeId(control.closest('tr')) !== 0);
            const original = new Map(controls.map(control => [control, control.value]));
            const button = $('#save-standard-layout');
            const receiptKey = 'apfa:standard-layout:' + PROCESS_ID + ':' + ACTIVE_VERSION;
            const changed = () => controls.filter(control => control.value !== original.get(control));
            function gridHasMoves() {
                const startingCells = new Map();
                for (const {id, previous} of layoutUndo) {
                    if (!startingCells.has(id)) { startingCells.set(id, previous); }
                }
                return [...startingCells].some(([id, previous]) => {
                    const cell = layoutCells.get(id);
                    return previous.column !== cell.column || previous.row !== cell.row;
                });
            }
            function updateLayoutSave() {
                const hasChanges = changed().length > 0;
                const moved = arranging && gridHasMoves();
                const directions = moved ? gridDirections() : null;
                const canSave = moved ? Boolean(directions && controls.some(control =>
                    (directions.get(control) ?? control.value) !== original.get(control))) : hasChanges;
                setDirty(hasChanges);
                button.prop('disabled', writing || !canSave);
                if (moved) {
                    $('#layout-status').text(canSave ? 'Step moved. Save layout to keep the new Classic directions.'
                        : 'The grid moved, but the Classic directions are unchanged.');
                }
            }
            refreshStandardLayoutSave = updateLayoutSave;
            function clearPlacementErrors() {
                $('.standard-placement-error').remove();
                for (const control of controls) {
                    control.removeAttribute('aria-invalid');
                    control.removeAttribute('aria-describedby');
                }
            }
            for (const control of controls) {
                control.disabled = false;
                control.setAttribute('aria-label', control.name.startsWith('flow_direction_on_false-')
                    ? 'No branch placement' : 'Next Element Placement');
            }
            $('#tbody-activities').on('change', 'select[name^="flow_direction"]', function () {
                clearPlacementErrors();
                $(this).closest('tr').find('.field-error').remove();
                updateLayoutSave();
            });
            $('#apply-grid-placement, #save-layout').on('click', function () {
                clearPlacementErrors();
                updateLayoutSave();
            });
            if (sessionStorage.getItem(receiptKey)) {
                sessionStorage.removeItem(receiptKey);
                $('#save-status').text('Layout saved. Showing the reloaded Standard definition.');
            }
            $('#discard-standard-layout').on('click', function () {
                setDirty(false);
                location.reload();
            });
            button.on('click', async function () {
                if (writing) { return; }
                const wasArranging = arranging;
                if (wasArranging) {
                    if (gridHasMoves()) {
                        $('#save-layout').trigger('click');
                    } else {
                        setArranging(false);
                    }
                    if (arranging) {
                        $('#save-status').text('The grid is not ready. Check the preview before saving.');
                        return;
                    }
                }
                clearPlacementErrors();
                const edits = new Map();
                for (const control of changed()) {
                    const id = stableNodeId(control.closest('tr'));
                    const field = control.name.startsWith('flow_direction_on_false-') ? 'flow_direction_on_false' : 'flow_direction';
                    if (!edits.has(id)) { edits.set(id, {id}); }
                    edits.get(id)[field] = Number(control.value);
                }
                if (!edits.size) {
                    $('#save-status').text(wasArranging
                        ? 'The new grid positions have the same Classic directions. Change a connector’s direction to save a layout change.'
                        : 'No Classic placement changes to save. Open Arrange layout or edit a placement under Advanced controls.');
                    return;
                }
                setWriting(true);
                $('#save-status').text('Saving layout…');
                button.prop('disabled', true);
                $('#discard-standard-layout').prop('disabled', true);
                try {
                    const response = await fetch(APFA_API_BASE_URL + '/Process/saveStandardLayout', {
                        method: 'POST',
                        headers: {'Content-Type': 'application/json', 'X-CSRF-Token': CSRF_TOKEN},
                        body: JSON.stringify({process_id: PROCESS_ID, version: ACTIVE_VERSION,
                            revision: STANDARD_LAYOUT_REVISION, changes: [...edits.values()]})
                    });
                    const result = await response.json();
                    if (!response.ok) {
                        for (const error of result.errors ?? []) {
                            const control = document.getElementById(error.field + '-' + error.node_key);
                            if (!controls.includes(control)) { continue; }
                            const id = 'placement-error-' + control.id;
                            $(control).after($('<span>', {id, class: 'standard-placement-error', text: error.message}));
                            control.setAttribute('aria-invalid', 'true');
                            control.setAttribute('aria-describedby', id);
                        }
                        $('#save-status').text(result.message || 'Could not save the layout.');
                        return;
                    }
                    sessionStorage.setItem(receiptKey, 'saved');
                } catch {
                    $('#save-status').text('Could not confirm the save. Reload the Standard definition before retrying.');
                    return;
                } finally {
                    setWriting(false);
                    updateLayoutSave();
                    $('#discard-standard-layout').prop('disabled', false);
                }
                setDirty(false);
                location.reload();
            });
        }
    }

    $(window).on("beforeunload", function(){ return dirty || (arranging && layoutUndo.length) ? true : undefined; });
});
</script>

</body>
</html>
