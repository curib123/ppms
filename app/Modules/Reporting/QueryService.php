<?php
declare(strict_types=1);
namespace App\Modules\Reporting;
use App\Modules\Core\{Access,Values};
use App\Modules\Inventory\LotState;
use App\Modules\Production\ReviewWorkflowService;
use Config\AuthGroups;
use DomainException;

final class QueryService
{
    public function __construct(private $db){}
    private function scope($q,object $user,string $column,string $permission = 'ppm.read'): void
    {
        if(!Access::allDepartments($user,$permission))$q->whereIn($column,$this->db->table('department_members')->select('department_id')->where('user_id',$user->id));
    }
    public function records(object $user)
    {
        Access::require($user,'ppm.read');
        $q=$this->db->table('form_records r')->select("r.id,r.production_date,CASE WHEN r.reversed_at IS NOT NULL THEN 'reversed' ELSE r.status END AS status,r.version,r.user_id,t.title,t.document_number,v.revision",false)
            ->join('form_versions v','v.id=r.form_version_id')->join('form_templates t','t.id=v.template_id');
        $this->scope($q,$user,'t.department_id');
        if(!$user->can('ppm.configure'))$q->groupStart()->where('r.status','submitted')->orWhere('r.user_id',$user->id)->groupEnd();
        return $q;
    }
    public function templates(object $user,bool $all=false,string $permission='ppm.read'): array
    {
        Access::require($user,'ppm.read');
        Access::require($user,$permission);
        $q=$this->db->table('form_versions v')->select('v.id,v.revision,v.status,v.review_enabled,t.title,t.template_key,t.document_number,t.department_id,d.name AS department')
            ->join('form_templates t','t.id=v.template_id')->join('departments d','d.id=t.department_id');
        $this->scope($q,$user,'t.department_id');
        if ($permission !== 'ppm.read') $this->scope($q,$user,'t.department_id',$permission);
        if(!$all||!$user->can('ppm.configure')){
            $q->where(['v.status'=>'published','t.active'=>1,'d.active'=>1])
                ->where('v.revision = (SELECT MAX(v2.revision) FROM form_versions v2 WHERE v2.template_id=v.template_id AND v2.status="published")',null,false);
        }
        return $q->orderBy('t.document_number')->orderBy('v.revision','DESC')->limit(1000)->get()->getResultArray();
    }
    /** Lots as they were made and used in production records. The remaining balance and the producing record are derived, never typed in. */
    public function lots(object $user)
    {
        Access::require($user,'ppm.read');
        return $this->db->table('material_lots l')->select("l.id,l.code,l.supplier_code,l.expires_on,l.quality_status,l.created_at,m.name AS material,m.unit,b.quantity,r.id AS record_id,r.production_date,t.document_number",false)
            ->join('materials m','m.id=l.material_id')->join('inventory_balances b','b.lot_id=l.id')
            ->join('production_event_outputs o','o.lot_id=l.id','left')->join('production_events e','e.id=o.event_id','left')->join('form_records r','r.id=e.record_id','left')->join('form_versions v','v.id=r.form_version_id','left')->join('form_templates t','t.id=v.template_id','left')
            ->where('l.plant_id',1);
    }
    /** One lot with its balances, source record and availability, for any authorized reader. */
    public function lot(object $user,string $id): array
    {
        Access::require($user, AuthGroups::TRACEABILITY);
        $lot=$this->lots($user)->select('l.retired_at,m.code AS material_code')->where('l.id',Values::uuid($id))->get()->getRowArray()??throw new DomainException('Unknown lot.');
        $lot['availability']=LotState::availability($lot);
        $lot['produced']=$this->db->table('production_event_outputs')->selectSum('quantity','quantity')->where('lot_id',$lot['id'])->get()->getRowArray()['quantity']??null;
        $lot['consumed']=bcadd((string)($this->db->table('production_event_inputs')->selectSum('quantity','quantity')->where('lot_id',$lot['id'])->get()->getRowArray()['quantity']??'0'),'0',6);
        $lot['locations']=$this->db->table('location_balances b')->select('b.location_id,s.name,b.quantity')->join('storage_locations s','s.id=b.location_id')->where('b.lot_id',$lot['id'])->get()->getResultArray();
        return $lot;
    }
    public function grid(object $user,string $kind,array $p): array
    {
        if ($kind === 'lots') Access::require($user, AuthGroups::TRACEABILITY);
        $q=match($kind){'records'=>$this->records($user),'lots'=>$this->lots($user),default=>throw new DomainException('Unknown grid.')};
        $columns=$kind==='records'?['t.document_number','t.title','r.production_date','r.status','r.id']:['l.code','m.name','t.document_number','b.quantity','l.quality_status','l.expires_on'];
        $textColumns=$kind==='records'?['t.document_number','t.title','r.production_date','r.status','r.id']:['l.code','m.name','l.supplier_code','t.document_number'];
        $total=(clone $q)->countAllResults();
        if($kind==='records'){
            if(!empty($p['department_id']))$q->where('t.department_id',(int)$p['department_id']);
            if(!empty($p['status'])){
                if($p['status']==='reversed')$q->where('r.reversed_at IS NOT NULL',null,false);
                elseif(in_array($p['status'],['draft','submitted'],true))$q->where('r.status',$p['status'])->where('r.reversed_at',null);
            }
            foreach(['from'=>'>=','to'=>'<='] as $key=>$op)if(!empty($p[$key]))$q->where('r.production_date '.$op,Values::date($p[$key]));
        }else{
            if(!empty($p['quality_status'])&&in_array($p['quality_status'],['pending','released','held','rejected'],true))$q->where('l.quality_status',$p['quality_status']);
            if(!empty($p['availability'])){
                if($p['availability']==='available')$q->whereIn('l.quality_status',['pending','released']);
                elseif(in_array($p['availability'],['held','rejected'],true))$q->where('l.quality_status',$p['availability']);
            }
            if(!empty($p['material_id']))$q->where('l.material_id',(int)$p['material_id']);
            if(!empty($p['available_only']))$q->where('b.quantity >',0)->where('l.retired_at',null);
        }
        $search=$p['search']['value']??'';
        if(is_string($search)&&$search!==''){
            $q->groupStart();foreach($textColumns as $i=>$col){$i===0?$q->like($col,mb_substr($search,0,160)):$q->orLike($col,mb_substr($search,0,160));}$q->groupEnd();
        }
        $filtered=(clone $q)->countAllResults();
        $sort=(int)($p['order'][0]['column']??0);
        $dir=($p['order'][0]['dir']??'asc')==='desc'?'DESC':'ASC';
        $start=max(0,(int)($p['start']??0));$length=min(100,max(1,(int)($p['length']??25)));
        $data=$q->orderBy($columns[$sort]??$columns[0],$dir)->orderBy($kind==='records'?'r.id':'l.id')->limit($length,$start)->get()->getResultArray();
        if($kind==='lots')foreach($data as &$lotRow)$lotRow['availability']=LotState::availability($lotRow);
        unset($lotRow);
        return ['draw'=>max(0,(int)($p['draw']??0)),'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$data];
    }
    public function dashboard(object $user): array
    {
        $records=$this->records($user);
        $submitted=(clone $records)->where('r.status','submitted')->where('r.reversed_at',null)->countAllResults();
        $drafts=(clone $records)->where('r.status','draft')->countAllResults();
        $metrics = ['submitted' => $submitted, 'drafts' => $drafts];
        if (Access::allowsInScope($user, false, AuthGroups::TRACEABILITY)) {
            $metrics['lots'] = $this->lots($user)->where('l.retired_at', null)->countAllResults();
        }
        return $metrics;
    }
    public function reports(object $user,string $from,string $to): array
    {
        Access::require($user, AuthGroups::REPORTS);
        $from=Values::date($from);$to=Values::date($to);
        if($from>$to)throw new DomainException('Invalid date range.');
        $q=$this->records($user);
        $this->scope($q, $user, 't.department_id', AuthGroups::REPORTS);
        $q->where(['r.status'=>'submitted','r.reversed_at'=>null,'r.production_date >='=>$from,'r.production_date <='=>$to]);
        return $q->orderBy('r.production_date')->orderBy('r.id')->limit(10001)->get()->getResultArray();
    }
    public function analytics(object $user): array
    {
        $today=new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila'));
        $from=$today->modify('-13 days')->format('Y-m-d');
        Access::require($user,'ppm.read');
        $q=$this->db->table('form_records r')->join('form_versions v','v.id=r.form_version_id')->join('form_templates t','t.id=v.template_id')->where('r.status','submitted')->where('r.reversed_at',null)->where('r.production_date >=',$from)->where('r.production_date <=',$today->format('Y-m-d'));
        $this->scope($q,$user,'t.department_id');
        $counts=$q->select('r.production_date AS day,COUNT(*) AS count',false)->groupBy('r.production_date')->get()->getResultArray();
        $byDate=array_column($counts,'count','day');$days=[];
        for($i=13;$i>=0;$i--){$date=$today->modify('-'.$i.' days')->format('Y-m-d');$days[]=['date'=>$date,'records'=>(int)($byDate[$date]??0)];}
        // Build aggregate queries separately: record projections contain non-grouped columns.
        $departments=$this->db->table('form_records r')->select('d.name,COUNT(*) AS records',false)->join('form_versions v','v.id=r.form_version_id')->join('form_templates t','t.id=v.template_id')->join('departments d','d.id=t.department_id')->where(['r.status'=>'submitted','r.reversed_at'=>null,'r.production_date >='=>$from,'r.production_date <='=>$today->format('Y-m-d')]);
        $this->scope($departments,$user,'t.department_id');
        return ['days'=>$days,'departments'=>$departments->groupBy('d.id,d.name')->orderBy('records','DESC')->limit(8)->get()->getResultArray(),'recent'=>$this->records($user)->where('r.status','submitted')->where('r.reversed_at',null)->orderBy('r.created_at','DESC')->limit(6)->get()->getResultArray()];
    }

    /** Bounded reference lookups keep selectors fast as the plant catalog grows. */
    public function lookup(object $user,string $type,array $params): array
    {
        Access::require($user,'ppm.read');
        $page=max(1,min(100000,(int)($params['page']??1)));$search=mb_substr((string)($params['q']??''),0,100);$id=$params['id']??null;
        if($type==='lots'){
            if (!Access::allowsInScope($user, true, 'ppm.submit')) Access::require($user, AuthGroups::TRACEABILITY);
            $q=$this->lots($user);$idColumn='l.id';$searchCols=['l.code','l.supplier_code','m.name'];
            if(!empty($params['material_id']))$q->where('l.material_id',(int)$params['material_id']);
            // Usable means not on hold, not rejected, not retired, in stock and unexpired.
            if(!empty($params['usable']))$q->whereNotIn('l.quality_status',LotState::BLOCKED)->where('l.retired_at',null)->where('b.quantity >',0)->groupStart()->where('l.expires_on',null)->orWhere('l.expires_on >=',LotState::today())->groupEnd();
            $q->orderBy('l.expires_on IS NULL','ASC',false)->orderBy('l.expires_on')->orderBy('l.created_at')->orderBy('l.id');
        }elseif($type==='records'){
            // Submitted, un-reversed production records.
            $q=$this->records($user)->where('r.status','submitted')->where('r.reversed_at',null);$idColumn='r.id';$searchCols=['t.document_number','t.title','r.production_date'];
            $q->orderBy('r.production_date','DESC')->orderBy('r.id');
        }elseif($type==='personnel'){
            $q=$this->db->table('users')->select('id,username AS name')->where('active',1)->where('deleted_at',null)->groupStart()->where('status',null)->orWhere('status !=','banned')->groupEnd();$idColumn='id';$searchCols=['username'];$q->orderBy('username');
        }elseif(in_array($type,['departments','materials','suppliers','equipment','storage_locations','customers'],true)){
            $q=$this->db->table($type)->select($type==='materials'?'id,code,name,unit':'id,code,name');$idColumn='id';$searchCols=['code','name'];
            if($id===null||$id==='')$q->where('active',1);
            if($type==='departments'&&!Access::allDepartments($user))$q->whereIn('id',$this->db->table('department_members')->select('department_id')->where('user_id',$user->id));
            $q->orderBy('name');
        }else throw new DomainException('Unknown lookup.');
        if($id!==null&&$id!=='')$q->where($idColumn,$id);
        elseif($search!==''){$q->groupStart();foreach($searchCols as $i=>$c)$i===0?$q->like($c,$search):$q->orLike($c,$search);$q->groupEnd();}
        $rows=$q->limit(26,($page-1)*25)->get()->getResultArray();$more=count($rows)>25;
        return ['options'=>array_map(static fn($r)=>['value'=>(string)$r['id'],'label'=>$type==='lots'?$r['code'].' · '.$r['material'].' · '.$r['quantity'].' '.$r['unit'].self::lotNote($r):($type==='records'?$r['document_number'].' · '.$r['title'].' · '.$r['production_date']:$r['name'].(isset($r['code'])?' · '.$r['code']:'').(isset($r['unit'])?' · '.$r['unit']:''))],array_slice($rows,0,25)),'has_more'=>$more];
    }
    /** A lot's label mentions a hold or rejection only. */
    private static function lotNote(array $lot): string
    {
        return match(LotState::availability($lot)){'held'=>' · On hold','rejected'=>' · Rejected',default=>''};
    }
    public function references(object $user): array
    {
        Access::require($user,'ppm.read');
        $data=[];
        foreach(['departments','materials','suppliers','equipment','storage_locations','customers'] as $t){
            $q=$this->db->table($t)->where('active',1);
            if($t==='departments'&&!Access::allDepartments($user))$q->whereIn('id',$this->db->table('department_members')->select('department_id')->where('user_id',$user->id));
            $data[$t]=$q->orderBy('name')->limit(1000)->get()->getResultArray();
        }
        $data['personnel']=$this->db->table('users')->select('id,username AS name')->where('active',1)->where('deleted_at',null)->groupStart()->where('status',null)->orWhere('status !=','banned')->groupEnd()->orderBy('username')->limit(1000)->get()->getResultArray();
        return $data;
    }
    public function reviews(object $user,array $params): array
    {
        Access::require($user,'ppm.review');
        // Only a decision on the current record version can complete its optional
        // review. Notes and intermediate checks do not clear a correction request.
        $decision="(SELECT a.action FROM review_actions a WHERE a.record_id=r.id AND a.record_version=r.version AND a.action IN ('reviewed','approved','correction_requested') ORDER BY a.id DESC LIMIT 1)";
        $progress="(SELECT a.action FROM review_actions a WHERE a.record_id=r.id AND a.record_version=r.version AND a.action IN ('evaluated','checked') ORDER BY a.id DESC LIMIT 1)";
        $currentWorkflow = '(SELECT MAX(w.id) FROM form_review_workflows w WHERE w.form_version_id=v.id
            AND NOT EXISTS (SELECT 1 FROM review_actions a WHERE a.record_id=r.id AND a.record_version=r.version))';
        $reviewStatus = "CASE WHEN step.workflow_id IS NOT NULL THEN run.status ELSE COALESCE($decision,$progress) END";
        $q = $this->records($user)
            ->join('record_review_workflows run', 'run.record_id=r.id AND run.record_version=r.version', 'left')
            ->join('form_review_steps step', "step.workflow_id=COALESCE(run.workflow_id,$currentWorkflow) AND step.position=COALESCE(run.position,1)", 'left', false)
            ->join('record_review_assignments assignment', 'assignment.record_id=run.record_id AND assignment.record_version=run.record_version AND assignment.position=run.position', 'left')
            ->join('users reviewer', 'reviewer.id=COALESCE(assignment.reviewer_id,step.reviewer_id)', 'left', false)
            ->select("$reviewStatus AS review_status", false)
            ->select("CASE WHEN COALESCE(run.status,'pending')='pending' THEN reviewer.username END AS next_reviewer", false)
            ->where('r.status', 'submitted')->where('r.reversed_at', null)
            ->groupStart()->where('v.review_enabled', 1)->orWhere('step.workflow_id IS NOT NULL', null, false)->groupEnd();
        $this->scope($q, $user, 't.department_id', 'ppm.review');
        $total=(clone $q)->countAllResults();
        $status = $params['status'] ?? 'pending';
        if ($status === 'pending') {
            $q->where("CASE WHEN step.workflow_id IS NOT NULL THEN COALESCE(run.status,'pending') <> 'completed'
                ELSE COALESCE($decision,'') NOT IN ('reviewed','approved') END", null, false);
        } elseif ($status === 'mine') {
            $q->where('reviewer.id', (int) $user->id)->where("COALESCE(run.status,'pending')='pending'", null, false);
            $q->groupStart();
            foreach (array_keys(ReviewWorkflowService::ACTIONS) as $action) {
                $permission = ReviewWorkflowService::permission($action);
                if ($user->can($permission)) {
                    $q->orGroupStart()->where('step.action', $action);
                    $this->scope($q, $user, 't.department_id', $permission);
                    $q->groupEnd();
                }
            }
            $q->groupEnd();
        }
        $search=mb_substr((string)($params['search']['value']??''),0,100);
        if($search!=='')$q->groupStart()->like('t.title',$search)->orLike('t.document_number',$search)->orLike('r.production_date',$search)->groupEnd();
        $filtered=(clone $q)->countAllResults();
        $sortable = ['t.document_number', 't.title', 'r.production_date', "COALESCE(NULLIF(CAST($reviewStatus AS CHAR), 'pending'), 'awaiting review')"];
        $index = filter_var($params['order'][0]['column'] ?? null, FILTER_VALIDATE_INT);
        $column = $index === false ? null : ($sortable[$index] ?? null);
        $direction = ($params['order'][0]['dir'] ?? '') === 'asc' ? 'ASC' : 'DESC';
        $rows=$q->orderBy($column ?? 'r.production_date', $column ? $direction : 'DESC', false)->orderBy('r.id')
            ->limit(min(100,max(1,(int)($params['length']??25))),max(0,(int)($params['start']??0)))->get()->getResultArray();
        return ['draw'=>max(0,(int)($params['draw']??0)),'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$rows];
    }
}
