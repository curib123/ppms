<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class ManagedRoles extends Migration
{
    public function up()
    {
        $this->db->query(
            "CREATE TABLE IF NOT EXISTS access_roles (
                code VARCHAR(50) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
                title VARCHAR(100) NOT NULL,
                description VARCHAR(500) NOT NULL,
                department_scope ENUM('assigned', 'all') NOT NULL,
                permissions JSON NOT NULL,
                version INT UNSIGNED NOT NULL DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        // Keep Shield role keys so every existing user retains their assignments.
        $defaults = [
            'admin' => ['Administrator', 'Configuration and operational administration', 'all', ['ppm.*']],
            'personnel' => ['Production personnel', 'Assigned data entry', 'assigned', ['ppm.read', 'ppm.submit']],
            'qa' => ['Quality officer', 'Evaluation, review and controlled amendment of records', 'all', ['ppm.read', 'ppm.review', 'ppm.evaluate', 'ppm.amend']],
            'supervisor' => ['Supervisor', 'Optional checks and reviews', 'all', ['ppm.read', 'ppm.review', 'ppm.check']],
            'junior_supervisor' => ['Junior supervisor', 'Optional checking', 'all', ['ppm.read', 'ppm.review', 'ppm.check']],
            'senior_supervisor' => ['Senior supervisor', 'Optional review and approval', 'all', ['ppm.read', 'ppm.review', 'ppm.approve']],
            'warehouse' => ['Warehouse personnel', 'Read access to records, lots and genealogy', 'all', ['ppm.read']],
            'auditor' => ['Auditor', 'Read-only records and genealogy', 'all', ['ppm.read', 'ppm.audit']],
            'document_controller' => ['Document controller', 'Controlled templates and reference data', 'all', ['ppm.read', 'ppm.configure']],
            'plant_manager' => ['Plant manager', 'Plant-wide reporting and optional approvals', 'all', ['ppm.read', 'ppm.review', 'ppm.approve']],
            'team_leader' => ['Team leader', 'Assigned-department production and optional review', 'assigned', ['ppm.read', 'ppm.submit', 'ppm.review']],
        ];

        $rows = [];
        foreach ($defaults as $code => [$title, $description, $scope, $permissions]) {
            $rows[] = [
                'code' => $code,
                'title' => $title,
                'description' => $description,
                'department_scope' => $scope,
                'permissions' => json_encode($permissions, JSON_THROW_ON_ERROR),
            ];
        }
        $this->db->table('access_roles')->ignore(true)->insertBatch($rows);
    }

    public function down()
    {
        $this->forge->dropTable('access_roles', true);
    }
}
