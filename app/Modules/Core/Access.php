<?php

declare(strict_types=1);

namespace App\Modules\Core;

use Config\AuthGroups;

final class Access
{
    public static function require(object $user, string $permission): void
    {
        if (!$user->can($permission) || $user->isBanned() || !$user->isActivated()) {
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

    public static function allDepartments(object $user): bool
    {
        return $user->can(AuthGroups::ALL_DEPARTMENTS);
    }

    public static function department($db, object $user, int $department): void
    {
        if (self::allDepartments($user)) {
            return;
        }

        $isAssigned = $db->table('department_members')
            ->where(['user_id' => $user->id, 'department_id' => $department])
            ->countAllResults() > 0;
        if (!$isAssigned) {
            throw new Forbidden('Department access denied.');
        }
    }
}
