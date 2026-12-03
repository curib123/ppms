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
                if(!$this->db->table('customers')->where(['id'=>$customer,'active'=>1])->countAllResults())throw new DomainException('Select an active customer.');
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
                $affected=$this->affectedLots($root);
                $this->db->table('recall_cases')->insert(['id'=>$id,'root_lot_id'=>$root,'reason'=>$reason,'graph_revision'=>$revision,'created_by'=>$user->id]);
                $count=0;
                foreach(array_chunk($affected,500) as $ids){
                    $lots=$this->db->table('material_lots l')->select('l.id,l.quality_status,b.quantity')->join('inventory_balances b','b.lot_id=l.id')->whereIn('l.id',$ids)->get()->getResultArray();
                    $this->db->table('recall_items')->insertBatch(array_map(static fn($l)=>['recall_id'=>$id,'lot_id'=>$l['id'],'on_hand'=>$l['quantity'],'quality_status'=>$l['quality_status']],$lots));
                    $shipments=$this->db->table('shipment_items')->select('id')->whereIn('lot_id',$ids)->get()->getResultArray();
                    if($shipments)$this->db->table('recall_shipments')->insertBatch(array_map(static fn($s)=>['recall_id'=>$id,'shipment_item_id'=>$s['id']],$shipments));
                    $count+=count($shipments);
                }
                Transaction::audit($this->db,(int)$user->id,'recall.snapshot',$id,['affected_lots'=>count($affected),'shipment_lines'=>$count]);
                return ['id'=>$id,'affected_lots'=>count($affected),'shipment_lines'=>$count,'graph_revision'=>$revision];
            });
        });
    }
    public function details(object $user,string $id,int $shipmentPage=1): array
    {
        Access::require($user,'ppm.recall');$id=Values::uuid($id);
        $case=$this->db->table('recall_cases')->where('id',$id)->get()->getRowArray()??throw new DomainException('Recall case not found.');
        $lots=$this->db->table('recall_items r')->select('l.id,l.code,m.name AS material,m.unit,r.on_hand,r.quality_status')->join('material_lots l','l.id=r.lot_id')->join('materials m','m.id=l.material_id')->where('r.recall_id',$id)->orderBy('l.code')->get()->getResultArray();
        $shipments=$this->db->table('recall_shipments r')->select('s.reference,s.shipped_on,c.name AS customer,l.code,m.unit,i.quantity')->join('shipment_items i','i.id=r.shipment_item_id')->join('shipments s','s.id=i.shipment_id')->join('customers c','c.id=s.customer_id')->join('material_lots l','l.id=i.lot_id')->join('materials m','m.id=l.material_id')->where('r.recall_id',$id)->orderBy('s.shipped_on')->get()->getResultArray();
        $actions=$this->db->table('recall_actions')->where('recall_id',$id)->orderBy('id')->get()->getResultArray();
        $containment=[];
        foreach($this->db->table('audit_logs')->select('payload')->where('target',$id)->whereIn('action',['recall.hold_stock','recall.reopen'])->orderBy('id')->get()->getResultArray() as $audit){
            $payload=Values::decode($audit['payload']);
            if(isset($payload['recall_action_id'],$payload['containment']))$containment[(string)$payload['recall_action_id']]=$payload['containment'];
        }
        foreach($actions as &$entry)if(isset($containment[(string)$entry['id']]))$entry['containment']=$containment[(string)$entry['id']];unset($entry);
        // Extra shipment lines discovered by the live hold are not part of the immutable snapshot.
        $extra=$this->db->table('shipment_items i')->join('recall_lot_holds h','h.lot_id=i.lot_id')->join('shipments s','s.id=i.shipment_id')->join('customers c','c.id=s.customer_id')->join('material_lots l','l.id=i.lot_id')->join('materials m','m.id=l.material_id')
            ->join('recall_shipments r','r.shipment_item_id=i.id AND r.recall_id='.$this->db->escape($id),'left')->where('h.recall_id',$id)->where('r.shipment_item_id',null);
        $extraTotal=(clone $extra)->countAllResults();$shipmentPage=max(1,min(max(1,(int)ceil($extraTotal/100)),$shipmentPage));
        $extraRows=$extra->select('i.id,s.reference,s.shipped_on,c.name AS customer,l.code,m.unit,i.quantity')->orderBy('i.id')->limit(100,($shipmentPage-1)*100)->get()->getResultArray();
        return ['case'=>$case,'lots'=>$lots,'shipments'=>$shipments,'actions'=>$actions,'additionalShipments'=>$extraRows,'additionalShipmentTotal'=>$extraTotal,'shipmentPage'=>$shipmentPage];
    }
    public function followup(object $user,string $id,array $data): array
    {
        Access::require($user,'ppm.recall');$id=Values::uuid($id);$action=$data['action']??'';$notes=Values::text($data['notes']??null,2000);
        if(!in_array($action,['note','hold_stock','contained','closed','reopen'],true))throw new DomainException('Unknown recall action.');
        if(in_array($action,['hold_stock','contained','closed','reopen'],true))Access::require($user,'ppm.qa');
        return Transaction::run($this->db,function()use($user,$id,$data,$action,$notes){
            $plant=Transaction::graphLock($this->db);$case=$this->db->table('recall_cases')->where('id',$id)->get()->getRowArray();
            if(!$case)throw new DomainException('Recall case not found.');
            if((int)($data['version']??0)!==(int)$case['version'])throw new Conflict('The recall was updated. Reload it before adding your action.');
            if($case['status']==='closed'&&!in_array($action,['note','reopen'],true))throw new Conflict('Reopen this investigation before changing containment.');
            if($action==='closed'&&$case['status']!=='contained')throw new Conflict('Record containment before closing this recall.');
            if($action==='reopen'&&$case['status']!=='closed')throw new Conflict('Only closed investigations can be reopened.');
            $containment=null;$verification=null;
            if(in_array($action,['hold_stock','reopen'],true)){
                // Keep the investigation snapshot immutable; containment uses the live graph.
                // The same plant lock prevents new descendants or shipments until this commits.
                $containment=$this->holdAffectedLots($user,$case,(string)$plant['graph_revision'],$notes);
                $this->db->query('UPDATE plants SET graph_revision=graph_revision+1 WHERE id=1');
            }
            if(in_array($action,['contained','closed'],true)){
                $verification=$this->verifyContainment($case);
                if($action==='contained'&&$verification['shipment_line_count']>0&&!in_array($data['shipments_verified']??null,[true,1,'1'],true))throw new Conflict('Confirm that every affected shipment line has been reconciled and document the evidence in notes.');
                if($action==='closed'){
                    $previous=$this->db->table('audit_logs')->select('payload')->where(['target'=>$id,'action'=>'recall.contained'])->orderBy('id','DESC')->get(1)->getRowArray();
                    if(!$previous||!isset(Values::decode($previous['payload'])['verification'])||!hash_equals(Values::fingerprint(Values::decode($previous['payload'])['verification']),Values::fingerprint($verification)))throw new Conflict('Containment evidence is missing or outdated. Record current containment before closing.');
                }
            }
            $status=match($action){'contained'=>'contained','closed'=>'closed','reopen','hold_stock'=>'open',default=>$case['status']};
            $this->db->table('recall_cases')->where('id',$id)->update(['status'=>$status,'version'=>(int)$case['version']+1]);
            $this->db->table('recall_actions')->insert(['recall_id'=>$id,'user_id'=>$user->id,'action'=>$action,'notes'=>$notes]);
            $audit=['notes'=>$notes,'status'=>$status,'recall_action_id'=>(int)$this->db->insertID()];
            if($containment!==null)$audit['containment']=$containment;
            if($verification!==null)$audit['verification']=$verification;
            Transaction::audit($this->db,(int)$user->id,'recall.'.$action,$id,$audit);
            return ['id'=>$id,'status'=>$status,'version'=>(int)$case['version']+1]+($containment===null?[]:['containment'=>$containment]);
        });
    }

    /** Called under the plant lock, for either an original snapshot or a current hold. */
    private function affectedLots(string $root): array
    {
        $queue=new SplQueue();$queue->enqueue($root);$visited=[$root=>true];
        while(!$queue->isEmpty()){
            $node=$queue->dequeue();$after=0;
            do{
                $edges=$this->db->table('lot_trace_edges')->select('id,child_lot_id')->where('parent_lot_id',$node)->where('id >',$after)->orderBy('id')->limit(500)->get()->getResultArray();
                foreach($edges as $edge){
                    $after=$edge['id'];$child=$edge['child_lot_id'];
                    if(isset($visited[$child]))continue;
                    if(count($visited)>=100000)throw new Conflict('Recall exceeds investigation limit; no partial investigation or hold was saved.');
                    $visited[$child]=true;$queue->enqueue($child);
                }
            }while(count($edges)===500);
        }
        return array_keys($visited);
    }

    /** Verify the complete live scope rather than trusting a status transition. */
    private function verifyContainment(array $case): array
    {
        $last=$this->db->table('audit_logs')->select('payload')->where('target',$case['id'])->whereIn('action',['recall.hold_stock','recall.reopen'])->orderBy('id','DESC')->get(1)->getRowArray();
        $evidence=$last?Values::decode($last['payload'])['containment']??null:null;
        if(!$evidence)throw new Conflict('Hold affected material lots before recording containment.');
        $affected=$this->affectedLots($case['root_lot_id']);sort($affected,SORT_STRING);
        $held=$evidence['affected_lot_ids'];sort($held,SORT_STRING);
        if($affected!==$held)throw new Conflict('The affected lot scope changed. Hold stock again.');
        $shipmentCount=0;
        foreach(array_chunk($affected,250) as $ids){
            $members=$this->db->table('recall_lot_holds')->where('recall_id',$case['id'])->whereIn('lot_id',$ids)->countAllResults();
            if($members!==count($ids))throw new Conflict('Recall hold membership is incomplete. Hold stock again.');
            if($this->db->table('material_lots')->whereIn('id',$ids)->where('retired_at',null)->whereNotIn('quality_status',['held','rejected'])->countAllResults())throw new Conflict('Affected stock is not fully quarantined. Hold stock again.');
            $shipmentCount+=$this->db->table('shipment_items')->whereIn('lot_id',$ids)->countAllResults();
        }
        if($shipmentCount!==(int)$evidence['shipment_line_count'])throw new Conflict('Affected shipment scope changed. Hold stock again and reconcile shipment evidence.');
        return ['lot_scope_hash'=>Values::fingerprint($affected),'affected_lot_count'=>count($affected),'shipment_line_count'=>$shipmentCount];
    }

    private function holdAffectedLots(object $user,array $case,string $revision,string $notes): array
    {
        $affected=$this->affectedLots($case['root_lot_id']);$sampleLimit=200;
        $evidence=[
            'snapshot_graph_revision'=>(string)$case['graph_revision'],'graph_revision'=>$revision,
            'affected_lot_ids'=>$affected,'affected_lot_count'=>count($affected),'held_lot_count'=>0,
            'additional_lot_count'=>0,'additional_lot_ids'=>[],
            'shipment_line_count'=>0,'additional_shipment_line_count'=>0,'additional_shipment_item_ids'=>[],
        ];
        foreach(array_chunk($affected,250) as $ids){
            $original=array_column($this->db->table('recall_items')->select('lot_id')->where('recall_id',$case['id'])->whereIn('lot_id',$ids)->get()->getResultArray(),'lot_id');
            $additional=array_values(array_diff($ids,$original));
            $evidence['additional_lot_count']+=count($additional);
            $evidence['additional_lot_ids']=array_merge($evidence['additional_lot_ids'],array_slice($additional,0,$sampleLimit-count($evidence['additional_lot_ids'])));

            $shipments=$this->db->table('shipment_items i')->join('recall_shipments r','r.shipment_item_id=i.id AND r.recall_id='.$this->db->escape($case['id']),'left')->whereIn('i.lot_id',$ids);
            $counts=(clone $shipments)->select('COUNT(*) AS total,COALESCE(SUM(CASE WHEN r.shipment_item_id IS NULL THEN 1 ELSE 0 END),0) AS additional',false)->get()->getRowArray();
            $evidence['shipment_line_count']+=(int)$counts['total'];
            $evidence['additional_shipment_line_count']+=(int)$counts['additional'];
            $remaining=$sampleLimit-count($evidence['additional_shipment_item_ids']);
            if($remaining>0){
                $new=$shipments->select('i.id')->where('r.shipment_item_id',null)->orderBy('i.id')->limit($remaining)->get()->getResultArray();
                $evidence['additional_shipment_item_ids']=array_merge($evidence['additional_shipment_item_ids'],array_map('intval',array_column($new,'id')));
            }

            $lots=$this->db->table('material_lots')->select('id,quality_status,retired_at')->where('plant_id',1)->whereIn('id',$ids)->get()->getResultArray();
            $existing=array_column($this->db->table('recall_lot_holds')->select('lot_id')->where('recall_id',$case['id'])->whereIn('lot_id',$ids)->get()->getResultArray(),'lot_id');
            $missing=array_values(array_diff($ids,$existing));
            if($missing)$this->db->table('recall_lot_holds')->insertBatch(array_map(static fn($lotId)=>['recall_id'=>$case['id'],'lot_id'=>$lotId],$missing));
            foreach($lots as $lot){
                if($lot['retired_at']!==null||in_array($lot['quality_status'],['held','rejected'],true))continue;
                $this->db->table('material_lots')->where('id',$lot['id'])->update(['quality_status'=>'held']);
                $this->db->table('quality_checks')->insert(['lot_id'=>$lot['id'],'user_id'=>$user->id,'previous_status'=>$lot['quality_status'],'new_status'=>'held','reason'=>'Recall '.$case['id'].': '.$notes]);
                $evidence['held_lot_count']++;
            }
        }
        $evidence['additional_lots_truncated']=$evidence['additional_lot_count']>count($evidence['additional_lot_ids']);
        $evidence['additional_shipments_truncated']=$evidence['additional_shipment_line_count']>count($evidence['additional_shipment_item_ids']);
        return $evidence;
    }
}
