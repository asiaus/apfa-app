<?php
declare(strict_types=1);

use APFA\Api\Auth\CreatorSession;
use APFA\Api\Auth\StudioSession;
use APFA\Api\Auth\WorkflowPolicy;
use APFA\Api\Controllers\AdministrationController;
use APFA\Engine\Auth\AuthenticationException;
use APFA\Engine\Auth\AuthorizationException;
use APFA\Engine\ProcessConflictException;

ini_set('display_errors', '0');
require dirname(__DIR__) . '/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    header('Allow: GET, POST', true, 405);
    exit;
}

$requestFor = require __DIR__ . '/partials/studio-local-account-request.php';
$request = $requestFor('/administration.php', $method);
$script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/apfa-app/administration.php');
$returnWorkspace = $_GET['workspace'] ?? null;
$returnWorkspace = is_string($returnWorkspace) && preg_match('/^[A-Za-z0-9_.:-]{1,64}$/D', $returnWorkspace) === 1
    && $returnWorkspace !== '__library__' ? $returnWorkspace : null;
$self = $script . ($returnWorkspace === null ? '' : '?workspace=' . rawurlencode($returnWorkspace));
$workspaceHome = 'ProcessFlow.php';
$csrf = null;
$allowed = false;
$error = null;
$values = [];
$action = null;
$users = [];
$workspaces = [];
$invitation = null;

try {
    $principal = CreatorSession::authenticateRequest($request);
    $csrf = StudioSession::csrfToken($principal);
    $controller = new AdministrationController();
    if ($csrf === null || !$controller->canManageUsers($principal)) {
        throw new AuthorizationException('Administration access denied');
    }
    if ($returnWorkspace !== null && WorkflowPolicy::allows($principal, $returnWorkspace, 'read')) {
        $workspaceHome .= '/' . rawurlencode($returnWorkspace) . '/0';
    }
    $read = $method === 'GET' ? $request : $requestFor('/administration.php', 'GET');
    $users = $controller->listUsers($read);
    $workspaces = $controller->listWorkspaces($read);
    $allowed = true;

    if ($method === 'POST') {
        $action = $_POST['action'] ?? null;
        $fields = match ($action) {
            'create_user' => ['username', 'tenant_id', 'role'],
            'set_workspace_role' => ['principal_id', 'tenant_id', 'role'],
            'suspend_membership' => ['principal_id', 'tenant_id'],
            default => throw new InvalidArgumentException('Choose a valid administration action.'),
        };
        if (array_diff(array_keys($_POST), ['action', 'csrf_token', ...$fields]) !== []) {
            throw new InvalidArgumentException('The form contains unrecognized fields.');
        }
        foreach ($fields as $field) {
            $value = $_POST[$field] ?? null;
            if (!is_string($value) || $value === '') {
                throw new InvalidArgumentException('Complete all fields before submitting the form.');
            }
            $values[$field] = $value;
        }
        if ($action === 'create_user') {
            $invitation = $controller->createUser($request, $values['username'], $values['tenant_id'], $values['role']);
        } else {
            if ($action === 'set_workspace_role') {
                $controller->setWorkspaceRole($request, $values['principal_id'], $values['tenant_id'], $values['role']);
            } else {
                $controller->suspendMembership($request, $values['principal_id'], $values['tenant_id']);
            }
            header('Location: ' . $self, true, 303);
            exit;
        }
    }
} catch (AuthenticationException) {
    header('Location: login.php?next=' . rawurlencode($self), true, 303);
    exit;
} catch (AuthorizationException) {
    $allowed = false;
    http_response_code(403);
    $error = 'You do not have access to this administration request.';
} catch (ProcessConflictException) {
    http_response_code(409);
    $error = match ($action) {
        'create_user' => 'This user could not be created. Check whether that user name is already in use.',
        default => 'This membership could not be changed. Check its current state and workspace ownership.',
    };
} catch (InvalidArgumentException | DomainException) {
    http_response_code(422);
    $error = 'Check the user, workspace, and role, then try again.';
} catch (Throwable $exception) {
    error_log('APFA Studio administration unavailable (' . get_class($exception) . ')');
    $allowed = false;
    http_response_code(503);
    $error = 'Administration is temporarily unavailable. Please try again later.';
}

header('Cache-Control: no-store');
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Administration · APFA</title>
    <link rel="stylesheet" href="css/apfa.css">
    <link rel="stylesheet" href="css/container-12-variables.css">
    <link rel="stylesheet" href="css/container-14-studio.css">
</head>
<body class="studio">
<a class="studio-skip" href="#main">Skip to main content</a>
<header class="studio-bar">
    <a href="<?= $escape($workspaceHome) ?>">Back to Studio</a>
    <?php if ($allowed): ?>
        <form method="post" action="login.php">
            <input type="hidden" name="action" value="logout">
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
            <button type="submit">Sign out</button>
        </form>
    <?php endif; ?>
</header>
<main id="main" class="studio-administration" tabindex="-1">
    <h1>Administration</h1>
    <?php if ($error !== null && (!$allowed || $action !== 'create_user')): ?>
        <p class="studio-error" role="alert"><?= $escape($error) ?></p>
    <?php endif; ?>
    <?php if ($allowed && $invitation !== null): ?>
        <?php
        $renderReceipt = require __DIR__ . '/partials/studio-activation-receipt.php';
        $renderReceipt($values['username'], $invitation['activation_code'], $invitation['expires_at']);
        ?>
        <p><a href="<?= $escape($self) ?>">Back to local users</a></p>
    <?php elseif ($allowed): ?>
        <div class="studio-split">
            <?php
            $renderCreateUser = require __DIR__ . '/partials/studio-administration-form.php';
            $renderUsers = require __DIR__ . '/partials/studio-administration-users.php';
            $renderCreateUser($csrf, $workspaces, $action === 'create_user' ? $values : [], $action === 'create_user' ? $error : null);
            $renderUsers($csrf, $users, $workspaces);
            ?>
        </div>
    <?php endif; ?>
</main>
</body>
</html>
