<?php
declare(strict_types=1);

use APFA\Api\Auth\StudioSession;
use APFA\Api\Auth\WorkflowPolicy;
use APFA\Api\ServiceRegistry;
use APFA\Engine\Auth\AuthenticationException;
use APFA\Engine\Auth\AuthorizationException;
use APFA\Engine\Auth\AuthRequest;
use APFA\Engine\ProcessRepository;
use APFA\Engine\ProcessValidationException;
use APFA\Engine\Runtime\MailboxStore;

ini_set('display_errors', '0');
header('Cache-Control: private, no-store');
require dirname(__DIR__) . '/bootstrap.php';

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function senderValue(string $field, int $limit): string
{
    $value = $_POST[$field] ?? '';
    return is_string($value) ? substr($value, 0, $limit) : '';
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST', true, 405);
    exit;
}
try {
    $tenant = ProcessRepository::requireTenantId($_GET['tenant'] ?? apfa_env('APFA_DEFAULT_TENANT_ID'));
} catch (InvalidArgumentException) {
    http_response_code(400);
    exit('Choose a workspace.');
}
$bootstrap = apfa_env('APFA_HOST_BOOTSTRAP');
if ($bootstrap !== null) {
    require $bootstrap;
}
$self = '/apfa-app/integrations.php?tenant=' . rawurlencode($tenant);
$server = $_SERVER;
// Authenticate as a read, then verify the form CSRF token below before any write.
$server['REQUEST_METHOD'] = 'GET';
try {
    $principal = ServiceRegistry::authProvider()->authenticate(AuthRequest::fromGlobals($server, $_COOKIE, '/Creator/myRuns'));
} catch (AuthenticationException) {
    header('Location: login.php?next=' . rawurlencode($self), true, 303);
    exit;
} catch (AuthorizationException) {
    http_response_code(403);
    exit('Workspace access denied.');
}
$csrf = StudioSession::csrfToken($principal);
if ($csrf === null || $tenant === ProcessRepository::LIBRARY_TENANT || !WorkflowPolicy::allows($principal, $tenant, 'write')) {
    http_response_code(403);
    exit('Workspace access denied.');
}
$store = MailboxStore::configured();
$error = '';
if ($method === 'POST') {
    $token = $_POST['csrf_token'] ?? null;
    if (!is_string($token) || !hash_equals($csrf, $token)) {
        http_response_code(403);
        exit('Invalid or missing CSRF token.');
    }
    try {
        if ($store === null) {
            throw new RuntimeException('Mailbox storage is unavailable');
        }
        if (array_diff(array_keys($_POST), ['csrf_token', 'label', 'host', 'port', 'sender', 'username', 'password']) !== []) {
            throw new RuntimeException('Unknown form fields');
        }
        $store->add($tenant, $principal->id, $_POST);
        header('Location: ' . $self, true, 303);
        exit;
    } catch (ProcessValidationException $exception) {
        http_response_code(422);
        $error = $exception->getMessage();
    } catch (Throwable $exception) {
        http_response_code(503);
        $error = 'The mailbox could not be saved.';
    }
}
$connectionStore = $store;
$connectionItems = $connectionStore?->list($tenant, $principal->id) ?? [];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>My Integrations · APFA</title>
    <link rel="stylesheet" href="css/apfa.css">
    <link rel="stylesheet" href="css/container-11-runs.css">
    <link rel="stylesheet" href="css/container-13-integrations.css">
    <link rel="stylesheet" href="css/container-14-studio.css">
    <link rel="stylesheet" href="css/container-15-navigation.css">
    <script src="js/process-view.js" defer></script>
    <script src="js/studio-run-lists.js" defer></script>
    <script src="js/studio-shell.js" defer></script>
</head>
<body class="studio studio-body">
<a class="studio-skip" href="#main">Skip to main content</a>
<?php
    $workspace = 'ProcessFlow.php/' . rawurlencode($tenant) . '/';
    $runLink = 'run.php?tenant=' . rawurlencode($tenant);
    $integrationLink = 'integrations.php?tenant=' . rawurlencode($tenant);
    $adminLink = WorkflowPolicy::canEditStandardLayout($principal) ? 'ProcessFlow.php/__library__/0?standard_admin=1&workspace=' . rawurlencode($tenant) : null;
    $activeDestination = 'Connect';
    $studioRuntimePage = $studioRuntimePanel = 'connect';
    $signOutUrl = in_array($principal->attributes['auth'] ?? null, ['creator_session', 'local_directory'], true) ? 'login.php' : null;
    $studioCsrf = $csrf;
    require __DIR__ . '/partials/studio-workspace-nav.php';
?>
<header class="studio-bar">
    <div><a class="studio-workspace-context" href="<?= e($workspace . '0') ?>"><?= e($studioWorkspaceName) ?></a>
    <h1>My Integrations</h1></div>
    <?php require __DIR__ . '/partials/studio-nav-toggle.php'; ?>
</header>
<main id="main" class="studio-main" tabindex="-1">
    <section class="tracker-card" aria-labelledby="connected-senders">
        <div class="studio-list-heading">
            <h2 id="connected-senders" tabindex="-1">Connected email senders</h2>
            <?php if ($store !== null): ?>
                <button type="button" class="primary" data-studio-show-dialog="new-connection" aria-label="New connection">New</button>
            <?php endif; ?>
        </div>
        <?php if ($store === null): ?>
            <p id="sender-storage-status" role="status">Private mailbox storage is unavailable. Ask your APFA administrator to configure
                <code>APFA_MAILBOX_DIRECTORY</code> and <code>APFA_MAILBOX_KEY</code> before you add an email sender.</p>
        <?php else: ?>
            <?php require __DIR__ . '/partials/studio-connection-list.php'; ?>
        <?php endif; ?>
    </section>
</main>
<?php if ($store !== null): ?>
    <dialog id="new-connection" class="studio-list-dialog" aria-labelledby="add-sender"<?= $error !== '' || ($_GET['new'] ?? null) === '1' ? ' data-studio-dialog-on-load' : '' ?>>
        <h2 id="add-sender" tabindex="-1">Add an email sender</h2>
        <p>Use the provider’s outgoing SMTP server. The password is stored encrypted and used only on the server.</p>
        <?php if ($error !== ''): ?><p id="sender-error" class="studio-error" role="alert"><?= e($error) ?></p><?php endif; ?>
        <form method="post" action="<?= e($self) ?>" class="mailbox-form"<?= $error === '' ? '' : ' aria-describedby="sender-error"' ?>>
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <label>Connection name <input name="label" maxlength="80" value="<?= e(senderValue('label', 80)) ?>" required></label>
            <label>Outbound SMTP server <input name="host" maxlength="253" placeholder="smtp.example.com" value="<?= e(senderValue('host', 253)) ?>" required></label>
            <label>SMTP security
                <select name="port"><option value="465">TLS (465)</option><option value="587"<?= senderValue('port', 3) === '587' ? ' selected' : '' ?>>STARTTLS (587)</option></select>
            </label>
            <label>Sender email <input name="sender" type="email" maxlength="254" value="<?= e(senderValue('sender', 254)) ?>" required></label>
            <label>SMTP user ID <input name="username" maxlength="254" autocomplete="off" required></label>
            <label>SMTP password <input name="password" type="password" maxlength="1024" autocomplete="new-password" required></label>
            <button type="submit" class="primary">Save sender</button>
            <p class="studio-form-status" role="status"></p>
        </form>
        <form method="dialog"><button type="submit">Cancel</button></form>
    </dialog>
<?php endif; ?>
</body>
</html>
