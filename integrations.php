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

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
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
</head>
<body class="run-tracker">
<header class="tracker-header">
    <a href="<?= e('ProcessFlow.php/' . rawurlencode($tenant) . '/0') ?>"><strong>APFA</strong> Personal workspace</a>
</header>
<main class="tracker-main">
    <h1>My Integrations</h1>
    <section class="tracker-card">
        <h2>Connected email senders</h2>
        <?php if ($mailboxes === []): ?><p>No senders added yet.</p><?php endif; ?>
        <ul><?php foreach ($mailboxes as $mailbox): ?>
            <li><strong><?= e($mailbox['label']) ?></strong> · <?= e($mailbox['sender']) ?></li>
        <?php endforeach; ?></ul>
    </section>
    <section class="tracker-card">
        <h2>Add an email sender</h2>
        <p>Use the provider’s outgoing SMTP server. The password is stored encrypted and used only on the server.</p>
        <?php if ($error !== ''): ?><p role="alert"><?= e($error) ?></p><?php endif; ?>
        <?php if ($store === null): ?><p role="status">Private mailbox storage is unavailable on this deployment.</p><?php else: ?>
        <form method="post" class="mailbox-form">
            <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
            <label>Connection name <input name="label" maxlength="80" required></label>
            <label>Outbound SMTP server <input name="host" maxlength="253" placeholder="smtp.example.com" required></label>
            <label>SMTP security
                <select name="port"><option value="465">TLS (465)</option><option value="587">STARTTLS (587)</option></select>
            </label>
            <label>Sender email <input name="sender" type="email" maxlength="254" required></label>
            <label>SMTP user ID <input name="username" maxlength="254" autocomplete="off" required></label>
            <label>SMTP password <input name="password" type="password" maxlength="1024" autocomplete="new-password" required></label>
            <button type="submit">Save sender</button>
        </form>
        <?php endif; ?>
    </section>
</main>
</body>
</html>
