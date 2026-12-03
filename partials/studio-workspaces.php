<?php
declare(strict_types=1);

function studioWorkspaceOptions(array $ids, ?array $labels, ?string $tenant, bool $unrestricted, callable $canRead): array
{
    $configured = json_decode((string) apfa_env('APFA_TENANT_LABELS', ''), true);
    $names = array_replace(is_array($configured) ? $configured : [], $labels ?? []);
    if ($unrestricted) { $ids = [...$ids, ...array_keys($names), apfa_env('APFA_DEFAULT_TENANT_ID')]; }
    $options = [];
    foreach ([...$ids, $tenant] as $id) {
        if ((!is_string($id) && !is_int($id)) || $id === '__library__'
            || !preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/', (string) $id) || !$canRead((string) $id)) { continue; }
        $name = $names[$id] ?? null;
        $options[$id] = is_string($name) && trim($name) !== '' ? trim($name) : 'Organization ' . $id;
    }
    asort($options, SORT_NATURAL | SORT_FLAG_CASE);
    return $options;
}
