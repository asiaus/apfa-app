<?php
declare(strict_types=1);

use APFA\Api\Auth\StudioSession;
use APFA\Api\Auth\WorkflowPolicy;
use APFA\Api\Controllers\ProcessController;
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

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
$mailboxes = $store?->list($tenant, $principal->id) ?? [];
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
    <script src="js/studio-shell.js" defer></script>
</head>
<body class="studio studio-body">
<a class="studio-skip" href="#main">Skip to main content</a>
<nav id="workspace-navigation" class="studio-rail" aria-label="Workspace">
    <?php $workspace = 'ProcessFlow.php/' . rawurlencode($tenant) . '/'; ?>
    <a class="studio-brand" href="<?= e($workspace . '0') ?>"><strong>APFA</strong> Personal workspace</a>
    <?php
    $studioProcesses = (new ProcessController(null, $principal))->workspace($tenant, 0)['processes'];
    $studioProcessBase = $workspace;
    $studioSelectedProcess = null;
    require __DIR__ . '/partials/studio-process-links.php';
    ?>
    <a href="<?= e($workspace . '0?catalog=1') ?>">Template library</a>
    <?php
    $runLink = 'run.php?tenant=' . rawurlencode($tenant);
    $integrationLink = 'integrations.php?tenant=' . rawurlencode($tenant);
    $adminLink = WorkflowPolicy::canEditStandardLayout($principal) ? 'ProcessFlow.php/__library__/0?standard_admin=1' : null;
    $activeDestination = 'My Integrations';
    $signOutUrl = ($principal->attributes['auth'] ?? null) === 'creator_session' ? 'login.php' : null;
    $studioCsrf = $csrf;
    require __DIR__ . '/partials/studio-destinations.php';
    ?>
</nav>
<?php require __DIR__ . '/partials/studio-nav-dialog.php'; ?>
<header class="studio-bar">
    <h1>My Integrations</h1>
    <?php require __DIR__ . '/partials/studio-nav-toggle.php'; ?>
</header>
<main id="main" class="studio-main studio-split" tabindex="-1">
    <section class="tracker-card" aria-labelledby="connected-senders">
        <h2 id="connected-senders">Connected email senders</h2>
        <?php if ($mailboxes === []): ?><p>No senders added yet.</p><?php endif; ?>
        <?php if ($mailboxes !== []): ?>
        <ul class="mailbox-list"><?php foreach ($mailboxes as $mailbox): ?>
            <li><strong><?= e($mailbox['label']) ?></strong><span><?= e($mailbox['sender']) ?></span></li>
        <?php endforeach; ?></ul>
        <?php endif; ?>
    </section>
    <section class="tracker-card" aria-labelledby="add-sender">
        <h2 id="add-sender">Add an email sender</h2>
        <p>Use the provider’s outgoing SMTP server. The password is stored encrypted and used only on the server.</p>
        <?php if ($error !== ''): ?><p id="sender-error" class="studio-error" role="alert"><?= e($error) ?></p><?php endif; ?>
        <?php if ($store === null): ?><p role="status">Private mailbox storage is unavailable on this deployment.</p><?php else: ?>
        <form method="post" class="mailbox-form"<?= $error === '' ? '' : ' aria-describedby="sender-error"' ?>>
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <label>Connection name <input name="label" maxlength="80" value="<?= e(senderValue('label', 80)) ?>" required></label>
            <label>Outbound SMTP server <input name="host" maxlength="253" placeholder="smtp.example.com" value="<?= e(senderValue('host', 253)) ?>" required></label>
            <label>SMTP security
                <select name="port"><option value="465">TLS (465)</option><option value="587"<?= senderValue('port', 3) === '587' ? ' selected' : '' ?>>STARTTLS (587)</option></select>
            </label>
            <label>Sender email <input name="sender" type="email" maxlength="254" value="<?= e(senderValue('sender', 254)) ?>" required></label>
            <label>SMTP user ID <input name="username" maxlength="254" autocomplete="off" value="<?= e(senderValue('username', 254)) ?>" required></label>
            <label>SMTP password <input name="password" type="password" maxlength="1024" autocomplete="new-password" required></label>
            <button type="submit" class="primary">Save sender</button>
            <p class="studio-form-status" role="status"></p>
        </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
