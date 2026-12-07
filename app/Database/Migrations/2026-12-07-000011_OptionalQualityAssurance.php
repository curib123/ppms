<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Quality assurance becomes an optional, independent layer over production records.
 *
 * Additive only: no table, column, row or constraint that holds history is dropped.
 *  - Inspections gain an explicit result (pending, passed or failed) and findings. A lot with no
 *    inspection row is "not inspected"; it is never treated as passed. An inspection no longer
 *    needs a specification, because QA may inspect any lot independently.
 *  - Corrective actions may be linked to a submitted production record, a lot, an inspection, or
 *    any combination, so the lot link becomes optional.
 */
final class OptionalQualityAssurance extends Migration
{
    public function up()
    {
        $this->db->query("ALTER TABLE quality_inspections
            MODIFY specification_id BIGINT UNSIGNED NULL,
            ADD result ENUM('pending','passed','failed') NULL AFTER passed,
            ADD findings VARCHAR(4000) NULL AFTER notes");
        // History is kept: a recorded pass or fail keeps its meaning.
        $this->db->query("UPDATE quality_inspections SET result=IF(passed,'passed','failed') WHERE result IS NULL");
        $this->db->query("ALTER TABLE quality_inspections
            MODIFY result ENUM('pending','passed','failed') NOT NULL,
            ADD INDEX idx_inspection_result(result,sequence_id)");

        $this->db->query("ALTER TABLE corrective_actions
            MODIFY lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
            ADD record_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER lot_id,
            ADD INDEX idx_action_record(record_id,status),
            ADD CONSTRAINT fk_action_record FOREIGN KEY(record_id) REFERENCES form_records(id)");
        // Link existing actions to the production record that made their lot.
        $this->db->query("UPDATE corrective_actions a
            JOIN production_event_outputs o ON o.lot_id=a.lot_id
            JOIN production_events e ON e.id=o.event_id
            SET a.record_id=e.record_id
            WHERE a.record_id IS NULL");
    }

    public function down()
    {
        $this->db->query('ALTER TABLE corrective_actions DROP FOREIGN KEY fk_action_record, DROP INDEX idx_action_record, DROP COLUMN record_id');
        $this->db->query('ALTER TABLE quality_inspections DROP INDEX idx_inspection_result, DROP COLUMN findings, DROP COLUMN result');
    }
}
