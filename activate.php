<?php
declare(strict_types=1);

use APFA\Api\Auth\CreatorSession;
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
$request = $requestFor('/activate.php', $method);
CreatorSession::start();
$csrf = CreatorSession::csrfToken();
$validCsrf = $method === 'GET' || CreatorSession::checkCsrf($request->header(CreatorSession::CSRF_HEADER));
CreatorSession::close();

$error = null;
if (!$validCsrf) {
    http_response_code(403);
    $error = 'This form expired. Re-enter your activation code and password.';
} elseif ($method === 'POST') {
    $parse = require __DIR__ . '/partials/studio-activation-input.php';
    try {
        $activation = $parse($_POST);
    } catch (InvalidArgumentException $exception) {
        http_response_code(422);
        $error = $exception->getMessage();
    }
    if ($error === null) {
        try {
            (new AdministrationController())->activateUser($request, $activation['activation_code'], $activation['password']);
            header('Location: login.php', true, 303);
            exit;
        } catch (AuthorizationException) {
            http_response_code(403);
            $error = 'Activation is unavailable. Try again later or ask your administrator.';
        } catch (AuthenticationException | InvalidArgumentException | DomainException) {
            http_response_code(422);
            $error = 'The account could not be activated. Check your activation code and password, or ask your administrator.';
        } catch (ProcessConflictException) {
            http_response_code(409);
            $error = 'The account could not be activated. Try again later or ask your administrator.';
        } catch (Throwable $exception) {
            error_log('APFA Studio activation unavailable (' . get_class($exception) . ')');
            http_response_code(503);
            $error = 'Activation is temporarily unavailable. Please try again later.';
        }
    }
}
header('Cache-Control: no-store');
$renderActivation = require __DIR__ . '/partials/studio-activation-form.php';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Activate your APFA account</title>
    <link rel="stylesheet" href="css/apfa.css">
    <link rel="stylesheet" href="css/container-14-studio.css">
</head>
<body class="studio studio-login">
<main id="main" class="studio-panel">
    <?php $renderActivation($csrf, $error); ?>
    <p><a href="login.php">Back to sign in</a></p>
</main>
</body>
</html>
