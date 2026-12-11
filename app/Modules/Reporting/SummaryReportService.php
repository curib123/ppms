<?php
declare(strict_types=1);
namespace App\Modules\Reporting;
use App\Modules\Core\{Access,Values,Transaction,Forbidden,Conflict};
use App\Modules\Production\RecordService;
use App\Modules\Forms\Schema;
use Config\AuthGroups;
use DomainException;

/** PR-003 column names follow the supplied workbooks. Calculation mappings are
 * controlled separately: blank means no verified mapping or no observed data. */
final class SummaryReportService
{
    public function __construct(private $db){}
    public const CATALOG=[
        'egg'=>['title'=>'PRODUCTION REPORT - SUMMARY - EGG PREPARATION','revision'=>'000','series'=>'S-001','source'=>'PPM-001, PPM-002, PPM-003','area'=>'Egg Preparation','metrics'=>[
            'accepted'=>['Accepted Whole Eggs','pcs'],'cracked'=>['Cracked Eggs','pcs'],'broken'=>['Total Whole Eggs Broke','pcs'],'damaged'=>['Damaged/ Wastage','pcs'],
            'eggwhite_produced'=>['Total Eggwhites Produced','kls'],'eggyolk_produced'=>['Total Eggyolk Produced','kls'],'eggwhite_released'=>['Total Eggwhites Released','kls'],
            'chilled_yolk'=>['Total Chilled Eggyolk Released','kls'],'frozen_yolk'=>['Total Frozen Eggyolk Released','kls'],'personnel'=>['Total Number of Personnel',''],'operating_time'=>['Total Operating Time','']
        ]],
        'forming'=>['title'=>'PRODUCTION FORMS - SUMMARY - FORMING','revision'=>'001','series'=>'S-004','source'=>'PPM-012','area'=>'Forming','metrics'=>[
            'mixture'=>['Total Actual Mixture','kls'],'pans'=>['Total Pans Used','pcs'],'moulding'=>['Total Moulding Personnel',''],'conning'=>['Total Conning Personnel',''],
            'assistant'=>['Total Assistant Personnel (Runner)',''],'on_duty'=>['Total On Duty Personnel',''],'awol'=>['Total AWOL Personnel',''],'loa'=>['Total LOA Personnel',''],
            'hours'=>['Total Operating Hours',''],'batches'=>['Total Number of Batch',''],'wastage'=>['Wastage','']
        ]],
        'baking'=>['title'=>'PRODUCTION REPORT - SUMMARY - BAKING','revision'=>'001','series'=>'S-005','source'=>'PPM-013','area'=>'Oven','metrics'=>[
            'batches'=>['Total Batches',''],'baked'=>['Total Baked','kls'],'baked_wastage'=>['Wastage Baked','kls'],'oil_accepted'=>['Total Accepted Greasing Oil','kls'],'oil_usage'=>['Usage Greasing Oil','kls'],
            'oil_wastage'=>['Wastage Greasing Oil','kls'],'oven_time'=>['Total Oven Operating Time',''],'personnel'=>['Total Number of Personnel',''],'remarks'=>['Remarks','']
        ]],
    ];
    public function latest(string $key): ?array
    {
        $r=$this->db->table('report_versions')->where('report_key',$key)->orderBy('version','DESC')->limit(1)->get()->getRowArray();
        if($r)$r['mapping']=Values::decode($r['mapping_json']);return $r;
    }
    public function publish(object $user,string $key,array $mapping): int
    {
        Access::require($user,'ppm.configure');
        $catalog=self::CATALOG[$key]??throw new DomainException('Unknown report.');
        $normalized=[];
        foreach($mapping as $metric=>$rules){
            if(!isset($catalog['metrics'][$metric])||!is_array($rules)||!array_is_list($rules)||count($rules)>100)throw new DomainException('Invalid metric mapping.');
            $op=null;$seen=[];
            foreach($rules as $rule){
                if(!is_array($rule))throw new DomainException('Invalid source rule.');
                $version=(int)($rule['form_version_id']??0);
                $template=(new RecordService($this->db))->template($user,$version);
                if(!in_array($template['status'],['published','archived'],true))throw new DomainException('Only controlled form versions can supply reports.');
                $section=$rule['section']??'';$field=$rule['field']??'';$operation=$rule['op']??'';
                if(!in_array($section,['header','rows','summary'],true)||!is_string($field)||!in_array($operation,['SUM','COUNT','DISTINCT','TEXT'],true))throw new DomainException('Invalid report source.');
                if($op!==null&&$operation!==$op)throw new DomainException('A metric must use one aggregation type.');
                $op=$operation;
                $fields=array_column($section==='rows'?Schema::columns($template['schema']):$template['schema'][$section],null,'key');
                $definition=$fields[$field]??null;
                if(!$definition)throw new DomainException('Source field is missing from the published schema.');
                if($op==='SUM'&&$section!=='summary'&&!in_array($definition['type']??'',['number','decimal'],true))throw new DomainException('SUM requires a numeric source.');
                if($op==='SUM'&&$section==='summary'&&!isset($definition['formula'])&&!in_array($definition['op']??'',['SUM','COUNT','AVERAGE','MIN','MAX'],true))throw new DomainException('Summary is not numeric.');
                $factor=$op==='SUM'?Values::quantity($rule['factor']??'1'):'1.000000';
                $fingerprint="$version:$section:$field";
                if(isset($seen[$fingerprint]))throw new DomainException('Duplicate source in metric.');
                $seen[$fingerprint]=true;
                $normalized[$metric][]=['form_version_id'=>$version,'section'=>$section,'field'=>$field,'op'=>$op,'factor'=>$factor];
            }
        }
        if(!$normalized)throw new DomainException('Configure at least one metric before publication.');
        return Transaction::run($this->db,function()use($user,$key,$normalized){
            Transaction::graphLock($this->db);
            $version=1+(int)($this->latest($key)['version']??0);
            $this->db->table('report_versions')->insert(['report_key'=>$key,'version'=>$version,'mapping_json'=>Values::json($normalized),'created_by'=>$user->id]);
            Transaction::audit($this->db,(int)$user->id,'report.publish',$key,['version'=>$version]);
            return $version;
        });
    }
    public function monthly(object $user,string $key,string $month): array
    {
        Access::require($user, AuthGroups::REPORTS);
        $catalog=self::CATALOG[$key]??throw new DomainException('Unknown report.');
        $from=Values::date($month.'-01');$to=(new \DateTimeImmutable($from))->format('Y-m-t');
        $published=$this->latest($key);$mapping=$published['mapping']??[];
        if(!$published&&!$user->can('ppm.configure'))throw new Forbidden('Report mappings have not been published.');
        // Prevent partial department access from looking like complete plant totals.
        $ids=[];$templateService=new RecordService($this->db);
        foreach($mapping as $rules)foreach($rules as $rule)$ids[$rule['form_version_id']]=true;
        foreach (array_keys($ids) as $id) {
            $template = $templateService->template($user, (int) $id);
            Access::department($this->db, $user, (int) $template['department_id'], AuthGroups::REPORTS);
        }
        return Transaction::run($this->db,function()use($catalog,$key,$month,$from,$to,$published,$mapping,$ids){
            Transaction::graphLock($this->db);
            $records=$ids?$this->db->table('form_records')->select('id,form_version_id,production_date,header_json,summary_json')->whereIn('form_version_id',array_keys($ids))->where(['status'=>'submitted','reversed_at'=>null,'production_date >='=>$from,'production_date <='=>$to])->orderBy('production_date')->orderBy('id')->limit(20001)->get()->getResultArray():[];
            if(count($records)>20000)throw new Conflict('Report record limit exceeded. Contact the administrator for a batch export.');
            $rowsByRecord=[];$needRows=false;$totalRows=0;
            foreach($mapping as $rules)foreach($rules as $r)if($r['section']==='rows')$needRows=true;
            if($needRows){
                foreach(array_chunk(array_column($records,'id'),250) as $batch){
                    $rows=$this->db->table('form_record_rows')->whereIn('record_id',$batch)->orderBy('record_id')->orderBy('row_index')->limit(100001-$totalRows)->get()->getResultArray();
                    $totalRows+=count($rows);if($totalRows>100000)throw new Conflict('Report row limit exceeded.');
                    foreach($rows as $r)$rowsByRecord[$r['record_id']][]=Values::decode($r['values_json']);
                }
            }
            $states=[];
            $indexed=[];foreach($mapping as $metric=>$rules)foreach($rules as $r)$indexed[$r['form_version_id']][]=[$metric,$r];
            foreach($records as $record){
                $day=$record['production_date'];
                $h=Values::decode($record['header_json']);$s=Values::decode($record['summary_json']);
                foreach($indexed[$record['form_version_id']]??[] as [$metric,$rule]){
                    $source=match($rule['section']){'rows'=>$rowsByRecord[$record['id']]??[],'header'=>[$h],'summary'=>[$s]};
                    foreach($source as $item){
                        $value=$item[$rule['field']]??null;
                        if($value===null||$value==='')continue;
                        if($rule['op']==='SUM'){
                            if(!is_numeric($value)||!preg_match('/^-?\d+(?:\.\d+)?$/D',(string)$value))throw new Conflict('A mapped numeric field contains invalid historic data.');
                            $states[$day][$metric]=bcadd($states[$day][$metric]??'0',bcmul((string)$value,$rule['factor'],6),6);
                        }elseif($rule['op']==='COUNT')$states[$day][$metric]=($states[$day][$metric]??0)+1;
                        else $states[$day][$metric][Values::json($value)]=(string)$value;
                    }
                }
            }
            $days=[];$n=(int)(new \DateTimeImmutable($to))->format('j');
            for($i=1;$i<=$n;$i++){
                $day=$month.'-'.str_pad((string)$i,2,'0',STR_PAD_LEFT);$line=['date'=>$day];
                foreach($catalog['metrics'] as $metric=>$unused){
                    $value=$states[$day][$metric]??null;$op=$mapping[$metric][0]['op']??null;
                    $line[$metric]=is_array($value)?($op==='DISTINCT'?count($value):implode('; ',array_values($value))):$value;
                }
                $days[]=$line;
            }
            // Distinct people are not summed across days: a monthly distinct
            // count requires a separately approved metric definition.
            $totals=['date'=>'Total'];
            foreach($catalog['metrics'] as $metric=>$unused){
                $op=$mapping[$metric][0]['op']??null;$total=null;
                if(in_array($op,['SUM','COUNT'],true))foreach($days as $day)if($day[$metric]!==null)$total=bcadd($total??'0',(string)$day[$metric],6);
                $totals[$metric]=$total;
            }
            return ['key'=>$key,'month'=>$month,'catalog'=>$catalog,'version'=>$published['version']??null,'mapping'=>$mapping,'unmapped'=>array_values(array_diff(array_keys($catalog['metrics']),array_keys($mapping))),'days'=>$days,'totals'=>$totals];
        });
    }
}
