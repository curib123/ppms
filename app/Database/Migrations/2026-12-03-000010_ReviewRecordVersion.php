<?php
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

final class ReviewRecordVersion extends Migration
{
    public function up()
    {
        // Historical reviews did not capture a record version. Preserve their
        // history without treating an unknown version as approval of current data.
        $this->db->query('ALTER TABLE review_actions ADD record_version INT UNSIGNED NULL, ADD INDEX idx_review_record_version(record_id,record_version,id)');
    }

    public function down()
    {
        $this->db->query('ALTER TABLE review_actions DROP INDEX idx_review_record_version, DROP COLUMN record_version');
    }
}
