<?php
declare(strict_types=1);

// Creator login for standalone installs. Enabled by APFA_CREATOR_PASSWORD_HASH in .env
// (bin/create-creator-password.php prints the line). Host applications that sign users in
// themselves leave it unset and register their own provider through APFA_HOST_BOOTSTRAP.

ini_set('display_errors', '0');
ini_set('log_errors', '1');

require_once dirname(__DIR__) . '/bootstrap.php';

use APFA\Api\Auth\CreatorSession;
use APFA\Engine\Auth\AuthorizationException;
use APFA\Engine\ProcessConflictException;

header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

function login_e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Where to go after login: a same-origin absolute path only (no scheme, no //host), else the creator. */
function login_next(mixed $next): string
{
    $default = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/apfa-app/login.php'))), '/') . '/ProcessFlow.php';
    if (!is_string($next) || strlen($next) > 512
        || preg_match('#^/(?![/\\\\])[A-Za-z0-9._~!$&\'()*+,;=:@%/-]*(\?[A-Za-z0-9._~!$&\'()*+,;=:@%/?-]*)?$#', $next) !== 1) {
        return $default;
    }
    return $next;
}

function login_redirect(string $location): never
{
    header('Location: ' . $location, true, 303);
    exit;
}

$enabled = false;
$show_setup = false;
$directory_state = null;
$error = null;
$status = 200;
$next = login_next($_POST['next'] ?? $_GET['next'] ?? null);

try {
    $directory_state = CreatorSession::directoryState();
    $enabled = $directory_state !== 'legacy' || CreatorSession::isEnabled();
    if (!$enabled) {
        $status = 503;
    } else {
        CreatorSession::start();
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        if ($method === 'POST') {
            $csrf = login_field('csrf_token');
            $csrf_ok = CreatorSession::checkCsrf($csrf);
            $action = login_field('action') ?: 'login';
            if (!$csrf_ok) {
                $status = 400;
                $error = 'Your form expired. Please try again.';
            } elseif ($action === 'logout') {
                CreatorSession::logout();
                login_redirect(login_next(null) === $next ? 'login.php' : 'login.php?next=' . rawurlencode($next));
            } elseif ($action === 'complete_setup') {
                try {
                    CreatorSession::completeSetup(login_field('tenant_id'), login_field('mode'), $csrf);
                    login_redirect($next);
                } catch (ProcessConflictException $failure) {
                    $directory_state = CreatorSession::directoryState();
                    $status = 409;
                    $error = $failure->getMessage();
                } catch (AuthorizationException $failure) {
                    $status = 403;
                    $error = $failure->getMessage();
                } catch (InvalidArgumentException $failure) {
                    $status = 422;
                    $error = $failure->getMessage();
                }
            } elseif ($action === 'login') {
                $user = login_field('user');
                $password = login_field('password');
                if ($directory_state === 'setup') {
                    if (CreatorSession::verifySetupCredentials($user, $password)) {
                        login_redirect('login.php?next=' . rawurlencode($next));
                    }
                } elseif (CreatorSession::login($user, $password)) {
                    login_redirect($next);
                }
                usleep(random_int(800000, 1200000));
                $status = 401;
                $error = 'Wrong user name or password.';
            } else {
                $status = 422;
                $error = 'Invalid sign-in action.';
            }
        } elseif (in_array($method, ['GET', 'HEAD'], true)) {
            if (CreatorSession::isAuthenticated() && isset($_GET['next'])) {
                login_redirect($next);
            }
        } else {
            header('Allow: GET, HEAD, POST');
            $status = 405;
            $error = 'Method not allowed.';
        }
        $csrf_token = CreatorSession::csrfToken();
        $logged_in_as = CreatorSession::isAuthenticated() ? CreatorSession::user() : null;
        $show_setup = $directory_state === 'setup' && CreatorSession::hasSetupSession();
        CreatorSession::close();
    }
} catch (Throwable $failure) {
    CreatorSession::close();
    error_log('APFA local sign-in failed: ' . get_class($failure));
    $enabled = false;
    $status = 503;
    $error = 'Local sign-in is temporarily unavailable.';
}

function login_field(string $name): string
{
    return is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
}

http_response_code($status);
header('Content-Type: text/html; charset=utf-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>APFA creator: sign in</title>
<style>
<?php foreach (['apfa.css', 'container-14-studio.css'] as $style) { include __DIR__ . '/css/' . $style; } ?>
</style>
</head>
<body class="studio studio-login">
<a class="studio-skip" href="#main">Skip to main content</a>
<main id="main" class="studio-panel" tabindex="-1">
<?php if (!$show_setup): ?><h1>APFA process creator</h1><?php endif; ?>
<?php if (!$enabled): ?>
    <p class="studio-error" role="status"><?= login_e($error ?? 'The creator login is not configured.') ?></p>
    <?php if ($error === null): ?><p class="note">Set <code>APFA_CREATOR_PASSWORD_HASH</code> in <code>.env</code>
    (run <code>php bin/create-creator-password.php</code>), or open the creator from the host application that signs you in.</p>
    <?php endif; ?>
<?php elseif ($show_setup): ?>
    <h1>Set up your workspace</h1>
    <p>Choose the first workspace for this installation.</p>
    <?php if ($error !== null): ?><p class="studio-error" role="alert"><?= login_e($error) ?></p><?php endif; ?>
    <form method="post">
        <input type="hidden" name="action" value="complete_setup">
        <input type="hidden" name="csrf_token" value="<?= login_e($csrf_token) ?>">
        <input type="hidden" name="next" value="<?= login_e($next) ?>">
        <label for="setup-workspace">Workspace tenant ID</label>
        <input id="setup-workspace" name="tenant_id" value="<?= login_e(login_field('tenant_id')) ?>"
            maxlength="64" required autocapitalize="none" spellcheck="false">
        <label for="setup-mode">Workspace mode</label>
        <select id="setup-mode" name="mode">
            <option value="personal">Personal</option>
            <option value="managed"<?= login_field('mode') === 'managed' ? ' selected' : '' ?>>Managed</option>
        </select>
        <button type="submit" class="primary">Complete setup</button>
    </form>
<?php elseif ($logged_in_as !== null): ?>
    <p>Signed in as <strong><?= login_e($logged_in_as) ?></strong>.</p>
    <p><a class="studio-button primary" href="<?= login_e($next) ?>">Open the creator</a></p>
    <form method="post">
        <input type="hidden" name="csrf_token" value="<?= login_e($csrf_token) ?>">
        <input type="hidden" name="action" value="logout">
        <button type="submit">Sign out</button>
    </form>
<?php else: ?>
    <?php if ($directory_state === 'setup'): ?><p>Sign in as the configured administrator to set up this installation.</p><?php endif; ?>
    <?php if ($error !== null): ?><p id="sign-in-error" class="studio-error" role="alert"><?= login_e($error) ?></p><?php endif; ?>
    <form method="post" autocomplete="on">
        <input type="hidden" name="csrf_token" value="<?= login_e($csrf_token) ?>">
        <input type="hidden" name="next" value="<?= login_e($next) ?>">
        <label for="user">User name</label>
        <input type="text" id="user" name="user" required autocomplete="username" value="<?= login_e($user ?? '') ?>">
        <label for="password">Password</label>
        <input type="password" id="password" name="password" required autocomplete="current-password" autofocus<?= $error === null ? '' : ' aria-describedby="sign-in-error"' ?>>
        <button type="submit" class="primary">Sign in</button>
    </form>
    <?php if ($directory_state === 'managed'): ?><p><a href="activate.php">Activate or recover an account</a></p><?php endif; ?>
<?php endif; ?>
</main>
</body>
</html>
