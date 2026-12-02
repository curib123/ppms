<?php
declare(strict_types=1);
namespace App\Modules\Core;

final class Access
{
    public static function require(object $user,string $permission): void
    {
        if (!$user->can($permission) || $user->isBanned() || !$user->isActivated()) throw new Forbidden('Permission denied.');
    }
    public static function allDepartments(object $user): bool
    {
        return $user->inGroup('admin','qa','supervisor','junior_supervisor','senior_supervisor','auditor','warehouse','document_controller','plant_manager');
    }
    public static function department($db,object $user,int $department): void
    {
        if (!self::allDepartments($user) && !$db->table('department_members')->where(['user_id'=>$user->id,'department_id'=>$department])->countAllResults()) throw new Forbidden('Department access denied.');
    }
}
