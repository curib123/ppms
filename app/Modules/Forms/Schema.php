<?php
declare(strict_types=1);
namespace App\Modules\Forms;

use App\Modules\Core\Values;
use DomainException;

/** The shared server contract for versioned forms, independent of their UI. */
final class Schema
{
    private const TYPES=['text','decimal','number','date','time','datetime','select','lot_reference','supplier_reference','equipment_reference','location_reference','personnel_reference','material_reference','boolean'];
    private const NUMERIC=['number','decimal'];

    public static function tables(array $schema): array
    {
        $tables=$schema['tables']??[];
        if(!empty($schema['columns']))array_unshift($tables,['key'=>'main','label'=>'Production rows','columns'=>$schema['columns'],'min_rows'=>1,'max_rows'=>500]);
        return $tables;
    }
    public static function columns(array $schema): array
    {
        $result=[];foreach(self::tables($schema) as $table)foreach($table['columns'] as $field)$result[]=$field;
        return $result;
    }
    private static function identifier(mixed $key): bool{return is_string($key)&&preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$key)===1;}
    private static function assertList(mixed $value,int $max=100):void{if(!is_array($value)||!array_is_list($value)||count($value)>$max)throw new DomainException('Invalid schema section.');}

    public static function definition(array $schema): array
    {
        $header=$schema['header']??[];$columns=$schema['columns']??[];$summary=$schema['summary']??[];$tables=$schema['tables']??[];
        foreach([$header,$columns,$summary] as $set)self::assertList($set);
        self::assertList($tables,30);
        $result=['header'=>$header,'columns'=>$columns,'tables'=>$tables,'summary'=>$summary];$keys=[];$tableKeys=[];
        foreach(self::tables($result) as $table){
            if(!is_array($table)||!self::identifier($table['key']??null)||isset($tableKeys[$table['key']]))throw new DomainException('Table keys must be unique lowercase identifiers.');
            Values::text($table['label']??null,120);self::assertList($table['columns']??null);
            if(!$table['columns'])throw new DomainException('A table needs at least one field.');
            $min=$table['min_rows']??0;$max=$table['max_rows']??500;
            if(!is_int($min)||!is_int($max)||$min<0||$max<1||$max>500||$min>$max)throw new DomainException('Invalid table row limits.');
            $tableKeys[$table['key']]=true;
        }
        $sets=[$header,...array_column(self::tables($result),'columns')];
        foreach($sets as $set)foreach($set as $field){
            if(!is_array($field)||!self::identifier($field['key']??null)||isset($keys[$field['key']]))throw new DomainException('Field keys must be unique lowercase identifiers.');
            $key=$field['key'];$keys[$key]=$field['type']??null;Values::text($field['label']??null,120);
            if(!in_array($field['type']??null,self::TYPES,true))throw new DomainException('Unsupported field type.');
            if($field['type']==='select'){
                self::assertList($field['options']??null);if(!$field['options'])throw new DomainException('Select fields need options.');
                foreach($field['options'] as $option)Values::text($option,120);
            }
            if(isset($field['required'])&&!is_bool($field['required']))throw new DomainException('Required must be boolean.');
            foreach(['width'=>[80,800],'span'=>[1,12]] as $attr=>[$min,$max])if(isset($field[$attr])&&(!is_int($field[$attr])||$field[$attr]<$min||$field[$attr]>$max))throw new DomainException('Invalid field '.$attr.'.');
            if(isset($field['group'])&&$field['group']!=='')Values::text($field['group'],120);
            if(isset($field['unit'])&&$field['unit']!=='')Values::text($field['unit'],40);
            if(array_key_exists('default',$field)&&(!is_scalar($field['default'])&&$field['default']!==null))throw new DomainException('Default must be a simple value.');
            if(isset($field['default'])&&is_string($field['default'])&&strlen($field['default'])>2000)throw new DomainException('Default is too long.');
        }
        $headTypes=array_column($header,'type','key');
        self::validateDependencies($header,$headTypes);
        foreach(self::tables($result) as $table)self::validateDependencies($table['columns'],array_column($table['columns'],'type','key')+$headTypes);
        $summaryKeys=[];$allColumns=array_column(self::columns($result),'type','key');
        foreach($summary as $s){
            if(!is_array($s)||!self::identifier($s['key']??null)||isset($keys[$s['key']])||isset($summaryKeys[$s['key']]))throw new DomainException('Invalid summary key.');
            Values::text($s['label']??null,120);$summaryKeys[$s['key']]='decimal';
            if(!isset($s['formula'])){
                $op=$s['op']??'';$column=$s['column']??'';
                if(!in_array($op,['SUM','AVERAGE','COUNT','MIN','MAX'],true)||!is_string($column)||!isset($allColumns[$column])||($op!=='COUNT'&&!in_array($allColumns[$column],self::NUMERIC,true)))throw new DomainException('Invalid summary formula.');
                if(isset($s['table'])&&$s['table']!==''&&!isset($tableKeys[$s['table']]))throw new DomainException('Unknown summary table.');
                if(!empty($s['table'])){
                    $match=array_values(array_filter(self::tables($result),fn($t)=>$t['key']===$s['table']));
                    if(!in_array($column,array_column($match[0]['columns'],'key'),true))throw new DomainException('Summary field belongs to another table.');
                }
            }
        }
        $aggregateTypes=$allColumns;
        foreach(self::tables($result) as $table)foreach($table['columns'] as $field)$aggregateTypes[$table['key'].'.'.$field['key']]=$field['type'];
        foreach($summary as $s)if(isset($s['formula'])){
            if(!is_string($s['formula']))throw new DomainException('Invalid formula.');
            foreach((new Formula($s['formula']))->references() as $ref=>$kind){
                $type=$kind==='aggregate'?($aggregateTypes[$ref]??null):(($summaryKeys+$headTypes)[$ref]??null);
                if(!in_array($type,self::NUMERIC,true))throw new DomainException('Summary formula references an unknown or nonnumeric field: '.$ref);
            }
        }
        self::cycleCheck($summary);
        if(isset($schema['source'])){
            if(!is_array($schema['source']))throw new DomainException('Invalid source document metadata.');
            $source=[];foreach(['file','sha256','note'] as $key)if(isset($schema['source'][$key]))$source[$key]=Values::text($schema['source'][$key],$key==='note'?2000:255);
            $result['source']=$source;
        }
        if(isset($schema['reference_layout'])){
            self::assertList($schema['reference_layout'],40);$count=0;
            foreach($schema['reference_layout'] as $table){
                self::assertList($table,200);
                foreach($table as $row){self::assertList($row,60);foreach($row as $cell){
                    if(!is_array($cell)||!is_string($cell['text']??null)||strlen($cell['text'])>6000)throw new DomainException('Invalid reference cell.');
                    foreach(['colspan','rowspan'] as $span)if(isset($cell[$span])&&(!is_int($cell[$span])||$cell[$span]<1||$cell[$span]>100))throw new DomainException('Invalid reference span.');
                    if(++$count>6000)throw new DomainException('Reference layout is too large.');
                }}
            }
            $result['reference_layout']=$schema['reference_layout'];
        }
        if (array_key_exists('sheet', $schema)) {
            if (!is_string($schema['sheet'])) {
                throw new DomainException('Unknown sheet layout.');
            }
            SheetLayout::load($schema['sheet']);
            $result['sheet'] = $schema['sheet'];
        }
        if (array_key_exists('paper_layout', $schema)) {
            if (!is_string($schema['paper_layout'])) {
                throw new DomainException('Invalid paper layout.');
            }
            $result['paper_layout'] = $schema['paper_layout'];
            if (array_key_exists('paper_columns', $schema)) {
                if (!is_array($schema['paper_columns'])) {
                    throw new DomainException('Invalid paper column order.');
                }
                $result['paper_columns'] = $schema['paper_columns'];
            }
            $paper = PaperLayout::resolve(PaperLayout::load($result['paper_layout']), $result);
            PaperLayout::validate($paper, $result);
            if (!empty($paper['designer'])) {
                $pages = array_column($paper['pages'], null, 'table');
                foreach ($result['tables'] as &$table) {
                    $page = $pages[$table['key']];
                    $fields = array_column($table['columns'], null, 'key');
                    $order = array_unique([$page['line_field'], ...array_column($page['columns'], 'field')]);
                    $table['columns'] = array_values(array_replace(array_fill_keys($order, null), $fields));
                }
                unset($table);
            }
        } elseif (array_key_exists('paper_columns', $schema)) {
            throw new DomainException('Select a paper layout for the paper column order.');
        }
        return $result;
    }

    private static function validateDependencies(array $fields,array $allowed):void
    {
        foreach($fields as $field){
            if(isset($field['formula'])){
                if(!is_string($field['formula'])||!in_array($field['type'],self::NUMERIC,true))throw new DomainException('A formula requires a numeric field.');
                foreach((new Formula($field['formula']))->references() as $ref=>$kind)if($kind!=='value'||!in_array($allowed[$ref]??null,self::NUMERIC,true))throw new DomainException('Formula references an unknown numeric field: '.$ref);
            }
            if(isset($field['visible_when'])){
                $c=$field['visible_when'];
                if(!is_array($c)||!is_string($c['field']??null)||!isset($allowed[$c['field']])||!in_array($c['operator']??null,['eq','ne'],true)||!array_key_exists('value',$c)||(!is_scalar($c['value'])&&$c['value']!==null))throw new DomainException('Invalid visibility condition.');
            }
        }
        self::cycleCheck($fields);
    }
    private static function cycleCheck(array $fields):void
    {
        $map=array_column($fields,null,'key');$visiting=[];$done=[];
        $visit=function(string $key)use(&$visit,$map,&$visiting,&$done):void{
            if(isset($done[$key])||!isset($map[$key]))return;
            if(isset($visiting[$key]))throw new DomainException('Circular field calculation or condition.');
            $visiting[$key]=true;foreach(self::fieldDependencies($map[$key]) as $ref)$visit($ref);
            unset($visiting[$key]);$done[$key]=true;
        };
        foreach(array_keys($map) as $key)$visit($key);
    }
    private static function fieldDependencies(array $field):array
    {
        $deps=[];if(isset($field['formula']))foreach((new Formula($field['formula']))->references() as $ref=>$kind)if($kind==='value')$deps[]=$ref;
        if(isset($field['visible_when']))$deps[]=$field['visible_when']['field'];
        return $deps;
    }
    /** Include formula/condition ancestors when protecting stock-affecting amendments. */
    public static function protectedFields(array $schema,array $keys):array
    {
        $map=array_column([...($schema['header']??[]),...self::columns($schema)],null,'key');$set=[];
        $visit=function(string $key)use(&$visit,&$set,$map):void{if(isset($set[$key]))return;$set[$key]=true;foreach(self::fieldDependencies($map[$key]??[]) as $dep)$visit($dep);};
        foreach($keys as $key)$visit($key);return $set;
    }

    public static function visible(array $field,array $values):bool
    {
        if(!isset($field['visible_when']))return true;$c=$field['visible_when'];
        $actual=$values[$c['field']]??null;$expected=$c['value'];
        $normalize=static fn($v)=>is_bool($v)?($v?'1':'0'):(string)($v??'');
        $equal=$normalize($actual)===$normalize($expected);
        return $c['operator']==='eq'?$equal:!$equal;
    }
    public static function defaults(array $fields,array $values,array $context=[]):array
    {
        $now=new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila'));
        foreach($fields as $field){
            if(array_key_exists($field['key'],$values)||!array_key_exists('default',$field))continue;
            $value=$field['default'];$values[$field['key']]=match($value){'$today'=>$now->format('Y-m-d'),'$now'=>$now->format('Y-m-d\TH:i:s'),'$user'=>$context['user_id']??null,default=>$value};
        }
        return $values;
    }
    public static function values(array $fields,array $values,$db,array $context=[]):array
    {
        $values=self::defaults($fields,$values,$context);$map=array_column($fields,null,'key');$out=[];$visiting=[];
        $resolve=function(string $key)use(&$resolve,&$out,&$visiting,$map,$values,$db,$context):mixed{
            if(array_key_exists($key,$out))return $out[$key];
            if(!isset($map[$key]))return $context[$key]??null;
            if(isset($visiting[$key]))throw new DomainException('Circular calculation.');$visiting[$key]=true;$field=$map[$key];$dependencies=$context;
            foreach(self::fieldDependencies($field) as $ref)$dependencies[$ref]=$resolve($ref);
            if(!self::visible($field,$dependencies)){$out[$key]=null;unset($visiting[$key]);return null;}
            $v=isset($field['formula'])?(new Formula($field['formula']))->calculate($dependencies):($values[$key]??null);
            if($v===null||$v===''){
                if($field['required']??false)throw new DomainException($field['label'].' is required.');
                $out[$key]=null;unset($visiting[$key]);return null;
            }
            $out[$key]=self::value($field,$v,$db,!empty($context['_allow_inactive_refs']));unset($visiting[$key]);return $out[$key];
        };
        foreach(array_keys($map) as $key)$resolve($key);return $out;
    }
    private static function value(array $field,mixed $v,$db,bool $allowInactive=false):mixed
    {
        switch($field['type']){
            case 'decimal':case 'number':
                if((!is_string($v)&&!is_int($v))||!preg_match('/^-?(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D',(string)$v))throw new DomainException('Invalid number: '.$field['label']);
                if($field['type']==='number'){
                    if(bccomp((string)$v,bcadd((string)$v,'0',0),6)!==0)throw new DomainException('A whole number is required: '.$field['label']);
                    return bcadd((string)$v,'0',0);
                }return (string)$v;
            case 'date':return Values::date($v);
            case 'time':if(!is_string($v)||!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/D',$v))throw new DomainException('Invalid time.');return $v;
            case 'datetime':
                if(!is_string($v)||!preg_match('/^(\d{4}-\d{2}-\d{2})[T ]((?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?)$/D',$v,$m))throw new DomainException('Invalid timestamp.');
                return Values::date($m[1]).'T'.$m[2];
            case 'boolean':if(!in_array($v,[true,false,'0','1',0,1],true))throw new DomainException('Invalid boolean.');return in_array($v,[true,'1',1],true);
            case 'select':if(!in_array($v,$field['options'],true))throw new DomainException('Invalid option.');return $v;
            case 'lot_reference':
                $v=Values::uuid(is_string($v)?$v:'');if(!$db->table('material_lots')->where(['id'=>$v,'plant_id'=>1])->countAllResults())throw new DomainException('Unknown material lot.');return $v;
            case 'supplier_reference':case 'equipment_reference':case 'location_reference':case 'personnel_reference':case 'material_reference':
                $table=match($field['type']){'supplier_reference'=>'suppliers','equipment_reference'=>'equipment','location_reference'=>'storage_locations','personnel_reference'=>'users','material_reference'=>'materials'};
                if(!is_scalar($v)||!ctype_digit((string)$v))throw new DomainException('Unknown reference.');
                $query=$db->table($table)->where('id',(int)$v);
                if(!$allowInactive)$query->where('active',1);
                if($table==='users'&&!$allowInactive)$query->where('deleted_at',null)->groupStart()->where('status',null)->orWhere('status !=','banned')->groupEnd();
                if(!$query->countAllResults())throw new DomainException('Reference is unknown or inactive.');return (int)$v;
            default:return Values::text($v,2000);
        }
    }

    public static function summarize(array $summary,array $rows,array $header=[]):array
    {
        $collections=[];
        foreach($rows as $row)foreach($row as $key=>$v)if($key!=='_table'){$collections[$key][]=$v;$collections[($row['_table']??'main').'.'.$key][]=$v;}
        $result=[];$map=array_column($summary,null,'key');$visiting=[];
        $resolve=function(string $key)use(&$resolve,&$result,&$visiting,$map,$collections,$header):mixed{
            if(array_key_exists($key,$result))return $result[$key];
            if(!isset($map[$key]))return $header[$key]??null;
            if(isset($visiting[$key]))throw new DomainException('Circular summary.');$visiting[$key]=true;$s=$map[$key];
            if(isset($s['formula'])){
                $f=new Formula($s['formula']);$values=$header;foreach($f->references() as $ref=>$kind)if($kind==='value')$values[$ref]=$resolve($ref);
                $result[$key]=$f->calculate($values,$collections);
            }else{
                $ref=(!empty($s['table'])?$s['table'].'.':'').$s['column'];
                if($s['op']==='COUNT')$result[$key]=count(array_filter($collections[$ref]??[],static fn($v)=>$v!==null&&$v!==''));
                else $result[$key]=(new Formula($s['op'].'('.$ref.')'))->calculate([],$collections);
            }
            unset($visiting[$key]);return $result[$key];
        };
        foreach(array_keys($map) as $key)$resolve($key);return $result;
    }
}
