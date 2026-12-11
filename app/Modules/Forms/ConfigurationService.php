<?php
declare(strict_types=1);
namespace App\Modules\Forms;

use App\Modules\Core\{Access,Values,Transaction,Conflict};
use App\Modules\Production\ReviewWorkflowService;
use DomainException;

final class ConfigurationService
{
    public function __construct(private $db){}
    public function master(object $user,string $type,array $data): int
    {
        Access::require($user,'ppm.configure');
        if(!in_array($type,['materials','suppliers','equipment','departments','customers','storage_locations'],true)) throw new DomainException('Invalid master-data type.');
        $row=['code'=>Values::text($data['code']??null,50),'name'=>Values::text($data['name']??null)];
        if($type==='materials')$row['unit']=Values::text($data['unit']??null,24);
        // Storage locations belong to the single plant and are referenced by form fields.
        if($type==='storage_locations')$row['plant_id']=1;
        return Transaction::run($this->db,function()use($row,$type,$user){
            Transaction::graphLock($this->db);
            if($this->db->table($type)->where('code',$row['code'])->countAllResults())throw new Conflict('Code already exists.');
            $this->db->table($type)->insert($row);$id=(int)$this->db->insertID();
            Transaction::audit($this->db,(int)$user->id,'master.create',"$type:$id",$row);
            return $id;
        });
    }

    public function publish(object $user,array $data): int
    {
        return $this->saveVersion($user,$data,'published');
    }

    public function saveDraft(object $user,array $data): int
    {
        return $this->saveVersion($user,$data,'draft');
    }

    public function archive(object $user,int $id,mixed $reason): void
    {
        Access::require($user,'ppm.configure');
        $reason=Values::text($reason,500);
        Transaction::run($this->db,function()use($user,$id,$reason){
            Transaction::graphLock($this->db);
            $version=$this->db->table('form_versions')->where('id',$id)->get()->getRowArray();
            if(!$version)throw new DomainException('Form revision not found.');
            if($version['status']==='archived')return;
            $this->db->table('form_versions')->where('id',$id)->update(['status'=>'archived']);
            Transaction::audit($this->db,(int)$user->id,'template.archive',(string)$id,['reason'=>$reason]);
        });
    }

