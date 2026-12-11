<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use CodeIgniter\Shield\Authorization\PermissionMatcher;
use Config\AuthGroups;

final class ScopeReviewWorkflowManagement extends Migration
{
    public function up()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS record_review_assignments (
            record_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            record_version INT UNSIGNED NOT NULL,
            position SMALLINT UNSIGNED NOT NULL,
            reviewer_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (record_id, record_version, position),
            FOREIGN KEY (record_id, record_version) REFERENCES record_review_workflows(record_id, record_version) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Preserve workflow access for roles that already configure forms.
        $this->updateRoles(true);
    }

    public function down()
    {
        $this->updateRoles(false);
        $this->db->query('DROP TABLE IF EXISTS record_review_assignments');
    }

    private function updateRoles(bool $grant): void
    {
        $permission = AuthGroups::MANAGE_REVIEW_WORKFLOWS;
        foreach ($this->db->table('access_roles')->select('code, permissions')->get()->getResultArray() as $role) {
            $before = json_decode($role['permissions'], true, 512, JSON_THROW_ON_ERROR);
            $after = $before;
            if ($grant && PermissionMatcher::matches('ppm.configure', $before) && !PermissionMatcher::matches($permission, $before)) {
                $after[] = $permission;
            } elseif (!$grant) {
                $after = array_values(array_diff($before, [$permission]));
            }
            if ($after !== $before) {
                $this->db->table('access_roles')->where('code', $role['code'])->set('version', 'version + 1', false)
                    ->update(['permissions' => json_encode($after, JSON_THROW_ON_ERROR)]);
            }
        }
    }
}
