<?php
declare(strict_types=1);
namespace App\Modules\Forms;

use App\Modules\Core\{Access,Values,Transaction,Conflict};
use DomainException;

final class ConfigurationService
{
    public function __construct(private $db){}
    public function master(object $user,string $type,array $data): int
    {
        Access::require($user,'ppm.configure');
        if(!in_array($type,['materials','suppliers','equipment','departments','customers'],true)) throw new DomainException('Invalid master-data type.');
        $row=['code'=>Values::text($data['code']??null,50),'name'=>Values::text($data['name']??null)];
        if($type==='materials'){$row['unit']=Values::text($data['unit']??null,24);$row['dispatchable']=!empty($data['dispatchable']);}
        return Transaction::run($this->db,function()use($row,$type,$user){
            if($this->db->table($type)->where('code',$row['code'])->countAllResults())throw new Conflict('Code already exists.');
            $this->db->table($type)->insert($row);$id=(int)$this->db->insertID();
            Transaction::audit($this->db,(int)$user->id,'master.create',"$type:$id",$row);
            return $id;
        });
    }

    public function publish(object $user,array $data): int
    {
        Access::require($user,'ppm.configure');
        $key=Values::text($data['template_key']??null,80);
        if(!preg_match('/^[a-z][a-z0-9_-]*$/D',$key))throw new DomainException('Invalid template key.');
        $document=Values::text($data['document_number']??null,40);
        $title=Values::text($data['title']??null);
        $department=(int)($data['department_id']??0);
        if(!$this->db->table('departments')->where('id',$department)->countAllResults())throw new DomainException('Department missing.');
        $schemaInput=$data['schema']??[];
        if(!is_array($schemaInput))throw new DomainException('Invalid form schema.');
        $schema=Schema::definition($schemaInput);
        $docRevision=isset($data['document_revision'])&&$data['document_revision']!==''?Values::text($data['document_revision'],20):null;
        $effective=isset($data['effective_on'])&&$data['effective_on']!==''?Values::date($data['effective_on']):null;
        $series=isset($data['series_number'])&&$data['series_number']!==''?Values::text($data['series_number'],80):null;
        $process=$data['process']??null;
        if($process!==null){
            if(!is_array($process))throw new DomainException('Invalid process definition.');
            $process=$this->processDefinition($schema,$process);
        }
        return Transaction::run($this->db,function()use($user,$data,$key,$document,$title,$department,$schema,$process,$docRevision,$effective,$series){
            Transaction::graphLock($this->db);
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
            $this->db->table('form_versions')->insert(['template_id'=>$tid,'revision'=>$rev,'process_version_id'=>$pv,'schema_json'=>Values::json($schema),'document_revision'=>$docRevision,'effective_on'=>$effective,'series_number'=>$series,'status'=>'published','review_enabled'=>!empty($data['review_enabled']),'created_by'=>$user->id]);$id=(int)$this->db->insertID();
            Transaction::audit($this->db,(int)$user->id,'template.publish',(string)$id,['template'=>$key,'revision'=>$rev]);
            return $id;
        });
    }
    private function processDefinition(array $schema,array $process): array
    {
        $columns=array_column($schema['columns'],'type','key');$result=['inputs'=>[],'outputs'=>[]];
        foreach(['inputs','outputs'] as $kind){
            $items=$process[$kind]??[];
            if(!is_array($items)||!array_is_list($items)||count($items)>20)throw new DomainException('Invalid material mappings.');
            foreach($items as $m){
                if(!is_array($m))throw new DomainException('Invalid mapping.');
                $mid=(int)($m['material_id']??0);$q=$m['quantity_field']??'';
                if(!$this->db->table('materials')->where(['id'=>$mid,'active'=>1])->countAllResults()||!is_string($q)||!in_array($columns[$q]??null,['decimal','number'],true))throw new DomainException('Invalid material or quantity field.');
                $row=['material_id'=>$mid,'quantity_field'=>$q];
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
                    if(!in_array($row['release_policy'],['pending','released'],true))throw new DomainException('Invalid release policy.');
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
