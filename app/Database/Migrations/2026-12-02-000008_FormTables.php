<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class FormTables extends Migration
{
    public function up()
    {
        $this->db->query("ALTER TABLE form_record_rows ADD table_key VARCHAR(64) NOT NULL DEFAULT 'main', ADD INDEX idx_record_table(record_id,table_key,row_index)");
        $this->db->query("ALTER TABLE production_events ADD table_key VARCHAR(64) NOT NULL DEFAULT 'main'");
        $this->db->query("CREATE TABLE production_code_counters (scope_hash CHAR(64) PRIMARY KEY, next_number BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB");
    }
    public function down()
    {
        $this->db->query('DROP TABLE IF EXISTS production_code_counters');
        $this->db->query('ALTER TABLE production_events DROP COLUMN table_key');
        $this->db->query('ALTER TABLE form_record_rows DROP INDEX idx_record_table, DROP COLUMN table_key');
    }
}
