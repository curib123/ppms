<?php

declare(strict_types=1);

namespace App\Modules\Core;

use CodeIgniter\Shield\Authorization\PermissionMatcher;
use CodeIgniter\Shield\Entities\User;
use Config\AuthGroups;

final class Access
{
    public static function require(object $user, string $permission): void
    {
        $departmentScoped = !in_array($permission, AuthGroups::PLANT_WIDE_PERMISSIONS, true);
        if (!self::allowsInScope($user, $departmentScoped, $permission)) {
            throw new Forbidden('Permission denied.');
        }
    }

    public static function administrator(?object $user): void
    {
        if ($user === null || !$user->inGroup(AuthGroups::ADMIN_ROLE)) {
            throw new Forbidden('Administrator access required.');
        }
        self::require($user, 'ppm.manage');
    }

    public static function allDepartments(object $user, string $permission = 'ppm.read'): bool
    {
        // A direct scope grant applies to the account. A role's scope applies
        // only to the permissions granted by that role.
        if ($user instanceof User && $user->hasPermission(AuthGroups::ALL_DEPARTMENTS)) {
            return $user->can($permission);
        }
        foreach (setting('AuthGroups.matrix') as $role => $grants) {
            if (in_array(AuthGroups::ALL_DEPARTMENTS, $grants, true)
                && PermissionMatcher::matches($permission, $grants) && $user->inGroup($role)) {
                return true;
            }
        }
        return false;
    }

    public static function assignedDepartment($db, object $user, int $department): bool
    {
        return $db->table('department_members')->where(['user_id' => $user->id, 'department_id' => $department])
            ->countAllResults() > 0;
    }

    public static function allowsInScope(object $user, bool $assigned, string ...$permissions): bool
    {
        if (($user instanceof User && !$user->active) || $user->isBanned() || !$user->isActivated()) {
            return false;
        }
        foreach ($permissions as $permission) {
            if (!$user->can($permission) || (!$assigned && !self::allDepartments($user, $permission))) {
                return false;
            }
        }
        return true;
    }

    public static function department($db, object $user, int $department, string ...$permissions): void
    {
        $permissions = $permissions ?: ['ppm.read'];
        if (!self::allowsInScope($user, false, ...$permissions)
            && !self::allowsInScope($user, self::assignedDepartment($db, $user, $department), ...$permissions)) {
            throw new Forbidden('Department access denied.');
        }
    }
}
