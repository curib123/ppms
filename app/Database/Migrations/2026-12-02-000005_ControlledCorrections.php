<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class ControlledCorrections extends Migration
{
    public function up()
    {
        $this->db->query('ALTER TABLE form_records ADD reversed_at DATETIME(6) NULL, ADD reversed_by BIGINT UNSIGNED NULL, ADD reversal_reason VARCHAR(500) NULL, ADD INDEX idx_record_active(status,reversed_at,production_date)');
        $this->db->query('ALTER TABLE material_lots ADD retired_at DATETIME(6) NULL');
    }
    public function down()
    {
        $this->db->query('ALTER TABLE material_lots DROP COLUMN retired_at');
        $this->db->query('ALTER TABLE form_records DROP INDEX idx_record_active, DROP COLUMN reversed_at, DROP COLUMN reversed_by, DROP COLUMN reversal_reason');
    }
}
