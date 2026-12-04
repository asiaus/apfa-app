<?php
declare(strict_types=1);

return static function (string $csrf, ?string $error = null): void {
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
    <h1>Activate your APFA account</h1>
    <p>Enter the one-time code from your administrator and choose a password.</p>
    <?php if ($error !== null): ?>
        <p id="activation-error" class="studio-error" role="alert"><?= $escape($error) ?></p>
    <?php endif; ?>
    <form method="post"<?= $error === null ? '' : ' aria-describedby="activation-error"' ?>>
        <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
        <label for="activation-code">Activation code</label>
        <input id="activation-code" name="activation_code" required autocomplete="one-time-code" spellcheck="false" autocapitalize="none">
        <label for="activation-password">Password</label>
        <input id="activation-password" name="password" type="password" required autocomplete="new-password"
            aria-describedby="activation-password-policy">
        <p id="activation-password-policy" class="note">Use a password of 12 to 72 bytes. Some characters use more than one byte.</p>
        <label for="activation-password-confirmation">Confirm password</label>
        <input id="activation-password-confirmation" name="password_confirmation" type="password" required autocomplete="new-password">
        <button type="submit" class="primary">Activate account</button>
    </form>
    <?php
};
