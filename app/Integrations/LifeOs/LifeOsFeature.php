<?php

namespace App\Integrations\LifeOs;

use App\Models\User;

/**
 * Single gate for the LifeOS integration: the global flag (off by default), the pilot user
 * allowlist and the exact-host allowlist. E1 only defines the gate; nothing calls LifeOS yet.
 */
final class LifeOsFeature
{
    public static function enabled(): bool
    {
        return config('lifeos.enabled') === true;
    }

    /** Enabled AND the user is on the allowlist. An empty allowlist admits nobody. */
    public static function enabledFor(User|int|null $user): bool
    {
        if (! self::enabled() || $user === null) {
            return false;
        }

        $id = $user instanceof User ? (int) $user->getKey() : $user;

        return $id > 0 && in_array($id, (array) config('lifeos.allowed_user_ids', []), true);
    }

    /** Exact, case-insensitive host match. No wildcards, no subdomains, no ports, no trailing dot. */
    public static function allowsHost(?string $host): bool
    {
        if ($host === null || $host === '' || $host !== trim($host) || str_ends_with($host, '.')) {
            return false;
        }

        return in_array(strtolower($host), (array) config('lifeos.allowed_hosts', []), true);
    }
}
