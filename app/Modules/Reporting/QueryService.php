<?php
declare(strict_types=1);
namespace App\Modules\Reporting;
use App\Modules\Core\{Access,Values};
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
    public function templates(object $user,bool $all=false): array
    {
        Access::require($user,'ppm.read');
        $q=$this->db->table('form_versions v')->select('v.id,v.revision,v.status,v.review_enabled,t.title,t.template_key,t.document_number,t.department_id,d.name AS department')
            ->join('form_templates t','t.id=v.template_id')->join('departments d','d.id=t.department_id');
        $this->scope($q,$user,'t.department_id');
        if(!$all||!$user->can('ppm.configure')){
            $q->where(['v.status'=>'published','t.active'=>1])
                ->where('v.revision = (SELECT MAX(v2.revision) FROM form_versions v2 WHERE v2.template_id=v.template_id AND v2.status="published")',null,false);
        }
        return $q->orderBy('t.document_number')->orderBy('v.revision','DESC')->limit(1000)->get()->getResultArray();
    }
    public function lots(object $user)
    {
        Access::require($user,'ppm.read');
        return $this->db->table('material_lots l')->select('l.id,l.code,l.supplier_code,l.expires_on,l.quality_status,m.name AS material,m.unit,b.quantity,l.created_at')
            ->join('materials m','m.id=l.material_id')->join('inventory_balances b','b.lot_id=l.id')->where('l.plant_id',1);
    }
    public function grid(object $user,string $kind,array $p): array
    {
        $q=match($kind){'records'=>$this->records($user),'lots'=>$this->lots($user),default=>throw new DomainException('Unknown grid.')};
        $columns=$kind==='records'?['t.document_number','t.title','r.production_date','r.status','r.id']:['l.code','m.name','b.quantity','m.unit','l.quality_status','l.expires_on'];
        $textColumns=$kind==='records'?['t.document_number','t.title','r.production_date','r.status','r.id']:['l.code','m.name','l.supplier_code','l.quality_status','l.id'];
        $total=(clone $q)->countAllResults();
        $search=$p['search']['value']??'';
        if(is_string($search)&&$search!==''){
            $q->groupStart();foreach($textColumns as $i=>$col){$i===0?$q->like($col,mb_substr($search,0,160)):$q->orLike($col,mb_substr($search,0,160));}$q->groupEnd();
        }
        $filtered=(clone $q)->countAllResults();
        $sort=(int)($p['order'][0]['column']??0);
        $dir=($p['order'][0]['dir']??'asc')==='desc'?'DESC':'ASC';
        $start=max(0,(int)($p['start']??0));$length=min(100,max(1,(int)($p['length']??25)));
        $data=$q->orderBy($columns[$sort]??$columns[0],$dir)->orderBy($kind==='records'?'r.id':'l.id')->limit($length,$start)->get()->getResultArray();
        return ['draw'=>max(0,(int)($p['draw']??0)),'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$data];
    }
    public function dashboard(object $user): array
    {
        $records=$this->records($user);
        $submitted=(clone $records)->where('r.status','submitted')->where('r.reversed_at',null)->countAllResults();
        $drafts=(clone $records)->where('r.status','draft')->countAllResults();
        $lots=$this->lots($user);$lotCount=(clone $lots)->countAllResults();
        $held=(clone $lots)->whereIn('l.quality_status',['pending','held','rejected'])->countAllResults();
        return ['submitted'=>$submitted,'drafts'=>$drafts,'lots'=>$lotCount,'quality_pending'=>$held];
    }
    public function reports(object $user,string $from,string $to): array
    {
        $from=Values::date($from);$to=Values::date($to);
        if($from>$to)throw new DomainException('Invalid date range.');
        $q=$this->records($user);
        $q->where(['r.status'=>'submitted','r.reversed_at'=>null,'r.production_date >='=>$from,'r.production_date <='=>$to]);
        return $q->orderBy('r.production_date')->orderBy('r.id')->limit(10001)->get()->getResultArray();
    }
    public function references(object $user): array
    {
        Access::require($user,'ppm.read');
        $data=[];
        foreach(['departments','materials','suppliers','equipment','storage_locations','customers'] as $t)$data[$t]=$this->db->table($t)->orderBy('name')->limit(1000)->get()->getResultArray();
        return $data;
    }
}