    private function saveVersion(object $user,array $data,string $status): int
    {
        Access::require($user,'ppm.configure');
        $key=Values::text($data['template_key']??null,80);
        if(!preg_match('/^[a-z][a-z0-9_-]*$/D',$key))throw new DomainException('Invalid template key.');
        $document=Values::text($data['document_number']??null,40);
        $title=Values::text($data['title']??null);
        $department=(int)($data['department_id']??0);
        $schemaInput=$data['schema']??[];
        if(!is_array($schemaInput))throw new DomainException('Invalid form schema.');
        $schema=Schema::definition($schemaInput);
        $docRevision=isset($data['document_revision'])&&$data['document_revision']!==''?Values::text($data['document_revision'],20):null;
        $effective=isset($data['effective_on'])&&$data['effective_on']!==''?Values::date($data['effective_on']):null;
        $series=isset($data['series_number'])&&$data['series_number']!==''?Values::text($data['series_number'],80):null;
        $paper = PaperLayout::load($schema['paper_layout'] ?? null);
        if ($paper && empty($paper['designer']) && $paper['document'] !== [$document, $docRevision, $effective, $series]) {
            throw new DomainException('The document number, revision, effectivity, and series must match the printed paper layout.');
        }
        $process=$data['process']??null;
        if($process!==null){
            if(!is_array($process))throw new DomainException('Invalid process definition.');
            $process=$this->processDefinition($schema,$process);
        }
        return Transaction::run($this->db,function()use($user,$data,$key,$document,$title,$department,$schema,$process,$docRevision,$effective,$series,$status){
            Transaction::graphLock($this->db);
            if(!$this->db->table('departments')->where(['id'=>$department,'active'=>1])->countAllResults())throw new DomainException('Select an active department.');
            $template=$this->db->table('form_templates')->where('template_key',$key)->get()->getRowArray();
            if(!$template){
                $this->db->table('form_templates')->insert(['template_key'=>$key,'document_number'=>$document,'title'=>$title,'department_id'=>$department]);
                $tid=(int)$this->db->insertID();
            }else{
                if($template['document_number']!==$document||$template['title']!==$title||(int)$template['department_id']!==$department)throw new DomainException('Existing template metadata is immutable; use a new key.');
                $tid=(int)$template['id'];
            }
            $rev=1+(int)($this->db->table('form_versions')->selectMax('revision')->where('template_id',$tid)->get()->getRowArray()['revision']??0);
            $pv=null;
            if($process!==null){
                $ptype=$this->db->table('process_types')->where('code',$key)->get()->getRowArray();
                if(!$ptype){$this->db->table('process_types')->insert(['code'=>$key,'name'=>$title]);$pid=(int)$this->db->insertID();}
                else $pid=(int)$ptype['id'];
                $version=1+(int)($this->db->table('process_versions')->selectMax('version')->where('process_id',$pid)->get()->getRowArray()['version']??0);
                $this->db->table('process_versions')->insert(['process_id'=>$pid,'version'=>$version,'definition'=>Values::json($process),'created_by'=>$user->id]);$pv=(int)$this->db->insertID();
            }
            // New publication never changes the old schema or process definition.
            $this->db->table('form_versions')->insert(['template_id'=>$tid,'revision'=>$rev,'process_version_id'=>$pv,'schema_json'=>Values::json($schema),'document_revision'=>$docRevision,'effective_on'=>$effective,'series_number'=>$series,'status'=>$status,'review_enabled'=>!empty($data['review_enabled']),'created_by'=>$user->id]);$id=(int)$this->db->insertID();
            if ($status === 'published') {
                (new ReviewWorkflowService($this->db))->inherit($tid, $id, (int) $user->id);
            }
            Transaction::audit($this->db,(int)$user->id,'template.'.($status==='published'?'publish':'draft'),(string)$id,['template'=>$key,'revision'=>$rev]);
            return $id;
        });
    }
    private function processDefinition(array $schema,array $process): array
    {
        $tables=array_column(Schema::tables($schema),null,'key');$result=['inputs'=>[],'outputs'=>[]];
        foreach(['inputs','outputs'] as $kind){
            $items=$process[$kind]??[];
            if(!is_array($items)||!array_is_list($items)||count($items)>20)throw new DomainException('Invalid material mappings.');
            foreach($items as $m){
                if(!is_array($m))throw new DomainException('Invalid mapping.');
                $table=$m['table']??'main';
                if(!is_string($table)||!isset($tables[$table]))throw new DomainException('Select the source table for this process mapping.');
                $columns=array_column($tables[$table]['columns'],'type','key');
                $mid=(int)($m['material_id']??0);$q=$m['quantity_field']??'';
                if(!$this->db->table('materials')->where(['id'=>$mid,'active'=>1])->countAllResults()||!is_string($q)||!in_array($columns[$q]??null,['decimal','number'],true))throw new DomainException('Invalid material or quantity field.');
                $row=['material_id'=>$mid,'quantity_field'=>$q,'table'=>$table,'quantity_factor'=>Values::quantity($m['quantity_factor']??'1')];
                $loc=$m['location_field']??'';
                if(!is_string($loc)||($loc!==''&&($columns[$loc]??null)!=='location_reference'))throw new DomainException('Invalid location field mapping.');
                $row['location_field']=$loc;
                if($kind==='inputs'){
                    $lot=$m['lot_field']??'';
                    if(!is_string($lot)||($columns[$lot]??null)!=='lot_reference')throw new DomainException('Input must reference a lot field.');
                    $row['lot_field']=$lot;
                }else{
                    $code=$m['code_field']??'';
                    if(!is_string($code)||($code!==''&&($columns[$code]??null)!=='text'))throw new DomainException('Invalid output code field.');
                    $row['code_field']=$code;$row['release_policy']=$m['release_policy']??'pending';
                    if(!empty($m['code_rule'])){
                        $rule=$m['code_rule'];
                        if(!is_array($rule))throw new DomainException('Invalid production code rule.');
                        $prefix=Values::text($rule['prefix']??null,30);
                        if(!preg_match('/^[A-Za-z0-9_-]+$/D',$prefix))throw new DomainException('Code prefix may contain letters, numbers, dashes and underscores.');
                        $format=$rule['date_format']??'Ymd';$digits=(int)($rule['digits']??5);
                        if(!in_array($format,['Ymd','ymd','Ym','none'],true)||$digits<3||$digits>8)throw new DomainException('Invalid production code date or sequence length.');
                        $row['code_rule']=['prefix'=>$prefix,'date_format'=>$format,'digits'=>$digits];
                    }
                    // New lots are always available. Revisions saved with the retired "held" policy become pending.
                    if(!in_array($row['release_policy'],['pending','released','held'],true))throw new DomainException('Invalid release policy.');
                    if($row['release_policy']==='held')$row['release_policy']='pending';
                    foreach(['supplier_field'=>'supplier_reference','expiry_field'=>'date','supplier_code_field'=>'text'] as $field=>$type){
                        $v=$m[$field]??'';
                        if(!is_string($v)||($v!==''&&($columns[$v]??null)!==$type))throw new DomainException('Invalid output reference mapping.');
                        $row[$field]=$v;
                    }
                }
                $result[$kind][]=$row;
            }
        }
        if(!$result['inputs']&&!$result['outputs'])throw new DomainException('Process must define material inputs or outputs.');
        return $result;
    }
}
