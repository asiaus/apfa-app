<?php
declare(strict_types=1);

return static function (string $csrf, array $users, array $workspaces): void {
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
    <section class="studio-panel" aria-labelledby="local-users-heading">
        <h2 id="local-users-heading">Local users</h2>
        <?php if ($users === []): ?>
            <p>No local users to display.</p>
        <?php endif; ?>
        <?php foreach ($users as $index => $user): ?>
            <details>
                <summary>
                    <?= $escape($user['username']) ?> · <?= $escape(match ($user['status']) {
                        'pending' => 'Awaiting activation',
                        'active' => 'Active',
                        'disabled' => 'Disabled',
                    }) ?>
                </summary>
                <?php if ($user['system_admin']): ?><p>System Administrator</p><?php endif; ?>
                <?php if ($user['standard_catalog_admin']): ?><p>Standard Catalog Administrator</p><?php endif; ?>
                <?php if ($user['memberships'] === []): ?>
                    <p>No workspace memberships.</p>
                <?php else: ?>
                    <ul>
                        <?php foreach ($user['memberships'] as $membership): ?>
                            <?php $workspaceLabel = $workspaces[$membership['tenant_id']] ?? $membership['tenant_id']; ?>
                            <li>
                                <strong><?= $escape($workspaceLabel) ?></strong>
                                · <?= $escape(ucfirst($membership['role'])) ?> · <?= $escape(ucfirst($membership['status'])) ?>
                                <?php if ($membership['status'] === 'active'): ?>
                                    <details>
                                        <summary>Suspend access to <?= $escape($workspaceLabel) ?></summary>
                                        <p>This suspends <?= $escape($user['username']) ?>’s membership in this workspace.</p>
                                        <form method="post">
                                            <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                                            <input type="hidden" name="action" value="suspend_membership">
                                            <input type="hidden" name="principal_id" value="<?= $escape($user['principal_id']) ?>">
                                            <input type="hidden" name="tenant_id" value="<?= $escape($membership['tenant_id']) ?>">
                                            <button type="submit">Suspend membership</button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
                <?php if ($workspaces !== []): ?>
                <details>
                    <summary>Set workspace role</summary>
                    <form method="post" class="studio-fields">
                        <input type="hidden" name="csrf_token" value="<?= $escape($csrf) ?>">
                        <input type="hidden" name="action" value="set_workspace_role">
                        <input type="hidden" name="principal_id" value="<?= $escape($user['principal_id']) ?>">
                        <label for="grant-workspace-<?= $index ?>">Workspace</label>
                        <select id="grant-workspace-<?= $index ?>" name="tenant_id" required>
                            <option value="">Select a workspace</option>
                            <?php foreach ($workspaces as $id => $label): ?>
                                <option value="<?= $escape((string) $id) ?>"><?= $escape($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <label for="grant-role-<?= $index ?>">Workspace role</label>
                        <select id="grant-role-<?= $index ?>" name="role" required>
                            <option value="">Select a role</option>
                            <option value="reader">Reader</option>
                            <option value="maintainer">Maintainer</option>
                        </select>
                        <button type="submit">Save workspace role</button>
                    </form>
                </details>
                <?php endif; ?>
            </details>
        <?php endforeach; ?>
    </section>
    <?php
};
