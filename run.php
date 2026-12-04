<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
require dirname(__DIR__) . '/bootstrap.php';

use APFA\Api\Auth\CreatorSession;
use APFA\Api\Auth\StudioSession;
use APFA\Api\Auth\WorkflowPolicy;
use APFA\Api\ServiceRegistry;
use APFA\Engine\Auth\AuthenticationException;
use APFA\Engine\Auth\AuthorizationException;
use APFA\Engine\Auth\AuthRequest;
use APFA\Engine\NodeGraphics;
use APFA\Engine\ProcessRepository;

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

try {
    $tenant = ProcessRepository::requireTenantId($_GET['tenant'] ?? apfa_env('APFA_DEFAULT_TENANT_ID'));
} catch (InvalidArgumentException) {
    http_response_code(400);
    exit('Choose a workspace.');
}
$hostBootstrap = apfa_env('APFA_HOST_BOOTSTRAP');
if ($hostBootstrap !== null) {
    require $hostBootstrap;
}
try {
    $principal = ServiceRegistry::authProvider()->authenticate(
        AuthRequest::fromGlobals($_SERVER, $_COOKIE, '/Creator/myRuns'));
} catch (AuthenticationException) {
    if (CreatorSession::isEnabled()) {
        $next = (string) ($_SERVER['SCRIPT_NAME'] ?? '/apfa-app/run.php') . '?' . ($_SERVER['QUERY_STRING'] ?? '');
        header('Location: login.php?next=' . rawurlencode($next), true, 303);
        exit;
    }
    http_response_code(401);
    exit('Sign in through your workspace to view runs and tasks.');
} catch (AuthorizationException) {
    http_response_code(403);
    exit('Workspace access denied.');
}
$csrf = StudioSession::csrfToken($principal);
if ($csrf === null || $tenant === ProcessRepository::LIBRARY_TENANT || !WorkflowPolicy::allows($principal, $tenant, 'read')) {
    http_response_code(403);
    exit('Workspace access denied.');
}
$api = apfa_api_base_url();
$workspace = 'ProcessFlow.php/' . rawurlencode($tenant) . '/';
$tasksView = ($_GET['view'] ?? null) === 'tasks';
$canStartRun = WorkflowPolicy::allows($principal, $tenant, 'write');
$pageTitle = $tasksView ? 'Pending tasks' : 'Runs';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($pageTitle) ?> · APFA</title>
    <link rel="stylesheet" href="css/apfa.css">
    <link rel="stylesheet" href="css/container-11-runs.css">
    <link rel="stylesheet" href="css/container-12-variables.css">
    <link rel="stylesheet" href="css/container-14-studio.css">
    <link rel="stylesheet" href="css/container-15-navigation.css">
    <style><?= str_replace('<', '', (new NodeGraphics())->publishCSS()) ?></style>
    <script src="js/variable-controls.js" defer></script>
    <script src="js/connector-routing.js?v=shared-branch-label" defer></script>
    <script src="js/process-view.js" defer></script>
    <script src="js/studio-run-lists.js" defer></script>
    <script src="js/studio-shell.js" defer></script>
    <script src="js/run-tracker.js?v=routed-diagram" defer></script>
</head>
<body class="run-tracker studio studio-body" data-api="<?= e($api) ?>" data-tenant="<?= e($tenant) ?>" data-csrf="<?= e($csrf) ?>"
    data-workspace="<?= e($workspace) ?>">
<a class="studio-skip" href="#main">Skip to main content</a>
<?php
    $runLink = 'run.php?tenant=' . rawurlencode($tenant);
    $integrationLink = $canStartRun ? 'integrations.php?tenant=' . rawurlencode($tenant) : null;
    $adminLink = WorkflowPolicy::canEditStandardLayout($principal) ? 'ProcessFlow.php/__library__/0?standard_admin=1&workspace=' . rawurlencode($tenant) : null;
    $activeDestination = $pageTitle;
    $studioRuntimePage = 'runs';
    $studioRuntimePanel = $tasksView ? 'tasks' : 'runs';
    $signOutUrl = in_array($principal->attributes['auth'] ?? null, ['creator_session', 'local_directory'], true) ? 'login.php' : null;
    $studioCsrf = $csrf;
    require __DIR__ . '/partials/studio-workspace-nav.php';
?>
<header class="studio-bar">
    <div><a class="studio-workspace-context" href="<?= e($workspace . '0') ?>"><?= e($studioWorkspaceName) ?></a>
    <h1><?= e($pageTitle) ?></h1></div>
    <?php require __DIR__ . '/partials/studio-nav-toggle.php'; ?>
