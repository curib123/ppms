<?php
declare(strict_types=1);
namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;
use App\Modules\Core\Values;

final class RecallLotHolds extends Migration
{
    public function up()
    {
        $this->db->query("CREATE TABLE recall_lot_holds (recall_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, lot_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, PRIMARY KEY(recall_id,lot_id), INDEX(lot_id,recall_id), FOREIGN KEY(recall_id) REFERENCES recall_cases(id), FOREIGN KEY(lot_id) REFERENCES material_lots(id)) ENGINE=InnoDB");
        // Legacy holds may predate complete audit membership. Preserve snapshots,
        // known historical membership and the live descendants of unresolved holds.
        $cases=$this->db->query("SELECT DISTINCT c.id,c.root_lot_id,c.status FROM recall_cases c JOIN recall_actions a ON a.recall_id=c.id WHERE a.action='hold_stock'")->getResultArray();
        foreach($cases as $case){
            $known=array_fill_keys(array_column($this->db->table('recall_items')->select('lot_id')->where('recall_id',$case['id'])->get()->getResultArray(),'lot_id'),true);
            foreach($this->db->table('audit_logs')->select('payload')->where(['target'=>$case['id'],'action'=>'recall.hold_stock'])->get()->getResultArray() as $row){
                $evidence=Values::decode($row['payload']);
                foreach($evidence['containment']['affected_lot_ids']??[] as $id)$known[$id]=true;
            }
            if($case['status']!=='closed'){
                $visited=[$case['root_lot_id']=>true];$queue=[$case['root_lot_id']];
                for($i=0;$i<count($queue);$i+=250){
                    $batch=array_slice($queue,$i,250);
                    // Advance by the actual batch length, including newly appended nodes.
                    foreach($this->db->table('lot_trace_edges')->select('child_lot_id')->whereIn('parent_lot_id',$batch)->get()->getResultArray() as $edge){
                        $id=$edge['child_lot_id'];if(!isset($visited[$id])){$visited[$id]=true;$queue[]=$id;}
                    }
                    $i+=count($batch)-250;
                }
                $known+=$visited;
            }
            foreach(array_chunk(array_keys($known),250) as $ids){
                $existing=$this->db->table('material_lots')->select('id')->whereIn('id',$ids)->get()->getResultArray();
                if($existing)$this->db->table('recall_lot_holds')->insertBatch(array_map(static fn($lot)=>['recall_id'=>$case['id'],'lot_id'=>$lot['id']],$existing));
            }
        }
    }

    public function down()
    {
        $this->forge->dropTable('recall_lot_holds',true);
    }
}
