<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use App\Modules\Administration\RoleSettings;
use App\Modules\Core\Transaction;
use CodeIgniter\Database\Migration;
use CodeIgniter\Shield\Authorization\PermissionMatcher;
use Config\AuthGroups;

final class OfflineProductionPermission extends Migration
{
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
        Transaction::run($this->db, function () use ($grant): void {
            Transaction::graphLock($this->db);
            $roles = $this->db->table('access_roles')->whereIn('code', ['personnel', 'team_leader'])->get()->getResultArray();
            foreach ($roles as $role) {
                $before = json_decode($role['permissions'], true, 512, JSON_THROW_ON_ERROR);
                $after = $before;
                if ($grant && PermissionMatcher::matches('ppm.submit', $before)
                    && !PermissionMatcher::matches(AuthGroups::OFFLINE_PRODUCTION, $before)) {
                    $after[] = AuthGroups::OFFLINE_PRODUCTION;
                } elseif (!$grant) {
                    $after = array_values(array_diff($before, [AuthGroups::OFFLINE_PRODUCTION]));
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
