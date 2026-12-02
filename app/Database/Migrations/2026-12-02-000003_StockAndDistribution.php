<?php
namespace App\Database\Migrations;
use CodeIgniter\Database\Migration;
final class StockAndDistribution extends Migration
{
    public function up()
    {
        $sql=[
            "CREATE TABLE storage_locations (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, plant_id BIGINT UNSIGNED NOT NULL, code VARCHAR(50) NOT NULL, name VARCHAR(180) NOT NULL, UNIQUE(plant_id,code), FOREIGN KEY(plant_id) REFERENCES plants(id))",
            "CREATE TABLE location_balances (lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, location_id BIGINT UNSIGNED NOT NULL, quantity DECIMAL(18,6) NOT NULL DEFAULT 0 CHECK(quantity>=0), PRIMARY KEY(lot_id,location_id), FOREIGN KEY(lot_id) REFERENCES material_lots(id), FOREIGN KEY(location_id) REFERENCES storage_locations(id))",
            "CREATE TABLE stock_ledger (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, location_id BIGINT UNSIGNED NOT NULL, event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL, operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL, movement_type ENUM('opening','production','consumption','transfer_in','transfer_out','adjustment','wastage','dispatch','reversal') NOT NULL, delta DECIMAL(18,6) NOT NULL CHECK(delta<>0), actor_id BIGINT UNSIGNED NOT NULL, reason VARCHAR(500) NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), INDEX(lot_id,id), INDEX(operation_id), FOREIGN KEY(lot_id) REFERENCES material_lots(id), FOREIGN KEY(location_id) REFERENCES storage_locations(id), FOREIGN KEY(event_id) REFERENCES production_events(id))",
            "CREATE TABLE stock_operations (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, user_id BIGINT UNSIGNED NOT NULL, request_hash CHAR(64) CHARACTER SET ascii NOT NULL, response_json JSON NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6))",
            "CREATE TABLE stock_reservations (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, location_id BIGINT UNSIGNED NOT NULL, quantity DECIMAL(18,6) NOT NULL CHECK(quantity>0), status ENUM('active','released') NOT NULL DEFAULT 'active', reason VARCHAR(500) NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), released_at DATETIME(6) NULL, INDEX(lot_id,location_id,status), FOREIGN KEY(lot_id) REFERENCES material_lots(id), FOREIGN KEY(location_id) REFERENCES storage_locations(id))",
            "CREATE TABLE customers (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, code VARCHAR(50) NOT NULL UNIQUE, name VARCHAR(180) NOT NULL)",
            "CREATE TABLE shipments (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, customer_id BIGINT UNSIGNED NOT NULL, reference VARCHAR(160) NOT NULL UNIQUE, shipped_on DATE NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), FOREIGN KEY(customer_id) REFERENCES customers(id))",
            "CREATE TABLE shipment_items (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, shipment_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, location_id BIGINT UNSIGNED NOT NULL, quantity DECIMAL(18,6) NOT NULL CHECK(quantity>0), INDEX(lot_id,id), FOREIGN KEY(shipment_id) REFERENCES shipments(id), FOREIGN KEY(lot_id) REFERENCES material_lots(id), FOREIGN KEY(location_id) REFERENCES storage_locations(id))",
            "CREATE TABLE recall_cases (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, root_lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, reason VARCHAR(500) NOT NULL, graph_revision BIGINT UNSIGNED NOT NULL, created_by BIGINT UNSIGNED NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), FOREIGN KEY(root_lot_id) REFERENCES material_lots(id))",
            "CREATE TABLE recall_items (recall_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, on_hand DECIMAL(18,6) NOT NULL, quality_status VARCHAR(20) NOT NULL, PRIMARY KEY(recall_id,lot_id), FOREIGN KEY(recall_id) REFERENCES recall_cases(id), FOREIGN KEY(lot_id) REFERENCES material_lots(id))",
            "CREATE TABLE recall_shipments (recall_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, shipment_item_id BIGINT UNSIGNED NOT NULL, PRIMARY KEY(recall_id,shipment_item_id), FOREIGN KEY(recall_id) REFERENCES recall_cases(id), FOREIGN KEY(shipment_item_id) REFERENCES shipment_items(id))",
            "CREATE TABLE record_amendments (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, record_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, user_id BIGINT UNSIGNED NOT NULL, reason VARCHAR(500) NOT NULL, changes_json JSON NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), INDEX(record_id,created_at), FOREIGN KEY(record_id) REFERENCES form_records(id))"
        ];
        foreach($sql as $s)$this->db->query($s.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $this->db->table('storage_locations')->insert(['id'=>1,'plant_id'=>1,'code'=>'MAIN','name'=>'Main storage']);
        $this->db->query('INSERT INTO location_balances (lot_id,location_id,quantity) SELECT lot_id,1,quantity FROM inventory_balances');
        $this->db->query("INSERT INTO stock_ledger (lot_id,location_id,movement_type,delta,actor_id,reason) SELECT lot_id,1,'opening',quantity,0,'Opening balance at location-ledger migration' FROM inventory_balances WHERE quantity>0");
    }
    public function down()
    {
        foreach(['record_amendments','recall_shipments','recall_items','recall_cases','shipment_items','shipments','customers','stock_reservations','stock_operations','stock_ledger','location_balances','storage_locations'] as $t)$this->forge->dropTable($t,true);
    }
}
