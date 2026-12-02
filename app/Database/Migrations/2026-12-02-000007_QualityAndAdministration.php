<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class QualityAndAdministration extends Migration
{
    public function up()
    {
        $sql = [
            "CREATE TABLE quality_specifications (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, material_id BIGINT UNSIGNED NOT NULL, revision INT UNSIGNED NOT NULL, document_number VARCHAR(40) NOT NULL, document_revision VARCHAR(30) NOT NULL, title VARCHAR(180) NOT NULL, effective_on DATE NOT NULL, description TEXT NOT NULL, criteria_json JSON NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), UNIQUE(material_id,revision), INDEX(material_id,effective_on,id), FOREIGN KEY(material_id) REFERENCES materials(id))",
            "CREATE TABLE quality_inspections (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, sequence_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT UNIQUE, lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, specification_id BIGINT UNSIGNED NOT NULL, request_hash CHAR(64) CHARACTER SET ascii NOT NULL, inspected_by BIGINT UNSIGNED NOT NULL, measurements_json JSON NOT NULL, results_json JSON NOT NULL, passed BOOLEAN NOT NULL, disposition VARCHAR(20) NOT NULL, notes VARCHAR(2000) NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), INDEX(lot_id,sequence_id), FOREIGN KEY(lot_id) REFERENCES material_lots(id), FOREIGN KEY(specification_id) REFERENCES quality_specifications(id))",
            "CREATE TABLE corrective_actions (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, inspection_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL, title VARCHAR(180) NOT NULL, description TEXT NOT NULL, assigned_to BIGINT UNSIGNED NOT NULL, due_on DATE NOT NULL, status ENUM('open','in_progress','resolved','verified') NOT NULL DEFAULT 'open', resolution TEXT NULL, resolved_by BIGINT UNSIGNED NULL, resolved_at DATETIME(6) NULL, version INT UNSIGNED NOT NULL DEFAULT 1, created_by BIGINT UNSIGNED NOT NULL, verified_by BIGINT UNSIGNED NULL, verified_at DATETIME(6) NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), INDEX(status,due_on,id), INDEX(lot_id,status), FOREIGN KEY(lot_id) REFERENCES material_lots(id), FOREIGN KEY(inspection_id) REFERENCES quality_inspections(id))",
            "CREATE TABLE corrective_action_history (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, action_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, actor_id BIGINT UNSIGNED NOT NULL, previous_status VARCHAR(20) NULL, new_status VARCHAR(20) NOT NULL, remarks TEXT NOT NULL, snapshot_json JSON NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), INDEX(action_id,id), FOREIGN KEY(action_id) REFERENCES corrective_actions(id))",
            "CREATE TABLE account_versions (user_id BIGINT UNSIGNED PRIMARY KEY, version INT UNSIGNED NOT NULL DEFAULT 1)",
        ];
        foreach ($sql as $statement) $this->db->query($statement.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        foreach (['departments','materials','suppliers','equipment','customers','storage_locations'] as $table) {
            if ($table !== 'materials') $this->db->query("ALTER TABLE $table ADD active BOOLEAN NOT NULL DEFAULT TRUE");
            $this->db->query("ALTER TABLE $table ADD version INT UNSIGNED NOT NULL DEFAULT 1");
        }
    }

    public function down()
    {
        foreach (['account_versions','corrective_action_history','corrective_actions','quality_inspections','quality_specifications'] as $table) $this->forge->dropTable($table,true);
        foreach (['departments','materials','suppliers','equipment','customers','storage_locations'] as $table) {
            $this->forge->dropColumn($table,'version');
            if ($table !== 'materials') $this->forge->dropColumn($table,'active');
        }
    }
}
