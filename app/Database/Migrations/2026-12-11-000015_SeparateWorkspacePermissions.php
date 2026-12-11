<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Modules\Administration\RoleSettings;
use App\Modules\Core\Transaction;
use CodeIgniter\Database\Migration;
use CodeIgniter\Shield\Authorization\PermissionMatcher;
use Config\AuthGroups;

final class SeparateWorkspacePermissions extends Migration
{
    private const WORKSPACE_ROLES = [
        'qa', 'supervisor', 'junior_supervisor', 'senior_supervisor', 'warehouse',
        'auditor', 'document_controller', 'plant_manager', 'team_leader',
    ];

    public function up(): void
    {
        $this->updateRoles(true);
    }

    public function down(): void
    {
        $this->updateRoles(false);
    }

    private function updateRoles(bool $grant): void
    {
        $workspacePermissions = [AuthGroups::TRACEABILITY, AuthGroups::REPORTS, AuthGroups::SYNCHRONIZATION];
        Transaction::run($this->db, function () use ($grant, $workspacePermissions): void {
            Transaction::graphLock($this->db);
            $roles = $this->db->table('access_roles')->whereIn('code', self::WORKSPACE_ROLES)->get()->getResultArray();
            foreach ($roles as $role) {
                $before = json_decode($role['permissions'], true, 512, JSON_THROW_ON_ERROR);
                $after = $before;
                if ($grant && PermissionMatcher::matches('ppm.read', $before)) {
                    foreach ($workspacePermissions as $permission) {
                        if ($permission === AuthGroups::TRACEABILITY && $role['department_scope'] !== 'all') {
                            continue;
                        }
                        if (!PermissionMatcher::matches($permission, $after)) {
                            $after[] = $permission;
                        }
                    }
                } elseif (!$grant) {
                    $after = array_values(array_diff($before, $workspacePermissions));
                }
                if ($after !== $before) {
                    $this->db->table('access_roles')->where('code', $role['code'])->set('version', 'version + 1', false)
                        ->update(['permissions' => json_encode($after, JSON_THROW_ON_ERROR)]);
                }
            }
        });
        RoleSettings::clear();
    }
}
