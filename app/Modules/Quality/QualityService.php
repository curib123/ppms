<?php
declare(strict_types=1);
namespace App\Modules\Quality;

use App\Modules\Core\{Access,Conflict,Forbidden,Transaction,Values};
use DomainException;

/**
 * Quality assurance is optional and independent of production posting.
 *
 * Two different things are kept apart on purpose:
 *  - the inspection status of a lot (not inspected, pending, passed, failed), which is derived from
 *    its recorded inspections and never blocks anything; and
 *  - the enforceable quality state (available, held, rejected), which production consumption
 *    honours. Only an explicit QA hold, a failed inspection that resulted in a hold, or a rejection
 *    stops a lot being used. A lot that was never inspected is never treated as passed.
 */
final class QualityService
{
    public const HOLDS = ['held','rejected'];
    public const RESULTS = ['pending','passed','failed'];
    public const ACTION_STATUSES = ['open','in_progress','resolved','verified'];

    public function __construct(private $db) {}

    public static function today(): string
    {
        return (new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
    }

    /** Enforceable state: available (pending/released), held or rejected. */
    public static function availability(array $lot): string
    {
        return match($lot['quality_status']){'rejected'=>'rejected','held'=>'held',default=>'available'};
    }

    /**
     * The one rule production uses before consuming a lot. Missing or pending inspections are not a
     * reason to refuse; holds, rejections, retired lots and expired lots are.
     */
    public static function assertUsable(array $lot,string $onDate): void
    {
        $code=(string)($lot['code']??'');
        if ($lot['retired_at']!==null) throw new Conflict('Lot '.$code.' was retired and cannot be used.');
        if ($lot['quality_status']==='rejected') throw new Conflict('Lot '.$code.' is rejected and cannot be used.');
        if ($lot['quality_status']==='held') throw new Conflict('Lot '.$code.' is on quality hold and cannot be used until QA releases it.');
        if ($lot['expires_on']!==null && $lot['expires_on']<max(self::today(),$onDate)) throw new Conflict('Lot '.$code.' is expired and cannot be used.');
    }

    public function currentSpecification(int $materialId): ?array
    {
        $spec=$this->db->table('quality_specifications')->where('material_id',$materialId)->where('effective_on <=',self::today())->orderBy('revision','DESC')->get(1)->getRowArray();
        if ($spec) $spec['criteria']=Values::decode($spec['criteria_json']);
        return $spec;
    }

    // ---------------------------------------------------------------- specifications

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

    private function requireSpecificationAccess(object $user): void
    {
        if (!$user->can('ppm.qa') && !$user->can('ppm.specify')) throw new Forbidden('Permission denied.');
        Access::require($user,'ppm.read');
    }

    /** Status of a revision relative to its material: current, scheduled (future effective date) or superseded. */
    private function specificationStatusSql(): string
    {
        $today=$this->db->escape(self::today());
        return "CASE WHEN s.effective_on>$today THEN 'scheduled' WHEN s.id=(SELECT s2.id FROM quality_specifications s2 WHERE s2.material_id=s.material_id AND s2.effective_on<=$today ORDER BY s2.revision DESC LIMIT 1) THEN 'current' ELSE 'superseded' END";
    }

    public function specificationGrid(object $user,array $p): array
    {
        $this->requireSpecificationAccess($user);
        $status=$this->specificationStatusSql();
        $q=$this->db->table('quality_specifications s')
            ->select("s.id,s.material_id,s.revision,s.document_number,s.document_revision,s.title,s.effective_on,s.created_at,m.name AS material,m.code AS material_code,m.unit,JSON_LENGTH(s.criteria_json) AS checks,u.username AS author,$status AS status",false)
            ->join('materials m','m.id=s.material_id')->join('users u','u.id=s.created_by','left');
        $total=(clone $q)->countAllResults();
        if (!empty($p['material_id'])) $q->where('s.material_id',(int)$p['material_id']);
        if (!empty($p['status']) && in_array($p['status'],['current','scheduled','superseded'],true)) $q->where("($status)=".$this->db->escape($p['status']),null,false);
        $this->search($q,$p,['m.name','m.code','s.document_number','s.title']);
        return $this->page($q,$p,['m.name','s.document_number','s.revision','s.title','s.effective_on','checks','status'],'s.id',$total,'s.id');
    }

    public function specification(object $user,int $id): array
    {
        $this->requireSpecificationAccess($user);
        $spec=$this->db->table('quality_specifications s')->select('s.*,m.name AS material,m.code AS material_code,m.unit,u.username AS author')->join('materials m','m.id=s.material_id')->join('users u','u.id=s.created_by','left')->where('s.id',$id)->get()->getRowArray();
        if (!$spec) throw new DomainException('Specification not found.');
        $spec['criteria']=Values::decode($spec['criteria_json']);unset($spec['criteria_json']);
        $current=$this->currentSpecification((int)$spec['material_id']);
        $spec['status']=$spec['effective_on']>self::today()?'scheduled':((int)($current['id']??0)===(int)$spec['id']?'current':'superseded');
        $spec['revisions']=$this->db->table('quality_specifications s')->select('s.id,s.revision,s.document_number,s.document_revision,s.title,s.effective_on,s.created_at,u.username AS author')->join('users u','u.id=s.created_by','left')->where('s.material_id',$spec['material_id'])->orderBy('s.revision','DESC')->limit(200)->get()->getResultArray();
        return $spec;
    }

    // ---------------------------------------------------------------- inspections

    /** Lots QA can inspect, with the latest inspection result. Uninspected lots are "not_inspected". */
    private function lotQuery()
    {
        $latest='(SELECT MAX(x.sequence_id) FROM quality_inspections x WHERE x.lot_id=l.id)';
        return $this->db->table('material_lots l')
            ->select("l.id,l.code,l.quality_status,l.expires_on,l.created_at,m.name AS material,m.code AS material_code,m.unit,b.quantity,r.id AS record_id,r.production_date,t.document_number,t.title AS form_title,i.id AS inspection_id,i.created_at AS inspected_at,u.username AS inspector,COALESCE(i.result,'not_inspected') AS inspection_status",false)
            ->join('materials m','m.id=l.material_id')->join('inventory_balances b','b.lot_id=l.id','left')
            ->join('production_event_outputs o','o.lot_id=l.id','left')->join('production_events e','e.id=o.event_id','left')
            ->join('form_records r','r.id=e.record_id','left')->join('form_versions v','v.id=r.form_version_id','left')->join('form_templates t','t.id=v.template_id','left')
            ->join('quality_inspections i','i.sequence_id='.$latest,'left',false)->join('users u','u.id=i.inspected_by','left')
            ->where('l.plant_id',1)->where('l.retired_at',null);
    }

    public function inspectionGrid(object $user,array $p): array
    {
        Access::require($user,'ppm.qa');
        $q=$this->lotQuery();
        $total=(clone $q)->countAllResults();
        if (!empty($p['inspection_status']) && in_array($p['inspection_status'],['not_inspected','pending','passed','failed'],true)) {
            $p['inspection_status']==='not_inspected'?$q->where('i.sequence_id IS NULL',null,false):$q->where('i.result',$p['inspection_status']);
        }
        if (!empty($p['availability'])) {
            match($p['availability']){'available'=>$q->whereIn('l.quality_status',['pending','released']),'held'=>$q->where('l.quality_status','held'),'rejected'=>$q->where('l.quality_status','rejected'),default=>null};
        }
        if (!empty($p['material_id'])) $q->where('l.material_id',(int)$p['material_id']);
        if (!empty($p['record_id'])) $q->where('r.id',Values::uuid((string)$p['record_id']));
        foreach (['from'=>'>=','to'=>'<='] as $key=>$operator) if (!empty($p[$key])) $q->where('r.production_date '.$operator,Values::date($p[$key]));
        $this->search($q,$p,['l.code','m.name','m.code','t.document_number','l.supplier_code']);
        $result=$this->page($q,$p,['l.code','m.name','r.production_date','b.quantity','l.quality_status','inspection_status'],'l.created_at',$total,'l.id');
        foreach ($result['data'] as &$row) $row['availability']=self::availability($row);
        unset($row);
        return $result;
    }

    /** Everything QA needs to inspect a lot, retrieved from its production record rather than retyped. */
    public function lotDetail(object $user,string $lotId): array
    {
        Access::require($user,'ppm.qa');
        $lotId=Values::uuid($lotId);
        $lot=$this->lotQuery()->where('l.id',$lotId)->get()->getRowArray();
        if (!$lot) {
            // Retired lots stay readable so that their history is not lost.
            $lot=$this->db->table('material_lots l')->select('l.id,l.code,l.quality_status,l.expires_on,l.retired_at,l.created_at,m.name AS material,m.code AS material_code,m.unit,b.quantity')->join('materials m','m.id=l.material_id')->join('inventory_balances b','b.lot_id=l.id','left')->where(['l.id'=>$lotId,'l.plant_id'=>1])->get()->getRowArray();
            if (!$lot) throw new DomainException('Lot not found.');
            $lot+=['record_id'=>null,'production_date'=>null,'document_number'=>null,'form_title'=>null,'inspection_id'=>null,'inspected_at'=>null,'inspector'=>null,'inspection_status'=>'not_inspected'];
            $latest=$this->db->table('quality_inspections')->where('lot_id',$lotId)->orderBy('sequence_id','DESC')->get(1)->getRowArray();
            if ($latest) $lot['inspection_status']=$latest['result'];
        }
        $full=$this->db->table('material_lots')->select('material_id,supplier_code,supplier_id,retired_at')->where('id',$lotId)->get()->getRowArray();
        $lot['availability']=self::availability($lot);
        $lot['retired']=$full['retired_at']!==null;
        $lot['supplier_code']=$full['supplier_code'];
        $lot['supplier']=$full['supplier_id']?($this->db->table('suppliers')->select('name')->where('id',$full['supplier_id'])->get()->getRowArray()['name']??null):null;
        $produced=$this->db->table('production_event_outputs')->selectSum('quantity','quantity')->where('lot_id',$lotId)->get()->getRowArray()['quantity']??null;
        $consumed=$this->db->table('production_event_inputs')->selectSum('quantity','quantity')->where('lot_id',$lotId)->get()->getRowArray()['quantity']??'0';
        $spec=$this->currentSpecification((int)$full['material_id']);
        return [
            'lot'=>$lot,
            'quantities'=>['produced'=>$produced,'consumed'=>bcadd((string)$consumed,'0',6),'remaining'=>$lot['quantity']],
            'specification'=>$spec?['id'=>(int)$spec['id'],'revision'=>(int)$spec['revision'],'document_number'=>$spec['document_number'],'document_revision'=>$spec['document_revision'],'title'=>$spec['title'],'effective_on'=>$spec['effective_on'],'criteria'=>$spec['criteria']]:null,
            'inspections'=>$this->db->table('quality_inspections i')->select('i.id,i.sequence_id,i.result,i.passed,i.disposition,i.notes,i.findings,i.created_at,i.measurements_json,i.results_json,i.specification_id,s.document_number,s.document_revision,s.revision AS specification_revision,u.username AS inspector')->join('quality_specifications s','s.id=i.specification_id','left')->join('users u','u.id=i.inspected_by','left')->where('i.lot_id',$lotId)->orderBy('i.sequence_id','DESC')->limit(200)->get()->getResultArray(),
            'holds'=>$this->db->table('quality_checks c')->select('c.id,c.previous_status,c.new_status,c.reason,c.created_at,u.username AS actor')->join('users u','u.id=c.user_id','left')->where('c.lot_id',$lotId)->orderBy('c.id','DESC')->limit(200)->get()->getResultArray(),
            'actions'=>$this->db->table('corrective_actions a')->select('a.id,a.title,a.status,a.due_on,u.username AS assignee')->join('users u','u.id=a.assigned_to','left')->where('a.lot_id',$lotId)->orderBy('a.created_at','DESC')->limit(100)->get()->getResultArray(),
        ];
    }

    public function inspect(object $user,array $data): array
    {
        Access::require($user,'ppm.qa');
        $id=Values::uuid((string)($data['operation_id']??''));
        $lotId=Values::uuid((string)($data['lot_id']??''));
        $requested=(string)($data['result']??'');
        if (!in_array($requested,self::RESULTS,true)) throw new DomainException('Choose the inspection result: passed, failed or pending.');
        $notes=self::optionalText($data['notes']??null,2000);
        $findings=self::optionalText($data['findings']??null,4000);
        $disposition=(string)($data['disposition']??'keep');
        if (!in_array($disposition,['keep','held','rejected','released'],true)) throw new DomainException('Choose a valid lot disposition.');
        $cascade=self::flag($data['cascade']??false);
        $hash=Values::fingerprint($data);
        return Transaction::run($this->db,function()use($user,$id,$lotId,$requested,$notes,$findings,$disposition,$cascade,$hash,$data){
            Transaction::graphLock($this->db);
            $previous=$this->db->table('quality_inspections')->where('id',$id)->get()->getRowArray();
            if ($previous) {
                if ((int)$previous['inspected_by']!==(int)$user->id || !hash_equals($previous['request_hash'],$hash)) throw new Conflict('Inspection operation ID was already used.');
                return ['id'=>$id,'result'=>$previous['result'],'passed'=>(bool)$previous['passed'],'disposition'=>$previous['disposition']];
            }
            $lot=$this->db->query('SELECT * FROM material_lots WHERE id=? AND plant_id=1 FOR UPDATE',[$lotId])->getRowArray();
            if (!$lot || $lot['retired_at']!==null) throw new DomainException('Select an active material lot.');
            $specification=null;$measurements=[];$results=[];$result=$requested;$measuredFailure=false;
            if (($data['specification_id']??'')!=='') {
                $specification=$this->currentSpecification((int)$lot['material_id']);
                if (!$specification || (int)$specification['id']!==(int)$data['specification_id']) throw new Conflict('The current specification changed. Reload the inspection before submitting.');
                if ($requested!=='pending') {
                    // Limits are compared by the server; a client cannot record a pass for a value outside them.
                    $evaluation=Specification::evaluate($specification['criteria'],$data['measurements']??null);
                    $measurements=$evaluation['measurements'];$results=$evaluation['results'];
                    if (!$evaluation['passed']) {$result='failed';$measuredFailure=true;}
                }
            }
            if ($result==='failed' && !$measuredFailure && $findings==='' && $notes==='') throw new DomainException('Describe what failed in the findings or remarks.');
            $target=$lot['quality_status'];
            if ($result==='failed') {
                // A failed inspection always results in a hold, and never relaxes a rejection.
                $target=($disposition==='rejected'||$lot['quality_status']==='rejected')?'rejected':'held';
            } elseif ($disposition==='released') {
                if ($result!=='passed') throw new DomainException('Only a passing inspection can release a lot from hold.');
                $target='released';
            } elseif (in_array($disposition,self::HOLDS,true)) {
                $target=$disposition;
            }
            $this->db->table('quality_inspections')->insert([
                'id'=>$id,'lot_id'=>$lotId,'specification_id'=>$specification?$specification['id']:null,'request_hash'=>$hash,'inspected_by'=>$user->id,
                'measurements_json'=>Values::json($measurements?:new \stdClass()),'results_json'=>Values::json($results),
                'passed'=>$result==='passed','result'=>$result,'disposition'=>$target,'notes'=>$notes,'findings'=>$findings===''?null:$findings,
            ]);
            if ($target==='released' && $lot['quality_status']!=='released') $this->assertLiftAllowed($lot,$lotId);
            $cascaded=0;
            if ($target!==$lot['quality_status']) $cascaded=$this->changeStatus($user,$lot,$target,'Inspection '.$id.' '.$result.': '.($findings!==''?$findings:($notes!==''?$notes:'recorded')),$cascade&&in_array($target,self::HOLDS,true));
            Transaction::audit($this->db,(int)$user->id,'quality.inspect',$id,['lot_id'=>$lotId,'specification_id'=>$specification['id']??null,'result'=>$result,'disposition'=>$target,'cascaded'=>$cascaded]);
            return ['id'=>$id,'result'=>$result,'passed'=>$result==='passed','disposition'=>$target];
        });
    }

    /**
     * An explicit QA decision on a lot, independent of any inspection: hold, reject, or release from
     * hold. Holds and rejections are enforced by production consumption until QA lifts them.
     */
    public function setStatus(object $user,string $lotId,array $data): array
    {
        Access::require($user,'ppm.qa');
        $lotId=Values::uuid($lotId);
        $status=(string)($data['status']??'');
        if (!in_array($status,['held','rejected','released'],true)) throw new DomainException('Choose hold, reject or release.');
        $reason=Values::text($data['reason']??null,2000);
        $cascade=self::flag($data['cascade']??false);
        $acknowledged=self::flag($data['acknowledge_failed']??false);
        return Transaction::run($this->db,function()use($user,$lotId,$status,$reason,$cascade,$acknowledged){
            Transaction::graphLock($this->db);
            $lot=$this->db->query('SELECT * FROM material_lots WHERE id=? AND plant_id=1 FOR UPDATE',[$lotId])->getRowArray();
            if (!$lot) throw new DomainException('Lot not found.');
            if ($lot['retired_at']!==null) throw new DomainException('Retired lots cannot be held, released or reclassified.');
            if ($lot['quality_status']===$status) throw new DomainException('The lot is already '.($status==='released'?'released':$status).'.');
            if ($status==='released') $this->assertLiftAllowed($lot,$lotId,$acknowledged);
            $cascaded=$this->changeStatus($user,$lot,$status,$reason,$cascade&&in_array($status,self::HOLDS,true));
            Transaction::audit($this->db,(int)$user->id,'quality.'.$status,$lotId,['lot_id'=>$lotId,'reason'=>$reason,'cascaded'=>$cascaded]);
            return ['lot_id'=>$lotId,'status'=>$status,'cascaded'=>$cascaded];
        });
    }

    /** Lifting a hold is a QA decision, but it is never silent: open actions, expiry and a failed result are checked. */
    private function assertLiftAllowed(array $lot,string $lotId,bool $acknowledgedFailure=false): void
    {
        if ($lot['expires_on']!==null && $lot['expires_on']<self::today()) throw new Conflict('Expired material cannot be released.');
        if ($this->db->table('corrective_actions')->where('lot_id',$lotId)->where('status !=','verified')->countAllResults()) throw new Conflict('Verify all corrective actions for this lot before release.');
        $latest=$this->db->table('quality_inspections')->select('result')->where('lot_id',$lotId)->orderBy('sequence_id','DESC')->get(1)->getRowArray();
        if (($latest['result']??null)==='failed' && !$acknowledgedFailure) throw new Conflict('The latest inspection of this lot failed. Record a passing re-inspection, or confirm the release explicitly.');
    }

    /** Applies the new state and, when asked, holds every lot made from this one. Plant lock held by caller. */
    private function changeStatus(object $user,array $lot,string $status,string $reason,bool $cascade=false): int
    {
        $this->setLotStatus($user,$lot['id'],$lot['quality_status'],$status,$reason);
        $count=0;
        if ($cascade) {
            foreach ($this->downstream($lot['id']) as $childId) {
                $child=$this->db->query('SELECT id,code,quality_status,retired_at FROM material_lots WHERE id=? FOR UPDATE',[$childId])->getRowArray();
                if (!$child || $child['retired_at']!==null || in_array($child['quality_status'],self::HOLDS,true)) continue;
                $this->setLotStatus($user,$childId,$child['quality_status'],'held','Made from lot '.$lot['code'].', now '.$status.': '.$reason);
                $count++;
            }
        }
        $this->db->query('UPDATE plants SET graph_revision=graph_revision+1 WHERE id=1');
        return $count;
    }

    private function setLotStatus(object $user,string $lotId,string $previous,string $status,string $reason): void
    {
        $this->db->table('material_lots')->where('id',$lotId)->update(['quality_status'=>$status]);
        $this->db->table('quality_checks')->insert(['lot_id'=>$lotId,'user_id'=>$user->id,'previous_status'=>$previous,'new_status'=>$status,'reason'=>mb_substr($reason,0,2000)]);
    }

    /** Lots produced, directly or indirectly, from this lot. Bounded so a hold cannot lock the plant for long. */
    public function downstream(string $lotId,int $limit=10000): array
    {
        $seen=[$lotId=>true];$queue=[$lotId];$found=[];
        while ($queue) {
            $batch=array_splice($queue,0,500);
            foreach ($this->db->table('lot_trace_edges')->select('child_lot_id')->whereIn('parent_lot_id',$batch)->get()->getResultArray() as $edge) {
                $child=$edge['child_lot_id'];
                if (isset($seen[$child])) continue;
                $seen[$child]=true;$queue[]=$child;$found[]=$child;
                if (count($found)>$limit) throw new Conflict('More than '.number_format($limit).' lots were made from this lot. Hold them in smaller groups or ask an administrator.');
            }
        }
        return $found;
    }

    // ---------------------------------------------------------------- corrective actions

    private function actionQuery(object $user)
    {
        $today=$this->db->escape(self::today());
        $q=$this->db->table('corrective_actions a')
            ->select("a.id,a.title,a.status,a.due_on,a.lot_id,a.record_id,a.inspection_id,a.assigned_to,a.version,a.created_at,a.updated_at,l.code AS lot_code,t.document_number,t.title AS form_title,r.production_date,u.username AS assignee,(a.status<>'verified' AND a.due_on<$today) AS overdue",false)
            ->join('material_lots l','l.id=a.lot_id','left')->join('form_records r','r.id=a.record_id','left')->join('form_versions v','v.id=r.form_version_id','left')->join('form_templates t','t.id=v.template_id','left')
            ->join('users u','u.id=a.assigned_to','left');
        // People who are not quality officers see only the actions assigned to them.
        if (!$user->can('ppm.qa')) $q->where('a.assigned_to',$user->id);
        return $q;
    }

    public function actionGrid(object $user,array $p): array
    {
        Access::require($user,'ppm.corrective');
        $q=$this->actionQuery($user);
        $total=(clone $q)->countAllResults();
        if (!empty($p['status']) && in_array($p['status'],self::ACTION_STATUSES,true)) $q->where('a.status',$p['status']);
        if (!empty($p['assignee']) && $p['assignee']==='me') $q->where('a.assigned_to',$user->id);
        if (!empty($p['overdue'])) $q->where('a.status !=','verified')->where('a.due_on <',self::today());
        if (!empty($p['lot_id'])) $q->where('a.lot_id',Values::uuid((string)$p['lot_id']));
        if (!empty($p['record_id'])) $q->where('a.record_id',Values::uuid((string)$p['record_id']));
        $this->search($q,$p,['a.title','l.code','t.document_number','u.username']);
        return $this->page($q,$p,['a.title','l.code','u.username','a.due_on','a.status','a.updated_at'],'a.created_at',$total,'a.id');
    }

    public function actionDetail(object $user,string $id): array
    {
        Access::require($user,'ppm.corrective');
        $id=Values::uuid($id);
        $action=$this->actionQuery($user)->select('a.description,a.resolution,a.resolved_at,a.verified_at,ru.username AS resolver,vu.username AS verifier,cu.username AS creator')->join('users ru','ru.id=a.resolved_by','left')->join('users vu','vu.id=a.verified_by','left')->join('users cu','cu.id=a.created_by','left')->where('a.id',$id)->get()->getRowArray();
        if (!$action) throw new Forbidden('This corrective action does not exist or is not assigned to you.');
        $lot=null;
        if ($action['lot_id']) {
            $lot=$this->db->table('material_lots l')->select('l.id,l.code,l.quality_status,m.name AS material,m.unit')->join('materials m','m.id=l.material_id')->where('l.id',$action['lot_id'])->get()->getRowArray();
            if ($lot) {
                $lot['availability']=self::availability($lot);
                $latest=$this->db->table('quality_inspections')->select('result')->where('lot_id',$lot['id'])->orderBy('sequence_id','DESC')->get(1)->getRowArray();
                $lot['inspection_status']=$latest['result']??'not_inspected';
            }
        }
        $action['lot']=$lot;
        $action['overdue']=(bool)$action['overdue'];
        $action['history']=$this->db->table('corrective_action_history h')->select('h.id,h.previous_status,h.new_status,h.remarks,h.created_at,u.username AS actor')->join('users u','u.id=h.actor_id','left')->where('h.action_id',$id)->orderBy('h.id','DESC')->limit(500)->get()->getResultArray();
        return $action;
    }

    public function createAction(object $user,array $data): array
    {
        Access::require($user,'ppm.qa');
        $id=Values::uuid((string)($data['id']??''));
        $lotId=empty($data['lot_id'])?null:Values::uuid((string)$data['lot_id']);
        $recordId=empty($data['record_id'])?null:Values::uuid((string)$data['record_id']);
        $inspectionId=empty($data['inspection_id'])?null:Values::uuid((string)$data['inspection_id']);
        if ($lotId===null && $recordId===null && $inspectionId===null) throw new DomainException('Link the corrective action to a production record, a material lot or an inspection.');
        $holdLot=self::flag($data['hold_lot']??false);
        $row=['id'=>$id,'title'=>Values::text($data['title']??null,180),'description'=>Values::text($data['description']??null,6000),
            'assigned_to'=>(int)($data['assigned_to']??0),'due_on'=>Values::date($data['due_on']??null),'created_by'=>$user->id];
        return Transaction::run($this->db,function()use($user,$id,$lotId,$recordId,$inspectionId,$holdLot,$row){
            Transaction::graphLock($this->db);
            if ($this->db->table('corrective_actions')->where('id',$id)->countAllResults()) throw new Conflict('This corrective action was already created.');
            $this->assignee((int)$row['assigned_to']);
            if ($inspectionId!==null) {
                $inspection=$this->db->table('quality_inspections')->select('lot_id')->where('id',$inspectionId)->get()->getRowArray();
                if (!$inspection) throw new DomainException('The inspection was not found.');
                if ($lotId!==null && $inspection['lot_id']!==$lotId) throw new DomainException('The inspection does not belong to this lot.');
                $lotId=$inspection['lot_id'];
            }
            $lot=null;
            if ($lotId!==null) {
                $lot=$this->db->query('SELECT * FROM material_lots WHERE id=? AND plant_id=1 FOR UPDATE',[$lotId])->getRowArray();
                if (!$lot || $lot['retired_at']!==null) throw new DomainException('Select an active lot.');
                if ($recordId===null) {
                    // Link the production record that made the lot, so the action is reachable from the record.
                    $recordId=$this->db->table('production_event_outputs o')->select('e.record_id')->join('production_events e','e.id=o.event_id')->where('o.lot_id',$lotId)->get()->getRowArray()['record_id']??null;
                }
            }
            if ($recordId!==null) {
                $record=$this->db->table('form_records')->select('status,reversed_at')->where('id',$recordId)->get()->getRowArray();
                if (!$record || $record['status']!=='submitted') throw new DomainException('Select a submitted production record.');
            }
            if ($holdLot && !$lot) throw new DomainException('Choose a lot to place on hold.');
            $this->db->table('corrective_actions')->insert($row+['lot_id'=>$lotId,'record_id'=>$recordId,'inspection_id'=>$inspectionId]);
            $this->history($user,$id,null,'open',$row['description'],$row+['lot_id'=>$lotId,'record_id'=>$recordId,'inspection_id'=>$inspectionId]);
            // A hold is a deliberate QA decision made here; an action by itself never blocks production.
            if ($holdLot && $lot && !in_array($lot['quality_status'],self::HOLDS,true)) $this->changeStatus($user,$lot,'held','Corrective action opened: '.$row['title']);
            Transaction::audit($this->db,(int)$user->id,'corrective_action.open',$id,['lot_id'=>$lotId,'record_id'=>$recordId,'inspection_id'=>$inspectionId,'assigned_to'=>$row['assigned_to'],'due_on'=>$row['due_on'],'held'=>$holdLot]);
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

    private function history(object $user,string $id,?string $previous,string $next,string $remarks,array $snapshot): void
    {
        $this->db->table('corrective_action_history')->insert(['action_id'=>$id,'actor_id'=>$user->id,'previous_status'=>$previous,'new_status'=>$next,'remarks'=>$remarks,'snapshot_json'=>Values::json($snapshot)]);
    }

    // ---------------------------------------------------------------- overview

    public function overview(object $user): array
    {
        if (!$user->can('ppm.qa') && !$user->can('ppm.specify') && !$user->can('ppm.corrective')) throw new Forbidden('Permission denied.');
        Access::require($user,'ppm.read');
        $canQa=$user->can('ppm.qa');
        $actions=$this->actionQuery($user);
        $data=['canQa'=>$canQa,'canSpecify'=>$user->can('ppm.specify'),'canCorrective'=>$user->can('ppm.corrective'),'people'=>[],
            'counts'=>[
                'actions_open'=>(clone $actions)->where('a.status !=','verified')->countAllResults(),
                'actions_overdue'=>(clone $actions)->where('a.status !=','verified')->where('a.due_on <',self::today())->countAllResults(),
            ]];
        if ($canQa) {
            $lots=$this->db->table('material_lots l')->where('l.plant_id',1)->where('l.retired_at',null);
            $data['counts']+=[
                'lots_held'=>(clone $lots)->where('l.quality_status','held')->countAllResults(),
                'lots_rejected'=>(clone $lots)->where('l.quality_status','rejected')->countAllResults(),
                'lots_not_inspected'=>(clone $lots)->where('NOT EXISTS (SELECT 1 FROM quality_inspections i WHERE i.lot_id=l.id)',null,false)->countAllResults(),
                'inspections_pending'=>(int)$this->db->query("SELECT COUNT(*) AS n FROM material_lots l JOIN quality_inspections i ON i.sequence_id=(SELECT MAX(x.sequence_id) FROM quality_inspections x WHERE x.lot_id=l.id) WHERE l.plant_id=1 AND l.retired_at IS NULL AND i.result='pending'")->getRowArray()['n'],
            ];
            // A separate model instance: withGroups() would otherwise stay switched on for every later user lookup in this process.
            $directory=model(get_class(auth()->getProvider()),false);
            foreach ($directory->withGroups()->withPermissions()->where('active',1)->findAll(1000) as $person) {
                if (!$person->isBanned() && $person->can('ppm.corrective')) $data['people'][]=['id'=>$person->id,'username'=>$person->username];
            }
        }
        return $data;
    }

    // ---------------------------------------------------------------- helpers

    private static function optionalText(mixed $value,int $limit): string
    {
        if ($value===null || $value==='') return '';
        if (!is_string($value) || mb_strlen($value)>$limit) throw new DomainException('Text is too long.');
        return trim($value);
    }

    private static function flag(mixed $value): bool
    {
        return filter_var($value,FILTER_VALIDATE_BOOLEAN);
    }

    private function search($q,array $p,array $columns): void
    {
        $search=mb_substr(trim((string)($p['search']['value']??'')),0,100);
        if ($search==='') return;
        $q->groupStart();
        foreach ($columns as $i=>$column) $i===0?$q->like($column,$search):$q->orLike($column,$search);
        $q->groupEnd();
    }

    /** One server-side page in the shape the shared table component expects. */
    private function page($q,array $p,array $sortable,string $defaultSort,int $total,string $tieBreak): array
    {
        $filtered=(clone $q)->countAllResults();
        $column=$sortable[(int)($p['order'][0]['column']??-1)]??null;
        $direction=($p['order'][0]['dir']??'desc')==='asc'?'ASC':'DESC';
        $start=max(0,(int)($p['start']??0));$length=min(100,max(1,(int)($p['length']??25)));
        // Sort keys come only from the fixed lists above, never from the request.
        $q->orderBy($column??$defaultSort,$column?$direction:'DESC');
        $data=$q->orderBy($tieBreak,'ASC')->limit($length,$start)->get()->getResultArray();
        return ['draw'=>max(0,(int)($p['draw']??0)),'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$data];
    }
}
