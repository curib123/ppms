<?php
declare(strict_types=1);
namespace App\Modules\Traceability;

use App\Modules\Core\{Access,Values,Transaction,Conflict};
use App\Modules\Inventory\InventoryService;
use App\Modules\Quality\QualityService;
use DomainException;
use SplQueue;

final class TraceService
{
    public function __construct(private $db){}
    /**
     * A lot as shown in the genealogy: material, remaining balance, the record that produced it, and its
     * quality picture. Hold state and inspection status are separate; an uninspected lot reads "not_inspected".
     */
    private function node(string $id): array
    {
        $node=$this->db->table('material_lots l')->select("l.id,l.code,l.supplier_code,l.expires_on,l.quality_status,m.name AS material,m.unit,b.quantity,r.id AS record_id,r.production_date,t.document_number,(SELECT i.result FROM quality_inspections i WHERE i.lot_id=l.id ORDER BY i.sequence_id DESC LIMIT 1) AS latest_inspection",false)
            ->join('materials m','m.id=l.material_id')->join('inventory_balances b','b.lot_id=l.id')
            ->join('production_event_outputs o','o.lot_id=l.id','left')->join('production_events e','e.id=o.event_id','left')->join('form_records r','r.id=e.record_id','left')->join('form_versions v','v.id=r.form_version_id','left')->join('form_templates t','t.id=v.template_id','left')
            ->where(['l.id'=>$id,'l.plant_id'=>1])->get()->getRowArray()??throw new DomainException('Unknown lot.');
        $node['availability']=QualityService::availability($node);
        $node['inspection_status']=$node['latest_inspection']??'not_inspected';
        unset($node['latest_inspection']);
        return $node;
    }
    public function search(object $user,string $code): array
    {
        Access::require($user,'ppm.read');$code=Values::text($code,160);
        $rows=$this->db->table('material_lots l')->distinct()->select('l.id,l.code,l.supplier_code,m.name AS material,l.quality_status')
            ->join('materials m','m.id=l.material_id')->join('lot_codes c','c.lot_id=l.id','left')
            ->where('l.plant_id',1)->groupStart()->where('l.id',$code)->orWhere('l.code',$code)->orWhere('l.supplier_code',$code)->orWhere('c.code',$code)->groupEnd()->limit(100)->get()->getResultArray();
        foreach($rows as &$row)$row['availability']=QualityService::availability($row);
        unset($row);
        return $rows;
    }

