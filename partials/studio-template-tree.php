<?php
declare(strict_types=1);

$renderStudioTemplates = static function (array $items, string $path = '') use (&$renderStudioTemplates, $activePath, $workspaceUrl, $libraryPreview, $process_id, $canEditWorkspace): void {
    foreach ($items as $item) {
        if (!$item['is_executable']) {
            if (!standardTemplates($item['children'])) { continue; }
            $folderPath = $path === '' ? $item['name'] : $path . ' / ' . $item['name'];
            ?>
            <details class="studio-file-folder" data-template-folder<?= $libraryPreview && in_array($item['id'], $activePath, true) ? ' open' : '' ?>>
                <summary><svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M2 5h6l2 2h8v10H2z"/></svg><span><?= e($item['name']) ?></span></summary>
                <div class="studio-folder-children"><?php $renderStudioTemplates($item['children'], $folderPath); ?></div>
            </details>
            <?php
            continue;
        }
        if (!$item['is_public_pool'] || !$item['can_clone']) { continue; }
        ?>
        <div class="studio-template-entry" data-catalog-template data-folder="<?= e($path) ?>">
            <div>
                <a class="standard-template" href="<?= e($workspaceUrl . $item['id'] . '?library=1#preview-heading') ?>"<?= $libraryPreview && $process_id === $item['id'] ? ' aria-current="page"' : '' ?>><?= e($item['name']) ?></a>
                <?php if ($path !== ''): ?><small class="template-folder"><?= e($path) ?></small><?php endif; ?>
            </div>
            <?php if ($canEditWorkspace): ?>
                <button type="button" class="studio-row-icon" data-catalog-clone="<?= e($item['id']) ?>" data-template-name="<?= e($item['name']) ?>" aria-label="<?= e('Clone ' . $item['name']) ?>" title="Clone template">
                    <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M7 3H3v11h2m2-7h10v10H7z"/></svg>
                </button>
            <?php endif; ?>
        </div>
        <?php
    }
};
