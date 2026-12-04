<?php
declare(strict_types=1);

use APFA\Engine\Auth\AuthRequest;

return static function (string $path, string $method): AuthRequest {
    $server = $_SERVER;
    $server['REQUEST_METHOD'] = $method;
    $token = $_POST['csrf_token'] ?? null;
    $server['HTTP_X_CSRF_TOKEN'] = $method === 'POST' && is_string($token) ? $token : '';
    return AuthRequest::fromGlobals($server, $_COOKIE, $path);
};
