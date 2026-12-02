<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;

final class SyncAndRecallFollowup extends Migration
{
    public function up()
    {
        $this->db->query("CREATE TABLE registered_devices (id CHAR(36) PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,name VARCHAR(120) NOT NULL,status ENUM('active','revoked') NOT NULL DEFAULT 'active',last_seen_at DATETIME NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,revoked_at DATETIME NULL,INDEX(user_id,status)) ENGINE=InnoDB");
        $this->db->query("CREATE TABLE sync_cursors (token_hash CHAR(64) PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,device_id CHAR(36) NOT NULL,after_id BIGINT UNSIGNED NOT NULL,scope_hash CHAR(64) NOT NULL,expires_at DATETIME NOT NULL,INDEX(expires_at),FOREIGN KEY(device_id) REFERENCES registered_devices(id)) ENGINE=InnoDB");
        $this->db->query("CREATE TABLE sync_conflicts (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,user_id BIGINT UNSIGNED NOT NULL,device_id CHAR(36) NULL,operation_id CHAR(36) NOT NULL,record_id CHAR(36) NULL,message VARCHAR(1000) NOT NULL,status ENUM('open','resolved') NOT NULL DEFAULT 'open',resolution VARCHAR(1000) NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,resolved_at DATETIME NULL,INDEX(user_id,status)) ENGINE=InnoDB");
        $this->db->query("ALTER TABLE recall_cases ADD status ENUM('open','contained','closed') NOT NULL DEFAULT 'open',ADD version INT UNSIGNED NOT NULL DEFAULT 1");
        $this->db->query("CREATE TABLE recall_actions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,recall_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,user_id BIGINT UNSIGNED NOT NULL,action VARCHAR(32) NOT NULL,notes TEXT NOT NULL,created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,FOREIGN KEY(recall_id) REFERENCES recall_cases(id),INDEX(recall_id,id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
    public function down()
    {
        foreach(['recall_actions','sync_conflicts','sync_cursors','registered_devices'] as $table)$this->db->query('DROP TABLE '.$table);
        $this->db->query('ALTER TABLE recall_cases DROP COLUMN status,DROP COLUMN version');
    }
}
