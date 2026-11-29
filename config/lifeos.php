<?php

/*
|--------------------------------------------------------------------------
| EMC × LifeOS integration (phase E1: database foundation only)
|--------------------------------------------------------------------------
|
| OFF by default. Even when enabled, only users listed in `allowed_user_ids`
| are eligible (empty list = nobody). Nothing in E1 sends any request: these
| values only gate code that later phases add.
|
*/

$csv = fn (string $value): array => array_values(array_filter(array_map(
    fn ($item) => strtolower(trim((string) $item)),
    explode(',', $value)
), fn ($item) => $item !== ''));

return [

    'enabled' => filter_var(env('LIFEOS_INTEGRATION_ENABLED', false), FILTER_VALIDATE_BOOL),

    // EMC user ids allowed to connect while the integration is in pilot. Empty = nobody.
    'allowed_user_ids' => array_values(array_unique(array_map('intval', array_filter(
        $csv((string) env('LIFEOS_ALLOWED_USER_IDS', '')),
        fn ($id) => ctype_digit($id) && (int) $id > 0
    )))),

    // Exact LifeOS hosts a connection may target (no wildcards, no subdomains). Empty = none.
    'allowed_hosts' => $csv((string) env('LIFEOS_ALLOWED_HOSTS', 'life.softbuild.nl')),

];