    public function page(object $user,string $root,string $direction,int $limit=100,?string $cursor=null): array
    {
        Access::require($user,'ppm.read');$root=Values::uuid($root);
        if(!in_array($direction,['forward','backward'],true)||$limit<1||$limit>500)throw new DomainException('Invalid direction or page size (1–500).');
        return Transaction::run($this->db,function()use($user,$root,$direction,$limit,$cursor){
            // Serialize each bounded page against all graph/lot mutations.
            $plant=Transaction::graphLock($this->db);$revision=(string)$plant['graph_revision'];
            $queue=new SplQueue();$nodes=[];$edges=[];$active=null;$after=0;$visited=[];
            $oldHash=null;
            if($cursor!==null&&$cursor!==''){
                if(!preg_match('/^[0-9a-f]{64}$/D',$cursor))throw new Conflict('Invalid cursor. Restart tracing.');
                $oldHash=hash('sha256',$cursor);
                $session=$this->db->query('SELECT * FROM trace_sessions WHERE token_hash=? FOR UPDATE',[$oldHash])->getRowArray();
                if(!$session||(int)$session['user_id']!==(int)$user->id||(int)$session['plant_id']!==1||$session['root_lot_id']!==$root||$session['direction']!==$direction||$session['expires_at']<=gmdate('Y-m-d H:i:s')||(string)$session['graph_revision']!==$revision)throw new Conflict('Trace cursor expired or graph changed. Restart tracing.');
                $state=Values::decode($session['state_json']);
                foreach($state['frontier'] as $id)$queue->enqueue($id);
                $visited=$state['visited'];$active=$state['active'];$after=$state['after'];
            }else{
                $nodes[]=$this->node($root);$visited[$root]=true;$queue->enqueue($root);
            }
            $edgeColumn=$direction==='forward'?'parent_lot_id':'child_lot_id';
            $neighborColumn=$direction==='forward'?'child_lot_id':'parent_lot_id';
            $deadline=microtime(true)+2.0;
            while(($active!==null||!$queue->isEmpty())&&count($edges)<2000&&microtime(true)<$deadline){
                if($active===null){$active=$queue->dequeue();$after=0;}
                $batch=$this->db->table('lot_trace_edges e')->select('e.*,p.record_id,p.row_index')->join('production_events p','p.id=e.production_event_id')
                    ->where('e.'.$edgeColumn,$active)->where('e.id >',$after)->orderBy('e.id')->limit(100)->get()->getResultArray();
                if(!$batch){$active=null;$after=0;continue;}
                foreach($batch as $edge){
                    $next=$edge[$neighborColumn];
                    if(count($edges)>=2000||microtime(true)>=$deadline)break 2;
                    if(!isset($visited[$next])){
                        if(count($nodes)>=$limit)break 2;
                        if(count($visited)>=100000)throw new Conflict('Trace investigation exceeds the configured session bound; narrow scope or request an offline audit.');
                        $nodes[]=$this->node($next);$visited[$next]=true;$queue->enqueue($next);
                    }
                    // Expand each node exactly once. Edge id position also preserves edges to already-seen nodes.
                    $edges[]=$edge;$after=$edge['id'];
                }
                if(count($batch)<100){$active=null;$after=0;}
            }
            $more=$active!==null||!$queue->isEmpty();$nextCursor=null;
            if($more){
                $nextCursor=bin2hex(random_bytes(32));
                $this->db->table('trace_sessions')->insert([
                    'token_hash'=>hash('sha256',$nextCursor),'user_id'=>$user->id,'plant_id'=>1,'root_lot_id'=>$root,
                    'direction'=>$direction,'graph_revision'=>$revision,
                    'state_json'=>Values::json(['frontier'=>iterator_to_array($queue,false),'visited'=>$visited,'active'=>$active,'after'=>$after]),
                    'expires_at'=>gmdate('Y-m-d H:i:s',time()+900),
                ]);
            }
            // One-use cursor prevents concurrent advances of the same traversal.
            if($oldHash!==null)$this->db->table('trace_sessions')->where('token_hash',$oldHash)->delete();
            return ['nodes'=>$nodes,'edges'=>$edges,'has_more'=>$more,'next_cursor'=>$nextCursor,'graph_revision'=>$revision];
        });
    }
    public function audit(object $user): array
    {
        Access::require($user,'ppm.configure');
        return Transaction::run($this->db,function(){
            $plant=Transaction::graphLock($this->db);
            $vertices=array_column($this->db->table('material_lots')->select('id')->where('plant_id',1)->get()->getResultArray(),'id');
            $edges=array_map(static fn($e)=>[$e['parent_lot_id'],$e['child_lot_id']],$this->db->table('lot_trace_edges')->select('parent_lot_id,child_lot_id')->get()->getResultArray());
            $remaining=Graph::remaining($vertices,$edges);
            // Material balances are derived from production records; the same audit confirms they still add up.
            $balances=(new InventoryService($this->db))->reconciliation();
            return ['acyclic'=>!$remaining,'unprocessed_vertices'=>$remaining,'nodes'=>count($vertices),'edges'=>count($edges),'graph_revision'=>$plant['graph_revision'],'balances_reconciled'=>$balances['reconciled'],'balance_errors'=>$balances['balance_errors'],'ledger_errors'=>$balances['ledger_errors']];
        });
    }
}
