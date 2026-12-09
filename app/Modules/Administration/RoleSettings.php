<?php

declare(strict_types=1);

namespace App\Modules\Administration;

use CodeIgniter\Settings\Handlers\BaseHandler;
use Config\AuthGroups;

/**
 * Supply database-backed roles to Shield's existing group and permission checks.
 */
final class RoleSettings extends BaseHandler
{
    private static ?array $settings = null;

    public function has(string $class, string $property, ?string $context = null): bool
    {
        return $class === AuthGroups::class && in_array($property, ['groups', 'matrix'], true);
    }

    public function get(string $class, string $property, ?string $context = null): array
    {
        if (self::$settings === null) {
            $groups = [];
            $matrix = [];
            foreach ((new RoleService(db_connect()))->catalog() as $code => $role) {
                $groups[$code] = [
                    'title' => $role['title'],
                    'description' => $role['description'],
                ];
                $matrix[$code] = $role['permissions'];
                if ($role['department_scope'] === 'all') {
                    $matrix[$code][] = AuthGroups::ALL_DEPARTMENTS;
                }
            }
            self::$settings = ['groups' => $groups, 'matrix' => $matrix];
        }

        return self::$settings[$property];
    }

    public static function clear(): void
    {
        self::$settings = null;
    }
}
