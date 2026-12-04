<?php
declare(strict_types=1);

return static function (string $csrf, array $workspaces, array $values = [], ?string $error = null): void {
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
    <section class="studio-panel" aria-labelledby="new-local-user-heading">
        <h2 id="new-local-user-heading">Create a local user</h2>
        <?php if ($error !== null): ?>
            <p class="studio-error" id="create-user-error" role="alert"><?= $escape($error) ?></p>
        <?php endif; ?>
        <?php if ($workspaces === []): ?>
            <p>Set up a workspace before adding a local user.</p>
        <?php else: ?>
        <form class="studio-fields" method="post"<?= $error === null ? '' : ' aria-describedby="create-user-error"' ?>>
            <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
            <input type="hidden" name="action" value="create_user">
            <label for="local-username">User name</label>
            <input id="local-username" name="username" value="<?= $escape($values['username'] ?? '') ?>"
                required maxlength="56" pattern="[A-Za-z0-9_.\-]+" autocomplete="off" spellcheck="false" autocapitalize="none"
                aria-describedby="local-username-guide">
            <p id="local-username-guide">Use letters, digits, dots, dashes, or underscores.</p>
            <label for="local-workspace">Workspace</label>
            <select id="local-workspace" name="tenant_id" required>
                <option value="">Select a workspace</option>
                <?php foreach ($workspaces as $id => $label): ?>
                    <option value="<?= $escape((string) $id) ?>"<?= (string) $id === ($values['tenant_id'] ?? null) ? ' selected' : '' ?>><?= $escape($label) ?></option>
                <?php endforeach; ?>
            </select>
            <label for="local-role">Workspace role</label>
            <select id="local-role" name="role" required>
                <option value="">Select a role</option>
                <option value="reader"<?= ($values['role'] ?? null) === 'reader' ? ' selected' : '' ?>>Reader</option>
                <option value="maintainer"<?= ($values['role'] ?? null) === 'maintainer' ? ' selected' : '' ?>>Maintainer</option>
            </select>
            <button type="submit" class="primary">Create user</button>
        </form>
        <?php endif; ?>
    </section>
    <?php
};
