<?php
declare(strict_types=1);
?>
<section class="studio-process-browser" data-studio-panel-content="processes" aria-labelledby="studio-process-heading" data-workspace="<?= e($studioTenant) ?>" data-account="<?= e($studioAccount ?? '') ?>" hidden>
    <div class="studio-process-panel-heading">
        <h2 id="studio-process-heading" tabindex="-1">Your processes</h2>
        <?php if ($studioCanCreate): ?>
            <div class="studio-process-panel-actions">
                <?php if ($studioHasFolderTools): ?>
                <button type="button" data-studio-create>+ New Process</button>
                <?php if ($studioCanAddFolder): ?>
                <button type="button" class="studio-row-icon" data-studio-add-folder aria-label="Add folder" title="Add folder"><svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M2 5h6l2 2h8v10H2zM8 12h5m-2.5-2.5v5"/></svg></button>
                <?php endif; ?>
                <?php else: ?>
                <a href="<?= e($studioProcessBase . '0?navigation=new') ?>">+ New Process</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <label for="studio-process-search">Find a process</label>
        <input id="studio-process-search" type="search" autocomplete="off" aria-controls="studio-process-results">
        <p id="studio-process-status" role="status"></p>
    </div>
    <div id="studio-process-results" class="studio-rail-processes" role="group" aria-label="Process results">
        <?php
        $renderProcess = static function (array $process, string $path) use ($studioProcessBase, $studioSelectedProcess, $studioHasFolderTools, $studioCanCreate, $studioCanCopyCurrent): void {
            $versions = $process['versions'] ?? [];
            $statuses = array_intersect(['draft', 'published'], array_column($versions, 'status'));
            $url = $studioProcessBase . $process['id'];
            $canManage = $studioCanCreate && ($process['can_delete'] ?? false);
            $name = $process['name'];
            ?>
            <div class="studio-process-entry" data-process-row data-path="<?= e($path) ?>">
                <a href="<?= e($url) ?>" data-studio-process="<?= e($process['id']) ?>" aria-label="<?= e($name) ?>"<?= $studioSelectedProcess === $process['id'] ? ' aria-current="page"' : '' ?>>
                    <span><?= e($name) ?></span><small><?= e(implode(' · ', array_map(ucfirst(...), $statuses))) ?></small>
                    <small data-result-path hidden><?= e($path) ?></small>
                </a>
                <?php if ($studioCanCreate): ?>
                <div class="studio-row-tools">
                    <?php if ($studioCanCopyCurrent && $studioSelectedProcess === $process['id']): ?>
                        <button type="button" id="copy-process" class="studio-row-icon" title="Make a copy" aria-label="Make a copy">
                            <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M7 3H3v11h2m2-7h10v10H7z"/></svg>
                        </button>
                    <?php endif; ?>
                    <?php if ($canManage): ?>
                        <?php if ($studioHasFolderTools): ?>
                        <button type="button" class="studio-row-icon rename-library-process" title="Rename process" aria-label="<?= e('Rename ' . $name) ?>"
                            data-process-id="<?= e($process['id']) ?>" data-process-name="<?= e($name) ?>">
                        <?php else: ?>
                        <a class="studio-row-icon" href="<?= e($url . '?navigation=rename') ?>" title="Rename process" aria-label="<?= e('Rename ' . $name) ?>">
                        <?php endif; ?>
                            <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="m4 12 9-9 4 4-9 9-5 1 1-5Zm7-7 4 4"/></svg>
                        <?php if ($studioHasFolderTools): ?></button><?php else: ?></a><?php endif; ?>
                            <button type="button" class="studio-row-icon" popovertarget="studio-delete-<?= e($process['id']) ?>" title="Choose a version to delete" aria-label="<?= e('Delete a version of ' . $name) ?>">
                                <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M3 5h14M7 5V3h6v2m2 0-1 12H6L5 5m3 3v6m4-6v6"/></svg>
                            </button>
                            <div popover role="group" class="studio-panel studio-delete-list" id="studio-delete-<?= e($process['id']) ?>" aria-label="<?= e('Versions of ' . $name) ?>">
                            <strong><?= e($name) ?></strong>
                            <?php foreach ($versions as $version): ?>
                                <?php $label = ucfirst($version['status']) . ' v' . $version['version']; ?>
                                <?php if ($studioHasFolderTools): ?>
                                <button type="button" class="delete-library-process" data-process-id="<?= e($process['id']) ?>" data-process-name="<?= e($name) ?>"
                                    data-version="<?= e($version['version']) ?>" data-version-label="<?= e($label) ?>" data-last="<?= count($versions) === 1 ? '1' : '0' ?>">Delete <?= e($label) ?></button>
                                <?php else: ?>
                                <a href="<?= e($url . '?navigation=delete&manage_version=' . $version['version']) ?>">Delete <?= e($label) ?></a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                            </div>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <?php
        };
        $seen = [];
        $nested = [];
        $openFolder = static function (string $name, bool $open): void {
            ?>
            <details class="studio-file-folder" data-process-folder<?= $open ? ' open' : '' ?>>
            <summary>
                <svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true"><path d="M2 5h6l2 2h8v10H2z"/></svg>
                <span><?= e($name) ?></span>
            </summary><div class="studio-folder-children">
            <?php
        };
        $walk = static function (array $items, string $path = '') use (&$walk, &$seen, &$nested, $openFolder, $renderProcess, $studioActivePath): void {
            foreach ($items as $item) {
                if ($item['is_executable']) {
                    $seen[$item['id']] = $item;
                    if ($path !== '') {
                        $nested[$item['id']] = true;
                        $renderProcess($item, $path);
                    }
                    continue;
                }
                $folderPath = $path === '' ? $item['name'] : $path . ' / ' . $item['name'];
                $openFolder($item['name'], in_array($item['id'], $studioActivePath, true));
                $walk($item['children'], $folderPath);
                echo '</div></details>';
            }
        };
        $walk($studioProcessTree);
        $ungrouped = array_filter($studioProcesses, static fn (array $process): bool => !isset($nested[$process['id']]));
        if ($ungrouped !== []) {
            $openFolder('Ungrouped', in_array($studioSelectedProcess, array_column($ungrouped, 'id'), true));
            foreach ($ungrouped as $process) {
                $renderProcess($seen[$process['id']] ?? $process, 'Ungrouped');
            }
            echo '</div></details>';
        }
        if (!$studioProcesses) { echo '<p>No processes yet.</p>'; }
        ?>
    </div>
    <section class="studio-recent" aria-labelledby="studio-recent-heading">
        <div class="studio-recent-heading">
            <h3 id="studio-recent-heading">Recent</h3>
            <button type="button" class="studio-row-icon" popovertarget="studio-recent-popover" data-recent-more aria-label="Show more recent processes" title="Show more recent processes" hidden>
                <svg class="studio-icon" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><circle cx="4" cy="10" r="1.5"/><circle cx="10" cy="10" r="1.5"/><circle cx="16" cy="10" r="1.5"/></svg>
            </button>
        </div>
        <div data-studio-recent-list></div>
        <p data-studio-recent-empty>Recently opened processes will appear here.</p>
    </section>
</section>
<div popover role="group" id="studio-recent-popover" class="studio-panel" aria-labelledby="studio-recent-all-title">
    <div class="studio-recent-heading"><h2 id="studio-recent-all-title">Recent processes</h2>
        <button type="button" popovertarget="studio-recent-popover" popovertargetaction="hide" aria-label="Close recent processes" autofocus>×</button>
    </div>
    <div data-studio-recent-all></div>
</div>
