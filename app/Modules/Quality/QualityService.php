<?php
declare(strict_types=1);
namespace App\Modules\Quality;

use App\Modules\Core\{Access,Conflict,Forbidden,Transaction,Values};
use DomainException;

final class QualityService
{
    public function __construct(private $db) {}

    private static function today(): string
    {
        return (new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
    }

    public function currentSpecification(int $materialId): ?array
    {
        $spec=$this->db->table('quality_specifications')->where('material_id',$materialId)->where('effective_on <=',self::today())->orderBy('revision','DESC')->get(1)->getRowArray();
        if ($spec) $spec['criteria']=Values::decode($spec['criteria_json']);
        return $spec;
    }

    public function requiresInspection(int $materialId): bool
    {
        return $this->currentSpecification($materialId)!==null;
    }

    /** Call inside the caller's graph-locked transaction before releasing a lot. */
    public function assertReleaseAllowed(string $lotId): void
    {
        $lot=$this->db->table('material_lots')->where(['id'=>$lotId,'plant_id'=>1])->get()->getRowArray();
        if (!$lot) throw new DomainException('Lot not found.');
        if ($lot['retired_at']!==null || ($lot['expires_on']!==null && $lot['expires_on']<self::today())) throw new Conflict('Retired or expired material cannot be released.');
        if ($this->db->table('corrective_actions')->where('lot_id',$lotId)->where('status !=','verified')->countAllResults()) throw new Conflict('Verify all corrective actions for this lot before release.');
        // A passing inspection or ordinary release must never bypass an unresolved recall.
        if($this->db->table('recall_lot_holds h')->join('recall_cases c','c.id=h.recall_id')->where('h.lot_id',$lotId)->where('c.status !=','closed')->countAllResults())throw new Conflict('Material is restricted by an unresolved recall investigation.');
        $spec=$this->currentSpecification((int)$lot['material_id']);
        if (!$spec) return;
        $inspection=$this->db->table('quality_inspections')->where(['lot_id'=>$lotId,'specification_id'=>$spec['id']])->orderBy('sequence_id','DESC')->get(1)->getRowArray();
        if (!$inspection || !(bool)$inspection['passed']) throw new Conflict('A passing inspection against the current specification is required before release.');
    }

    public function publish(object $user,array $data): array
    {
        Access::require($user,'ppm.specify');
        $material=(int)($data['material_id']??0);
        $row=[
            'material_id'=>$material,'document_number'=>Values::text($data['document_number']??null,40),
            'document_revision'=>Values::text($data['document_revision']??null,30),
            'title'=>Values::text($data['title']??null,180),'effective_on'=>Values::date($data['effective_on']??null),
            'description'=>Values::text($data['description']??null,12000),
            'criteria_json'=>Values::json(Specification::criteria($data['criteria']??null)),
            'created_by'=>$user->id,
        ];
        return Transaction::run($this->db,function()use($user,$row,$data,$material){
            Transaction::graphLock($this->db);
            if (!$this->db->table('materials')->where(['id'=>$material,'active'=>1])->countAllResults()) throw new DomainException('Select an active material or finished product.');
            $revision=(int)($this->db->table('quality_specifications')->selectMax('revision')->where('material_id',$material)->get()->getRowArray()['revision']??0);
            if (isset($data['expected_revision']) && (int)$data['expected_revision']!==$revision) throw new Conflict('The specification changed. Reload before publishing a new revision.');
            $row['revision']=$revision+1;
            $this->db->table('quality_specifications')->insert($row);
            $id=(int)$this->db->insertID();
            Transaction::audit($this->db,(int)$user->id,'specification.publish',(string)$id,['material_id'=>$material,'revision'=>$row['revision'],'effective_on'=>$row['effective_on']]);
            return ['id'=>$id,'revision'=>$row['revision']];
        });
    }

    public function inspect(object $user,array $data): array
    {
        Access::require($user,'ppm.qa');
        $id=Values::uuid((string)($data['operation_id']??''));
        $lotId=Values::uuid((string)($data['lot_id']??''));
        $notes=Values::text($data['notes']??null,2000);
        $desired=$data['disposition']??'held';
        if (!in_array($desired,['held','pending','released','rejected'],true)) throw new DomainException('Choose a valid lot disposition.');
        $hash=Values::fingerprint($data);
        return Transaction::run($this->db,function()use($user,$id,$lotId,$notes,$desired,$hash,$data){
            Transaction::graphLock($this->db);
            $previous=$this->db->table('quality_inspections')->where('id',$id)->get()->getRowArray();
            if ($previous) {
                if ((int)$previous['inspected_by']!==(int)$user->id || !hash_equals($previous['request_hash'],$hash)) throw new Conflict('Inspection operation ID was already used.');
                return ['id'=>$id,'passed'=>(bool)$previous['passed'],'disposition'=>$previous['disposition']];
            }
            $lot=$this->db->query('SELECT * FROM material_lots WHERE id=? AND plant_id=1 FOR UPDATE',[$lotId])->getRowArray();
            if (!$lot || $lot['retired_at']!==null) throw new DomainException('Select an active material lot.');
            $spec=$this->currentSpecification((int)$lot['material_id']);
            if (!$spec) throw new DomainException('Publish an effective quality specification for this material first.');
            if ((int)($data['specification_id']??0)!==(int)$spec['id']) throw new Conflict('The current specification changed. Reload the inspection before submitting.');
            $evaluation=Specification::evaluate($spec['criteria'],$data['measurements']??null);
            // A failed check always quarantines the lot, regardless of the requested disposition.
            $status=$evaluation['passed']?$desired:'held';
            $this->db->table('quality_inspections')->insert([
                'id'=>$id,'lot_id'=>$lotId,'specification_id'=>$spec['id'],'request_hash'=>$hash,'inspected_by'=>$user->id,
                'measurements_json'=>Values::json($evaluation['measurements']),'results_json'=>Values::json($evaluation['results']),
                'passed'=>$evaluation['passed'],'disposition'=>$status,'notes'=>$notes,
            ]);
            if ($status==='released') $this->assertReleaseAllowed($lotId);
            $this->changeStatus($user,$lot,$status,'Inspection '.$id.': '.$notes);
            Transaction::audit($this->db,(int)$user->id,'quality.inspect',$id,['lot_id'=>$lotId,'specification_id'=>$spec['id'],'passed'=>$evaluation['passed'],'disposition'=>$status]);
            return ['id'=>$id,'passed'=>$evaluation['passed'],'disposition'=>$status];
        });
    }

    public function createAction(object $user,array $data): array
    {
        Access::require($user,'ppm.qa');
        $id=Values::uuid((string)($data['id']??''));
        $lotId=Values::uuid((string)($data['lot_id']??''));
        $inspection=empty($data['inspection_id'])?null:Values::uuid((string)$data['inspection_id']);
        $row=['id'=>$id,'lot_id'=>$lotId,'inspection_id'=>$inspection,'title'=>Values::text($data['title']??null,180),
            'description'=>Values::text($data['description']??null,6000),'assigned_to'=>(int)($data['assigned_to']??0),
            'due_on'=>Values::date($data['due_on']??null),'created_by'=>$user->id];
        return Transaction::run($this->db,function()use($user,$id,$lotId,$inspection,$row){
            Transaction::graphLock($this->db);
            if ($this->db->table('corrective_actions')->where('id',$id)->countAllResults()) throw new Conflict('This corrective action was already created.');
            $lot=$this->db->table('material_lots')->where(['id'=>$lotId,'plant_id'=>1])->get()->getRowArray();
            if (!$lot || $lot['retired_at']!==null) throw new DomainException('Select an active lot.');
            $this->assignee((int)$row['assigned_to']);
            if ($inspection && !$this->db->table('quality_inspections')->where(['id'=>$inspection,'lot_id'=>$lotId])->countAllResults()) throw new DomainException('The inspection does not belong to this lot.');
            $this->db->table('corrective_actions')->insert($row);
            $this->history($user,$id,null,'open',$row['description'],$row);
            $this->changeStatus($user,$lot,'held','Corrective action opened: '.$row['title']);
            Transaction::audit($this->db,(int)$user->id,'corrective_action.open',$id,['lot_id'=>$lotId,'assigned_to'=>$row['assigned_to'],'due_on'=>$row['due_on']]);
            return ['id'=>$id,'version'=>1,'status'=>'open'];
        });
    }

    public function updateAction(object $user,string $id,array $data): array
    {
        Access::require($user,'ppm.corrective');
        $id=Values::uuid($id); $version=(int)($data['version']??0);
        $next=$data['status']??''; $remarks=Values::text($data['remarks']??null,6000);
        return Transaction::run($this->db,function()use($user,$id,$data,$version,$next,$remarks){
            Transaction::graphLock($this->db);
            $row=$this->db->query('SELECT * FROM corrective_actions WHERE id=? FOR UPDATE',[$id])->getRowArray();
            if (!$row) throw new DomainException('Corrective action not found.');
            if (!$user->can('ppm.qa') && (int)$row['assigned_to']!==(int)$user->id) throw new Forbidden('Only the assigned person or QA may update this action.');
            if ((int)$row['version']!==$version) throw new Conflict('This action changed. Reload before updating.');
            $allowed=['open'=>['in_progress'],'in_progress'=>['resolved'],'resolved'=>['in_progress','verified'],'verified'=>[]];
            if (!in_array($next,$allowed[$row['status']],true)) throw new Conflict('Choose the next valid corrective action state.');
            if ($next==='verified') Access::require($user,'ppm.qa');
            if ($next==='verified' && ((int)$row['assigned_to']===(int)$user->id || (int)($row['resolved_by']??0)===(int)$user->id)) throw new Forbidden('Another quality officer must independently verify this corrective action.');
            $changes=['status'=>$next,'version'=>$version+1,'updated_at'=>gmdate('Y-m-d H:i:s')];
            if ($next==='resolved') $changes+=['resolution'=>$remarks,'resolved_by'=>$user->id,'resolved_at'=>gmdate('Y-m-d H:i:s')];
            if ($next==='in_progress' && $row['status']==='resolved') $changes+=['resolution'=>null,'resolved_by'=>null,'resolved_at'=>null];
            if ($next==='verified') $changes+=['verified_by'=>$user->id,'verified_at'=>gmdate('Y-m-d H:i:s')];
            $this->db->table('corrective_actions')->where('id',$id)->update($changes);
            $this->history($user,$id,$row['status'],$next,$remarks,array_merge($row,$changes));
            Transaction::audit($this->db,(int)$user->id,'corrective_action.'.$next,$id,['version'=>$version+1]);
            return ['id'=>$id,'version'=>$version+1,'status'=>$next];
        });
    }

    private function assignee(int $id): void
    {
        $u=auth()->getProvider()->findById($id);
        if (!$u || $u->isBanned() || !(bool)$u->active || !$u->can('ppm.corrective')) throw new DomainException('Choose an active person who can work on corrective actions.');
    }

    private function changeStatus(object $user,array $lot,string $status,string $reason): void
    {
        $this->db->table('material_lots')->where('id',$lot['id'])->update(['quality_status'=>$status]);
        $this->db->table('quality_checks')->insert(['lot_id'=>$lot['id'],'user_id'=>$user->id,'previous_status'=>$lot['quality_status'],'new_status'=>$status,'reason'=>$reason]);
        $this->db->query('UPDATE plants SET graph_revision=graph_revision+1 WHERE id=1');
    }

    private function history(object $user,string $id,?string $previous,string $next,string $remarks,array $snapshot): void
    {
        $this->db->table('corrective_action_history')->insert(['action_id'=>$id,'actor_id'=>$user->id,'previous_status'=>$previous,'new_status'=>$next,'remarks'=>$remarks,'snapshot_json'=>Values::json($snapshot)]);
    }

    public function overview(object $user,?string $lotId=null): array
    {
        Access::require($user,'ppm.corrective');
        $canQa=$user->can('ppm.qa');
        $data=['canQa'=>$canQa,'canSpecify'=>$user->can('ppm.specify'),'selectedLot'=>null,'currentSpecification'=>null,'inspections'=>[],'history'=>[]];
        $data['materials']=$canQa?$this->db->table('materials')->where('active',1)->orderBy('name')->get()->getResultArray():[];
        $data['specifications']=$canQa?$this->db->table('quality_specifications s')->select('s.*,m.name AS material')->join('materials m','m.id=s.material_id')->orderBy('s.id','DESC')->limit(500)->get()->getResultArray():[];
        $data['specificationRevisions']=$canQa?$this->db->table('quality_specifications')->select('material_id,MAX(revision) AS revision',false)->groupBy('material_id')->get()->getResultArray():[];
        // Selectors fetch bounded pages through the common reference endpoint.
        $data['lots']=[];
        $actions=$this->db->table('corrective_actions a')->select('a.*,l.code,u.username AS assignee')->join('material_lots l','l.id=a.lot_id')->join('users u','u.id=a.assigned_to');
        if (!$canQa) $actions->where('a.assigned_to',$user->id);
        if ($lotId) {
            $lotId=Values::uuid($lotId);
            if (!$canQa && !$this->db->table('corrective_actions')->where(['lot_id'=>$lotId,'assigned_to'=>$user->id])->countAllResults()) throw new Forbidden('This lot has no action assigned to you.');
            $data['selectedLot']=$this->db->table('material_lots l')->select('l.*,m.name AS material,m.unit')->join('materials m','m.id=l.material_id')->where(['l.id'=>$lotId,'l.plant_id'=>1])->get()->getRowArray();
            if (!$data['selectedLot']) throw new DomainException('Lot not found.');
            if ($canQa) $data['lots'][]=$data['selectedLot'];
            $data['currentSpecification']=$this->currentSpecification((int)$data['selectedLot']['material_id']);
            $actions->where('a.lot_id',$lotId);
            if ($canQa) $data['inspections']=$this->db->table('quality_inspections i')->select('i.*,s.document_number,s.document_revision,s.revision,u.username AS inspector')->join('quality_specifications s','s.id=i.specification_id')->join('users u','u.id=i.inspected_by','left')->where('i.lot_id',$lotId)->orderBy('i.sequence_id','DESC')->limit(200)->get()->getResultArray();
        }
        $data['actions']=$actions->orderBy('a.created_at','DESC')->limit(1000)->get()->getResultArray();
        if ($data['actions']) $data['history']=$this->db->table('corrective_action_history h')->select('h.*,u.username AS actor')->join('users u','u.id=h.actor_id','left')->whereIn('h.action_id',array_column($data['actions'],'id'))->orderBy('h.id','DESC')->limit(1000)->get()->getResultArray();
        $data['people']=[];
        if ($canQa) foreach (auth()->getProvider()->withGroups()->withPermissions()->where('active',1)->findAll(1000) as $person) {
            if (!$person->isBanned() && $person->can('ppm.corrective')) $data['people'][]=['id'=>$person->id,'username'=>$person->username];
        }
        return $data;
    }
}
