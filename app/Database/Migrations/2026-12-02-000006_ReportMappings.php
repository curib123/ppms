<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class ReportMappings extends Migration
{
    public function up()
    {
        $this->db->query("CREATE TABLE report_versions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, report_key VARCHAR(40) NOT NULL, version INT UNSIGNED NOT NULL, mapping_json JSON NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), UNIQUE(report_key,version)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    public function down(){$this->forge->dropTable('report_versions',true);}
}
