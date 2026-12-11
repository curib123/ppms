<?php

declare(strict_types=1);

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class DocumentReviewWorkflows extends Migration
{
    public function up()
    {
        $this->db->query("CREATE TABLE IF NOT EXISTS form_review_workflows (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            form_version_id BIGINT UNSIGNED NOT NULL,
            created_by BIGINT UNSIGNED NOT NULL,
            created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
            INDEX (form_version_id, id),
            FOREIGN KEY (form_version_id) REFERENCES form_versions(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS form_review_steps (
            workflow_id BIGINT UNSIGNED NOT NULL,
            position SMALLINT UNSIGNED NOT NULL,
            action ENUM('evaluated', 'checked', 'reviewed', 'approved') NOT NULL,
            reviewer_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (workflow_id, position),
            FOREIGN KEY (workflow_id) REFERENCES form_review_workflows(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $this->db->query("CREATE TABLE IF NOT EXISTS record_review_workflows (
            record_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            record_version INT UNSIGNED NOT NULL,
            workflow_id BIGINT UNSIGNED NOT NULL,
            position SMALLINT UNSIGNED NOT NULL,
            status ENUM('pending', 'completed', 'correction_requested') NOT NULL,
            PRIMARY KEY (record_id, record_version),
            FOREIGN KEY (record_id) REFERENCES form_records(id) ON DELETE CASCADE,
            FOREIGN KEY (workflow_id, position) REFERENCES form_review_steps(workflow_id, position)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS record_review_workflows');
        $this->db->query('DROP TABLE IF EXISTS form_review_steps');
        $this->db->query('DROP TABLE IF EXISTS form_review_workflows');
    }
}
