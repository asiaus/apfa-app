<?php
declare(strict_types=1);

return static function (string $username, string $code, string $expiresAt): void {
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
    <section class="studio-panel studio-fields" aria-labelledby="issued-activation-heading">
        <h2 id="issued-activation-heading">Activation code for <?= $escape($username) ?></h2>
        <p>Give the user this code privately. It can be used once and is shown only here.</p>
        <label for="issued-activation-code">One-time code</label>
        <input id="issued-activation-code" type="text" value="<?= $escape($code) ?>" readonly autocomplete="off" spellcheck="false">
        <p>Expires <time datetime="<?= $escape($expiresAt) ?>"><?= $escape($expiresAt) ?></time>.</p>
        <p>Send the user to the <a href="activate.php">account activation page</a>.</p>
    </section>
    <?php
};
