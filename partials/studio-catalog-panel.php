<?php
declare(strict_types=1);
?>
    <section class="studio-catalog" data-studio-panel-content="catalog" id="template-library" aria-labelledby="catalog-heading" data-section="<?= e($catalogSection) ?>" hidden>
    <div class="section-heading">
        <h2 id="catalog-heading" tabindex="-1">Template library</h2>
        <button type="button" id="close-template-library" aria-label="Close template library"><svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m5 5 10 10M15 5 5 15"/></svg></button>
    </div>
    <?php
    $templates = standardTemplates($standardSidebar);
    require __DIR__ . '/studio-template-tree.php';
    ?>
    <div data-standard-catalog>
    <label class="template-search" for="template-search">Find a template by name or folder</label>
    <input class="template-search" id="template-search" type="search" aria-controls="template-results" autocomplete="off">
    <p id="template-search-status" role="status"></p>
    <div id="template-results" role="region" aria-label="Template search results" tabindex="0"<?= !$templates ? ' hidden' : '' ?>>
    <?php $renderStudioTemplates($standardSidebar); ?>
    </div>
    <?php if (!$templates): ?><p>No standard templates available.</p><?php endif; ?>
    </div>
    <?php if ($testSidebar): ?>
    <details class="secondary-panel" id="test-workflows-library"<?= libraryPath($testSidebar, $process_id) || ($_GET['catalog'] ?? '') === '1' ? ' open' : '' ?>>
        <summary>Test workflows</summary>
        <?php foreach (standardTemplates($testSidebar) as $template): ?>
            <a class="standard-template" href="<?= e($workspaceUrl . $template['id'] . '?library=1#preview-heading') ?>"
                <?= $libraryPreview && $process_id === $template['id'] ? 'aria-current="page"' : '' ?>><?= e($template['name']) ?></a>
        <?php endforeach; ?>
        <details<?= $orgPreview && libraryPath($testSidebar, $process_id) ? ' open' : '' ?>>
        <summary>Browse by folder</summary>
        <?php renderLibrary($testSidebar, $workspaceUrl, false, $preview ? $activePath : [], $sourceTenant, $activeVersion, $organizations, 'tests'); ?>
        </details>
    </details>
    <?php endif; ?>
    <?php if ($organizationSidebar): ?>
    <details class="secondary-panel" id="organization-workflows-library"<?= $orgPreview && libraryPath($organizationSidebar, $process_id) ? ' open' : '' ?>>
        <summary>Other organizations</summary>
        <?php renderLibrary($organizationSidebar, $workspaceUrl, false, $orgPreview ? $activePath : [], $sourceTenant, $activeVersion, $organizations, 'organizations'); ?>
    </details>
    <?php endif; ?>
    </section>
