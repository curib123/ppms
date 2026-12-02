<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class AddDocumentMetadata extends Migration
{
    public function up()
    {
        $this->db->query('ALTER TABLE form_versions ADD document_revision VARCHAR(20) NULL, ADD effective_on DATE NULL, ADD series_number VARCHAR(80) NULL');
    }
    public function down()
    {
        $this->db->query('ALTER TABLE form_versions DROP COLUMN document_revision, DROP COLUMN effective_on, DROP COLUMN series_number');
    }
}
