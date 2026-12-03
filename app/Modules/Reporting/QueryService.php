<?php
declare(strict_types=1);
namespace App\Modules\Reporting;
use App\Modules\Core\{Access,Values,Conflict};
use DomainException;

final class QueryService
{
    public function __construct(private $db){}
    private function scope($q,object $user,string $column): void
    {
        if(!Access::allDepartments($user))$q->whereIn($column,$this->db->table('department_members')->select('department_id')->where('user_id',$user->id));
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
    private function templateQuery(object $user,bool $all=false)
    {
        Access::require($user,'ppm.read');
        $q=$this->db->table('form_versions v')->select('v.id,v.revision,v.status,v.review_enabled,t.title,t.template_key,t.document_number,t.department_id,d.name AS department')
            ->join('form_templates t','t.id=v.template_id')->join('departments d','d.id=t.department_id');
        $this->scope($q,$user,'t.department_id');
        if(!$all||!$user->can('ppm.configure')){
            $q->where(['v.status'=>'published','t.active'=>1])
                ->where('v.revision = (SELECT MAX(v2.revision) FROM form_versions v2 WHERE v2.template_id=v.template_id AND v2.status="published")',null,false);
        }
        return $q->orderBy('t.document_number')->orderBy('v.revision','DESC')->orderBy('v.id');
    }
    public function templates(object $user,bool $all=false,bool $strict=false): array
    {
        $rows=$this->templateQuery($user,$all)->limit(1001)->get()->getResultArray();
        if($strict&&count($rows)>1000)throw new Conflict('Template list exceeds the unpaged limit. Supply page and limit.');
        return array_slice($rows,0,1000);
    }
    public function templatePage(object $user,array $params): array
    {
        return $this->page($this->templateQuery($user),$params);
    }
    /** Explicit bounded pagination with a stable sort and completeness metadata. */
    private function page($q,array $params): array
    {
        $limit=filter_var($params['limit']??100,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>500]]);
        $page=filter_var($params['page']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000000]]);
        if($limit===false||$page===false)throw new DomainException('Invalid page or limit (1–500).');
        $total=(int)(clone $q)->countAllResults();
        $start=($page-1)*$limit;
        return ['items'=>$start<$total?$q->limit($limit,$start)->get()->getResultArray():[],'page'=>$page,'limit'=>$limit,'total'=>$total,'has_more'=>$start+$limit<$total];
    }
    public function lots(object $user)
    {
        Access::require($user,'ppm.read');
        return $this->db->table('material_lots l')->select('l.id,l.code,l.supplier_code,l.expires_on,l.quality_status,m.name AS material,m.unit,b.quantity,l.created_at')
            ->join('materials m','m.id=l.material_id')->join('inventory_balances b','b.lot_id=l.id')->where('l.plant_id',1);
    }
    public function grid(object $user,string $kind,array $p): array
    {
        $q=match($kind){'records'=>$this->records($user),'reports'=>$this->reportQuery($user,$p['from']??'',$p['to']??''),'lots'=>$this->lots($user),default=>throw new DomainException('Unknown grid.')};
        $recordGrid=$kind!=='lots';
        $columns=match($kind){'records'=>['t.document_number','t.title','r.production_date','r.status','r.id'],'reports'=>['t.document_number','t.title','r.production_date','v.revision','r.id'],default=>['l.code','m.name','b.quantity','m.unit','l.quality_status','l.expires_on']};
        $textColumns=$recordGrid?['t.document_number','t.title','r.production_date','r.status','r.id']:['l.code','m.name','l.supplier_code','l.quality_status','l.id'];
        $total=(clone $q)->countAllResults();
        if($kind==='records'){
            if(!empty($p['department_id']))$q->where('t.department_id',(int)$p['department_id']);
            if(!empty($p['status'])){
                if($p['status']==='reversed')$q->where('r.reversed_at IS NOT NULL',null,false);
                elseif(in_array($p['status'],['draft','submitted'],true))$q->where('r.status',$p['status'])->where('r.reversed_at',null);
            }
            foreach(['from'=>'>=','to'=>'<='] as $key=>$op)if(!empty($p[$key]))$q->where('r.production_date '.$op,Values::date($p[$key]));
        }elseif($kind==='lots'){
            if(!empty($p['quality_status'])&&in_array($p['quality_status'],['pending','released','held','rejected'],true))$q->where('l.quality_status',$p['quality_status']);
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
        $data=$q->orderBy($columns[$sort]??$columns[0],$dir)->orderBy($recordGrid?'r.id':'l.id')->limit($length,$start)->get()->getResultArray();
        return ['draw'=>max(0,(int)($p['draw']??0)),'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$data];
    }
    public function dashboard(object $user): array
    {
        $records=$this->records($user);
        $submitted=(clone $records)->where('r.status','submitted')->where('r.reversed_at',null)->countAllResults();
        $drafts=(clone $records)->where('r.status','draft')->countAllResults();
        $lots=$this->lots($user)->where('l.retired_at',null);$lotCount=(clone $lots)->countAllResults();
        $held=(clone $lots)->whereIn('l.quality_status',['pending','held','rejected'])->countAllResults();
        return ['submitted'=>$submitted,'drafts'=>$drafts,'lots'=>$lotCount,'quality_pending'=>$held];
    }
    private function reportQuery(object $user,mixed $from,mixed $to)
    {
        $from=Values::date($from);$to=Values::date($to);
        if($from>$to)throw new DomainException('Invalid date range.');
        $q=$this->records($user);
        $q->where(['r.status'=>'submitted','r.reversed_at'=>null,'r.production_date >='=>$from,'r.production_date <='=>$to]);
        return $q;
    }
    public function reports(object $user,string $from,string $to): array
    {
        return $this->reportQuery($user,$from,$to)->orderBy('r.production_date')->orderBy('r.id')->limit(10001)->get()->getResultArray();
    }
    public function reportPage(object $user,array $params): array
    {
        return $this->page($this->reportQuery($user,$params['from']??'',$params['to']??'')->orderBy('r.production_date')->orderBy('r.id'),$params);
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
        $quality=$this->db->table('material_lots l')->select('l.quality_status AS status,COUNT(*) AS lots',false)->where('l.plant_id',1)->where('l.retired_at',null)->groupBy('l.quality_status')->get()->getResultArray();
        return ['days'=>$days,'departments'=>$departments->groupBy('d.id,d.name')->orderBy('records','DESC')->limit(8)->get()->getResultArray(),'quality'=>$quality,'recent'=>$this->records($user)->where('r.status','submitted')->where('r.reversed_at',null)->orderBy('r.created_at','DESC')->limit(6)->get()->getResultArray()];
    }

    /** Bounded reference lookups keep selectors fast as the plant catalog grows. */
    public function lookup(object $user,string $type,array $params): array
    {
        Access::require($user,'ppm.read');
        $page=max(1,min(100000,(int)($params['page']??1)));$search=mb_substr((string)($params['q']??''),0,100);$id=$params['id']??null;
        if($type==='lots'){
            $q=$this->lots($user);$idColumn='l.id';$searchCols=['l.code','l.supplier_code','m.name'];
            if(!empty($params['material_id']))$q->where('l.material_id',(int)$params['material_id']);
            if(!empty($params['usable']))$q->where('l.quality_status','released')->where('l.retired_at',null)->where('b.quantity >',0)->where("NOT EXISTS (SELECT 1 FROM recall_lot_holds h JOIN recall_cases c ON c.id=h.recall_id WHERE h.lot_id=l.id AND c.status <> 'closed')",null,false)->groupStart()->where('l.expires_on',null)->orWhere('l.expires_on >=',(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d'))->groupEnd();
            $q->orderBy('l.expires_on IS NULL','ASC',false)->orderBy('l.expires_on')->orderBy('l.created_at')->orderBy('l.id');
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
        return ['options'=>array_map(static fn($r)=>['value'=>(string)$r['id'],'label'=>$type==='lots'?$r['code'].' · '.$r['material'].' · '.$r['quantity'].' '.$r['unit'].' · '.$r['quality_status']:($r['name'].(isset($r['code'])?' · '.$r['code']:'').(isset($r['unit'])?' · '.$r['unit']:''))],array_slice($rows,0,25)),'has_more'=>$more];
    }
    private function referenceQuery(object $user,string $collection)
    {
        Access::require($user,'ppm.read');
        if($collection==='personnel')return $this->db->table('users')->select('id,username AS name')->where('active',1)->where('deleted_at',null)->groupStart()->where('status',null)->orWhere('status !=','banned')->groupEnd()->orderBy('username')->orderBy('id');
        if(!in_array($collection,['departments','materials','suppliers','equipment','storage_locations','customers'],true))throw new DomainException('Unknown reference collection.');
        $q=$this->db->table($collection)->where('active',1);
        if($collection==='departments'&&!Access::allDepartments($user))$q->whereIn('id',$this->db->table('department_members')->select('department_id')->where('user_id',$user->id));
        return $q->orderBy('name')->orderBy('id');
    }
    public function references(object $user,bool $strict=false): array
    {
        $data=[];
        foreach(['departments','materials','suppliers','equipment','storage_locations','customers','personnel'] as $t){
            $rows=$this->referenceQuery($user,$t)->limit(1001)->get()->getResultArray();
            if($strict&&count($rows)>1000)throw new Conflict('Reference collection '.$t.' exceeds the unpaged limit. Fetch each collection using collection, page and limit.');
            $data[$t]=array_slice($rows,0,1000);
        }
        return $data;
    }
    public function referencePage(object $user,array $params): array
    {
        $collection=$params['collection']??null;
        if(!is_string($collection))throw new DomainException('Specify a reference collection.');
        return $this->page($this->referenceQuery($user,$collection),$params);
    }
    public function reviews(object $user,array $params): array
    {
        Access::require($user,'ppm.review');
        // Only a decision on the current record version can complete its optional
        // review. Notes and intermediate checks do not clear a correction request.
        $decision="(SELECT a.action FROM review_actions a WHERE a.record_id=r.id AND a.record_version=r.version AND a.action IN ('reviewed','approved','correction_requested') ORDER BY a.id DESC LIMIT 1)";
        $progress="(SELECT a.action FROM review_actions a WHERE a.record_id=r.id AND a.record_version=r.version AND a.action IN ('evaluated','checked') ORDER BY a.id DESC LIMIT 1)";
        $q=$this->records($user)->select("COALESCE($decision,$progress) AS review_status",false)->where('r.status','submitted')->where('r.reversed_at',null)->where('v.review_enabled',1);
        $total=(clone $q)->countAllResults();
        if(($params['status']??'pending')==='pending')$q->where("COALESCE($decision,'') NOT IN ('reviewed','approved')",null,false);
        $search=mb_substr((string)($params['search']['value']??''),0,100);
        if($search!=='')$q->groupStart()->like('t.title',$search)->orLike('t.document_number',$search)->orLike('r.production_date',$search)->groupEnd();
        $filtered=(clone $q)->countAllResults();
        $rows=$q->orderBy('r.production_date','DESC')->orderBy('r.id')->limit(min(100,max(1,(int)($params['length']??25))),max(0,(int)($params['start']??0)))->get()->getResultArray();
        return ['draw'=>max(0,(int)($params['draw']??0)),'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$rows];
    }
}
