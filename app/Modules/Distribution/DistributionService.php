<?php
declare(strict_types=1);
namespace App\Modules\Distribution;
use App\Modules\Core\{Access,Values,Transaction,Conflict};
use App\Modules\Inventory\InventoryService;
use DomainException;
use SplQueue;

final class DistributionService
{
    public function __construct(private $db){}
    public function dispatch(object $user,array $data): array
    {
        Access::require($user,'ppm.dispatch');
        $id=Values::uuid((string)($data['operation_id']??''));$customer=(int)($data['customer_id']??0);
        $reference=Values::text($data['reference']??null,160);$date=Values::date($data['shipped_on']??null);
        $items=$data['items']??[];
        if(!is_array($items)||!array_is_list($items)||count($items)<1||count($items)>100)throw new DomainException('Shipment requires 1–100 items.');
        $stock=new InventoryService($this->db);
        return Transaction::run($this->db,function()use($user,$data,$id,$customer,$reference,$date,$items,$stock){
            Transaction::graphLock($this->db);
            return $stock->once($user,$id,['action'=>'dispatch']+$data,function()use($user,$id,$customer,$reference,$date,$items,$stock){
                if(!$this->db->table('customers')->where('id',$customer)->countAllResults())throw new DomainException('Unknown customer.');
                if($this->db->table('shipments')->where('reference',$reference)->countAllResults())throw new Conflict('Shipment reference already exists.');
                $this->db->table('shipments')->insert(['id'=>$id,'customer_id'=>$customer,'reference'=>$reference,'shipped_on'=>$date,'created_by'=>$user->id]);
                foreach($items as $item){
                    if(!is_array($item))throw new DomainException('Invalid shipment item.');
                    $lot=Values::uuid((string)($item['lot_id']??''));$location=(int)($item['location_id']??0);$qty=Values::quantity($item['quantity']??null);
                    $actual=$stock->lot($lot);$stock->usable($actual,$date);
                    $material=$this->db->table('materials')->where('id',$actual['material_id'])->get()->getRowArray();
                    if(empty($material['dispatchable']))throw new DomainException('Material is not configured as a distributable product.');
                    $stock->move($lot,$location,bcsub('0',$qty,6),'dispatch',(int)$user->id,'Shipment '.$reference,null,$id);
                    $this->db->table('shipment_items')->insert(['shipment_id'=>$id,'lot_id'=>$lot,'location_id'=>$location,'quantity'=>$qty]);
                }
                $this->db->query('UPDATE plants SET graph_revision=graph_revision+1 WHERE id=1');
                Transaction::audit($this->db,(int)$user->id,'shipment.post',$id,['reference'=>$reference]);
                return ['id'=>$id,'reference'=>$reference,'status'=>'posted'];
            });
        });
    }
    public function recall(object $user,array $data): array
    {
        Access::require($user,'ppm.recall');
        $id=Values::uuid((string)($data['operation_id']??''));$root=Values::uuid((string)($data['lot_id']??''));
        $reason=Values::text($data['reason']??null,500);$stock=new InventoryService($this->db);
        return Transaction::run($this->db,function()use($user,$data,$id,$root,$reason,$stock){
            $revision=Transaction::graphLock($this->db)['graph_revision'];$stock->lot($root);
            return $stock->once($user,$id,['action'=>'recall']+$data,function()use($user,$id,$root,$reason,$revision){
                $queue=new SplQueue();$queue->enqueue($root);$visited=[$root=>true];
                while(!$queue->isEmpty()){
                    $node=$queue->dequeue();
                    $after=0;
                    do{
                        $edges=$this->db->table('lot_trace_edges')->select('id,child_lot_id')->where('parent_lot_id',$node)->where('id >',$after)->orderBy('id')->limit(500)->get()->getResultArray();
                        foreach($edges as $e){
                            $after=$e['id'];$child=$e['child_lot_id'];
                            if(!isset($visited[$child])){
                                if(count($visited)>=100000)throw new Conflict('Recall exceeds investigation limit; no partial case was saved.');
                                $visited[$child]=true;$queue->enqueue($child);
                            }
                        }
                    }while(count($edges)===500);
                }
                $this->db->table('recall_cases')->insert(['id'=>$id,'root_lot_id'=>$root,'reason'=>$reason,'graph_revision'=>$revision,'created_by'=>$user->id]);
                $count=0;
                foreach(array_chunk(array_keys($visited),500) as $ids){
                    $lots=$this->db->table('material_lots l')->select('l.id,l.quality_status,b.quantity')->join('inventory_balances b','b.lot_id=l.id')->whereIn('l.id',$ids)->get()->getResultArray();
                    $this->db->table('recall_items')->insertBatch(array_map(static fn($l)=>['recall_id'=>$id,'lot_id'=>$l['id'],'on_hand'=>$l['quantity'],'quality_status'=>$l['quality_status']],$lots));
                    $shipments=$this->db->table('shipment_items')->select('id')->whereIn('lot_id',$ids)->get()->getResultArray();
                    if($shipments)$this->db->table('recall_shipments')->insertBatch(array_map(static fn($s)=>['recall_id'=>$id,'shipment_item_id'=>$s['id']],$shipments));
                    $count+=count($shipments);
                }
                Transaction::audit($this->db,(int)$user->id,'recall.snapshot',$id,['affected_lots'=>count($visited),'shipment_lines'=>$count]);
                return ['id'=>$id,'affected_lots'=>count($visited),'shipment_lines'=>$count,'graph_revision'=>$revision];
            });
        });
    }
    public function details(object $user,string $id): array
    {
        Access::require($user,'ppm.recall');$id=Values::uuid($id);
        $case=$this->db->table('recall_cases')->where('id',$id)->get()->getRowArray()??throw new DomainException('Recall case not found.');
        $lots=$this->db->table('recall_items r')->select('l.id,l.code,m.name AS material,m.unit,r.on_hand,r.quality_status')->join('material_lots l','l.id=r.lot_id')->join('materials m','m.id=l.material_id')->where('r.recall_id',$id)->orderBy('l.code')->get()->getResultArray();
        $shipments=$this->db->table('recall_shipments r')->select('s.reference,s.shipped_on,c.name AS customer,l.code,m.unit,i.quantity')->join('shipment_items i','i.id=r.shipment_item_id')->join('shipments s','s.id=i.shipment_id')->join('customers c','c.id=s.customer_id')->join('material_lots l','l.id=i.lot_id')->join('materials m','m.id=l.material_id')->where('r.recall_id',$id)->orderBy('s.shipped_on')->get()->getResultArray();
        return ['case'=>$case,'lots'=>$lots,'shipments'=>$shipments];
    }
}
