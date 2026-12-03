<?php
declare(strict_types=1);

function sidebarLibrary(array $items, string $section, ?string $tenant, bool $testFolder = false): array
{
    $examples = ['parcel-quote-demo', 'quote-review-demo', 'quote-email-approval-demo', 'connector-routing-demo',
        'cpanel-email-approval', 'cpanel-email-approval-policy'];
    $visible = [];
    foreach ($items as $item) {
        if (!$item['is_executable']) {
            $insideTests = $testFolder || ($item['process_level'] === 1 && !$item['is_public_pool']
                && $item['name'] === 'Test workflows');
            $item['children'] = sidebarLibrary($item['children'], $section, $tenant, $insideTests);
            if ($item['children'] !== []) {
                $visible[] = $item;
            }
            continue;
        }
        $isExample = in_array($item['code'], $examples, true);
        $item['versions'] = match ($section) {
            'tests' => $testFolder ? $item['versions'] : [],
            'organizations' => $testFolder ? [] : array_values(array_filter($item['versions'],
                static fn (array $version): bool => $version['tenant_id'] !== $tenant)),
            default => [],
        };
        $item['is_public_pool'] = $item['can_clone'] && match ($section) {
            'tests' => $isExample,
            'organizations' => false,
            default => !$isExample,
        };
        if ($item['is_public_pool'] || $item['versions'] !== []) {
            $visible[] = $item;
        }
    }
    return $visible;
}
