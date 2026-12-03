<?php
declare(strict_types=1);

use APFA\Engine\ProcessRepository;

function renderLibrary(array $items, string $base, bool $workspace, array $activePath, ?string $source,
                       ?int $activeVersion, array $organizations, string $section = 'reference', bool $management = true): void
{
    foreach ($items as $item) {
        $url = $base . $item['id'];
        $open = in_array($item['id'], $activePath, true);
        $selected = $open && $item['is_executable'];
        $manage = $workspace && $management && $item['can_delete'];
        $key = ($workspace ? 'workspace' : $section) . ':' . $item['id'];
        $icon = $item['is_executable'] ? 'M5 2h7l4 4v12H5zM12 2v5h4M8 11h5m-5 3h5' : 'M2 5h6l2 2h8v10H2z';
        echo '<details class="studio-file-folder" data-library-key="' . e($key) . '"' . ($open ? ' open' : '') . '><summary'
            . ($selected ? ' class="library-selected-process"' : '') . '>'
            . '<svg class="studio-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">'
            . '<path d="' . e($icon) . '"/></svg><span>' . e($item['name']) . '</span>';
        if ($manage) {
            echo ' <button type="button" class="rename-library-process library-action" data-process-id="' . e($item['id'])
                . '" data-process-name="' . e($item['name']) . '" aria-label="' . e('Rename ' . $item['name'])
                . '" title="Rename process"><svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">'
                . '<path d="m4 12 9-9 4 4-9 9-5 1 1-5Zm7-7 4 4"/></svg></button>';
        }
        if (!$workspace && !$item['is_executable']) {
            if ($section === 'reference') {
                echo $item['is_public_pool'] ? ' <small>Standard</small>' : ' <small>Org</small>';
            }
        }
        echo '</summary><div class="studio-folder-children">';
        if ($item['is_executable']) {
            if (!$workspace && $item['is_public_pool']) {
                if ($item['can_clone']) {
                    echo '<a href="' . e($url . '?library=1') . '"' . ($selected && $source === ProcessRepository::LIBRARY_TENANT
                        ? ' aria-current="page"' : '') . '>Preview'
                        . ($section === 'reference' ? ' <small>Standard</small>' : '') . '</a>';
                } else {
                    echo '<small>Standard</small>';
                }
            }
            foreach ($item['versions'] as $version) {
                $query = $workspace ? [] : ['source' => $version['tenant_id']];
                if ($version['status'] === 'published') {
                    $query['version'] = $version['version'];
                }
                $label = $version['status'] === 'draft' ? 'Draft (v' . $version['version'] . ')'
                    : 'v' . $version['version'] . ' (' . ucfirst($version['status']) . ')';
                $current = $selected && $source === $version['tenant_id'] && $activeVersion === $version['version'];
                echo '<div class="library-version">';
                if ($version['status'] === 'archived') {
                    echo '<span>' . e($label) . '</span>';
                } else {
                    echo '<a href="' . e($url . ($query ? '?' . http_build_query($query) : '')) . '"'
                        . ($current ? ' aria-current="page"' : '') . '>' . e($label)
                        . ($workspace ? '' : ' <small>Org · ' . e($organizations[$version['tenant_id']] ?? $version['tenant_id']) . '</small>') . '</a>';
                }
                if ($manage) {
                    echo '<button type="button" class="delete-library-process library-action" data-process-id="' . e($item['id'])
                        . '" data-process-name="' . e($item['name']) . '" data-version="' . e($version['version'])
                        . '" data-version-label="' . e($label) . '" data-last="' . (count($item['versions']) === 1 ? '1' : '0')
                        . '" aria-label="' . e('Delete ' . $label . ' of ' . $item['name']) . '" title="Delete version">'
                        . '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true">'
                        . '<path d="M3 5h14M7 5V3h6v2m2 0-1 12H6L5 5m3 3v6m4-6v6"/></svg></button>';
                }
                echo '</div>';
            }
        }
        renderLibrary($item['children'], $base, $workspace, $activePath, $source, $activeVersion, $organizations, $section, $management);
        echo '</div></details>';
    }
}

function libraryPath(array $items, ?int $id): array
{
    foreach ($items as $item) {
        if ($item['id'] === $id) {
            return [$item];
        }
        $path = libraryPath($item['children'], $id);
        if ($path !== []) {
            return [$item, ...$path];
        }
    }
    return [];
}

function standardTemplates(array $items, array $folders = []): array
{
    $templates = [];
    foreach ($items as $item) {
        if ($item['is_executable'] && $item['is_public_pool'] && $item['can_clone']) {
            $templates[] = $item + ['folder_path' => implode(' / ', $folders)];
        }
        array_push($templates, ...standardTemplates($item['children'],
            $item['is_executable'] ? $folders : [...$folders, $item['name']]));
    }
    return $templates;
}