</header>
<main id="main" class="tracker-main studio-main" tabindex="-1">
    <p id="tracker-status" class="studio-error" role="status" hidden></p>
    <div id="tracker-case" hidden>
        <h2 id="tracker-case-title" tabindex="-1" aria-live="polite"></h2>
        <section id="tracker-failure" class="tracker-card tracker-failure" aria-labelledby="tracker-failure-heading" hidden>
            <h3 id="tracker-failure-heading">This case stopped</h3>
            <p id="tracker-failure-cause"></p>
            <p id="tracker-recovery"></p>
            <a id="tracker-inspect-step" hidden>Inspect published step</a>
        </section>
        <p id="tracker-sample-result" class="tracker-card" role="status" hidden></p>
        <section id="tracker-quote-summary" class="tracker-card" aria-labelledby="tracker-quote-heading" hidden>
            <h3 id="tracker-quote-heading">Quote outcome</h3>
            <p id="tracker-quote-comparison"></p>
            <p id="tracker-quote-registration"></p>
        </section>
        <div class="tracker-case-grid">
            <section id="tracker-current-card" class="tracker-card" aria-labelledby="tracker-current-heading">
                <h3 id="tracker-current-heading" tabindex="-1">Current step and next action</h3>
                <p id="tracker-current" aria-live="polite"></p>
                <p id="tracker-waiting-time" hidden></p>
                <p id="tracker-next-action" hidden></p>
                <p id="tracker-action-status" role="status" hidden></p>
                <section id="tracker-invitation" aria-labelledby="tracker-invitation-heading" hidden>
                    <h4 id="tracker-invitation-heading">Email invitation</h4>
                    <p id="tracker-invitation-recipient"></p>
                    <p id="tracker-invitation-delivery" aria-live="polite"></p>
                    <p id="tracker-invitation-decision" aria-live="polite"></p>
                    <button type="button" id="tracker-invitation-resend" hidden>Resend email with a new link</button>
                </section>
                <form id="tracker-complete" hidden>
                    <div id="tracker-output-fields" class="studio-fields"></div>
                    <label for="tracker-notes">Notes (optional)</label>
                    <textarea id="tracker-notes" maxlength="2000" rows="3"></textarea>
                    <div class="tracker-completion">
                        <button type="submit" class="primary" value="complete">Complete Step</button>
                        <button type="submit" class="primary" value="yes" hidden>Yes</button>
                        <button type="submit" value="no" hidden>No</button>
                    </div>
                </form>
            </section>
            <section class="tracker-card" aria-labelledby="tracker-position">
                <h3 id="tracker-position">Where is it?</h3>
                <p id="tracker-location"></p>
                <?php
                $diagramId = 'tracker-diagram';
                $diagramMarkup = '';
                require __DIR__ . '/partials/process-diagram.php';
                ?>
                <p id="tracker-diagram-error" role="status"></p>
            </section>
        </div>
        <details id="tracker-variables" class="tracker-card" hidden>
            <summary>Variables</summary>
            <div id="tracker-variable-content"></div>
        </details>
        <section class="tracker-card" aria-labelledby="tracker-history-heading">
            <h3 id="tracker-history-heading">What happened?</h3>
            <ol id="tracker-history"></ol>
        </section>
    </div>
    <div class="tracker-lists">
        <?php if ($tasksView): ?>
        <section class="tracker-card" aria-labelledby="tracker-inbox-heading">
            <h2 id="tracker-inbox-heading" tabindex="-1">Pending tasks</h2>
            <ul id="tracker-inbox" data-studio-run-results="tasks"></ul>
        </section>
        <?php else: ?>
        <section class="tracker-card" aria-labelledby="tracker-list-heading">
            <div class="studio-list-heading">
                <h2 id="tracker-list-heading" tabindex="-1">My runs</h2>
                <?php if ($canStartRun): ?><button type="button" class="primary" data-studio-show-dialog="new-run" aria-label="New run">New</button><?php endif; ?>
            </div>
            <div id="tracker-list" data-studio-run-results="runs"></div>
        </section>
        <?php endif; ?>
    </div>
</main>
<?php if ($canStartRun): ?>
<?php
$runnableProcesses = static function (array $tree, array $folders = []) use (&$runnableProcesses, $tenant): Generator {
    foreach ($tree as $item) {
        if (!$item['is_executable']) {
            yield from $runnableProcesses($item['children'], [...$folders, $item['name']]);
            continue;
        }
        $published = array_filter($item['versions'], static fn (array $version): bool =>
            $version['tenant_id'] === $tenant && $version['status'] === 'published');
        if ($published !== []) {
            yield ['id' => $item['id'], 'name' => $item['name'], 'folders' => implode(' / ', $folders),
                'version' => max(array_column($published, 'version'))];
        }
    }
};
$newRunChoices = iterator_to_array($runnableProcesses($studioProcessTree), false);
?>
<dialog id="new-run" class="studio-list-dialog" aria-labelledby="new-run-title"<?= ($_GET['new'] ?? null) === '1' ? ' data-studio-dialog-on-load' : '' ?>>
    <h2 id="new-run-title">Select a process to run</h2>
    <?php if ($newRunChoices === []): ?>
        <p>This workspace has no published processes.</p>
        <p><a href="<?= e($workspace . '0?navigation=processes') ?>">Go to Your processes</a></p>
    <?php else: ?>
        <ul class="studio-run-choices">
        <?php foreach ($newRunChoices as $choice): ?>
            <li>
                <a href="<?= e($workspace . $choice['id'] . '?version=' . $choice['version'] . '&run=1') ?>"><?= e($choice['name']) ?></a>
                <?php if ($choice['folders'] !== ''): ?><small><?= e($choice['folders']) ?></small><?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <form method="dialog"><button type="submit">Cancel</button></form>
</dialog>
<?php endif; ?>
</body>
</html>
