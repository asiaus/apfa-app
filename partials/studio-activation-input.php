<?php
declare(strict_types=1);

/** Parse the activation fields before the entry page calls Security. */
return static function (array $post): array {
    if (array_diff(array_keys($post), ['csrf_token', 'activation_code', 'password', 'password_confirmation']) !== []) {
        throw new InvalidArgumentException('The form contains unrecognized fields.');
    }
    $code = $post['activation_code'] ?? null;
    $password = $post['password'] ?? null;
    $confirmation = $post['password_confirmation'] ?? null;

    if (!is_string($code) || trim($code) === '' || !is_string($password) || $password === ''
        || !is_string($confirmation) || $confirmation === '') {
        throw new InvalidArgumentException('Enter the activation code, password, and confirmation.');
    }
    if ($password !== $confirmation) {
        throw new InvalidArgumentException('The passwords do not match.');
    }

    return ['activation_code' => trim($code), 'password' => $password];
};
