<?php
declare(strict_types=1);
namespace App\Modules\Forms;

use App\Modules\Core\Values;
use DomainException;

final class Schema
{
    private const TYPES=['text','decimal','number','date','time','select','lot_reference','supplier_reference','equipment_reference','location_reference','boolean'];
    public static function definition(array $schema): array
    {
        $header=$schema['header']??[]; $columns=$schema['columns']??[]; $summary=$schema['summary']??[];
        foreach ([$header,$columns,$summary] as $set) if (!is_array($set) || !array_is_list($set) || count($set)>100) throw new DomainException('Invalid schema sections.');
        $keys=[];
        foreach ([$header,$columns] as $set) {
            foreach ($set as $field) {
                if (!is_array($field)) throw new DomainException('Invalid field.');
                $key=$field['key']??'';
                if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$key) || isset($keys[$key])) throw new DomainException('Field keys must be unique lowercase identifiers.');
                $keys[$key]=true;
                Values::text($field['label']??null,120);
                if (!in_array($field['type']??null,self::TYPES,true)) throw new DomainException('Unsupported field type.');
                if (($field['type']??'')==='select') {
                    if (!is_array($field['options']??null) || !array_is_list($field['options']) || count($field['options'])>100 || !$field['options']) throw new DomainException('Select fields need options.');
                    foreach($field['options'] as $option) Values::text($option,120);
                }
                if (isset($field['required']) && !is_bool($field['required'])) throw new DomainException('required must be boolean.');
            }
        }
        $columnKeys=array_column($columns,'type','key');
        foreach ($summary as $s) {
            $key=$s['key']??'';
            if (!is_string($key)||!preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$key)||isset($keys[$key])) throw new DomainException('Invalid summary key.');
            $keys[$key]=true;
            Values::text($s['label']??null,120);
            $op=$s['op']??''; $column=$s['column']??'';
            if (!in_array($op,['SUM','AVERAGE','COUNT','MIN','MAX'],true)||!is_string($column)||!isset($columnKeys[$column])||($op!=='COUNT'&&!in_array($columnKeys[$column],['number','decimal'],true))) throw new DomainException('Invalid summary formula.');
        }
        return ['header'=>$header,'columns'=>$columns,'summary'=>$summary];
    }

    public static function values(array $fields,array $values,$db): array
    {
        $out=[];
        foreach($fields as $f){
            $key=$f['key']; $v=$values[$key]??null;
            if($v===null||$v===''){
                if($f['required']??false) throw new DomainException($f['label'].' is required.');
                $out[$key]=null; continue;
            }
            switch($f['type']){
                case 'decimal': case 'number':
                    if ((!is_string($v)&&!is_int($v))||!preg_match('/^-?(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D',(string)$v)||($f['type']==='number'&&str_contains((string)$v,'.'))) throw new DomainException('Invalid number: '.$f['label']);
                    $v=(string)$v; break;
                case 'date': $v=Values::date($v); break;
                case 'time': if(!is_string($v)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$v)) throw new DomainException('Invalid time.'); break;
                case 'boolean': if(!in_array($v,[true,false,'0','1',0,1],true)) throw new DomainException('Invalid boolean.'); $v=in_array($v,[true,'1',1],true); break;
                case 'select': if(!in_array($v,$f['options'],true)) throw new DomainException('Invalid option.'); break;
                case 'lot_reference':
                    $v=Values::uuid(is_string($v)?$v:'');
                    if(!$db->table('material_lots')->where(['id'=>$v,'plant_id'=>1])->countAllResults()) throw new DomainException('Unknown material lot.');
                    break;
                case 'supplier_reference': case 'equipment_reference': case 'location_reference':
                    $table=match($f['type']){'supplier_reference'=>'suppliers','equipment_reference'=>'equipment','location_reference'=>'storage_locations'};
                    if(!is_scalar($v)||!ctype_digit((string)$v)||!$db->table($table)->where('id',(int)$v)->countAllResults()) throw new DomainException('Unknown reference.');
                    $v=(int)$v; break;
                default: $v=Values::text($v,2000);
            }
            $out[$key]=$v;
        }
        return $out;
    }

    public static function summarize(array $summary,array $rows): array
    {
        $result=[];
        foreach($summary as $s){
            $v=array_values(array_filter(array_column($rows,$s['column']),static fn($x)=>$x!==null&&$x!==''));
            if($s['op']==='COUNT'){$result[$s['key']]=count($v);continue;}
            if(!$v){$result[$s['key']]=$s['op']==='SUM'?'0.000000':null;continue;}
            $sum='0';$min=$max=(string)$v[0];
            foreach($v as $n){$n=(string)$n;$sum=bcadd($sum,$n,6);if(bccomp($n,$min,6)<0)$min=$n;if(bccomp($n,$max,6)>0)$max=$n;}
            $result[$s['key']]=match($s['op']){'SUM'=>$sum,'AVERAGE'=>bcdiv($sum,(string)count($v),6),'MIN'=>$min,'MAX'=>$max};
        }
        return $result;
    }
}
