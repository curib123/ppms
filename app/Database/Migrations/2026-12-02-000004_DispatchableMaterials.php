<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class DispatchableMaterials extends Migration
{
    public function up(){$this->db->query('ALTER TABLE materials ADD dispatchable BOOLEAN NOT NULL DEFAULT FALSE');}
    public function down(){$this->db->query('ALTER TABLE materials DROP COLUMN dispatchable');}
}
