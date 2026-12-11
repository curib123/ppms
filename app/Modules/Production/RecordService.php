<?php
declare(strict_types=1);
namespace App\Modules\Production;

use App\Modules\Core\{Access,Values,Transaction,Conflict,Forbidden};
use App\Modules\Forms\{PaperLayout,Schema,SheetLayout};
use App\Modules\Traceability\Graph;
use App\Modules\Inventory\{InventoryService,LotState};
use DomainException;

final class RecordService
{
    public function __construct(private $db){}
    public function template(object $user,int $id): array
    {
        Access::require($user,'ppm.read');
        $t=$this->db->table('form_versions v')->select('v.*,t.title,t.document_number,t.template_key,t.department_id')->join('form_templates t','t.id=v.template_id')->where('v.id',$id)->get()->getRowArray();
        if(!$t)throw new DomainException('Template version not found.');
        if($t['status']==='draft'&&!$user->can('ppm.configure'))throw new Forbidden('Unpublished template.');
        Access::department($this->db,$user,(int)$t['department_id']);
        $t['schema']=Values::decode($t['schema_json']);unset($t['schema_json']);
        $t['process']=null;
        if($t['process_version_id']){$definition=$this->db->table('process_versions')->where('id',$t['process_version_id'])->get()->getRowArray();$t['process']=Values::decode($definition['definition']);}
        return $t;
    }

    public function newDraftTemplate(object $user, int $id): array
    {
        Access::require($user, 'ppm.submit');
        $template = $this->template($user, $id);
        Access::department($this->db, $user, (int) $template['department_id'], 'ppm.submit');
        $this->requireCurrentPublished($template);
        return $template;
    }

    private function requireCurrentPublished(array $template): void
    {
        $current = $this->db->table('form_versions v')->select('v.id')
            ->join('form_templates t', 't.id=v.template_id')
            ->join('departments d', 'd.id=t.department_id')
            ->where(['v.template_id' => $template['template_id'], 'v.status' => 'published', 't.active' => 1, 'd.active' => 1])
            ->orderBy('v.revision', 'DESC')->get(1)->getRowArray();
        if (!$current || (int) $current['id'] !== (int) $template['id']) {
            throw new Conflict('This form revision is no longer available for new records. Choose a current published form.');
        }
    }
    public function get(object $user,string $id): array
    {
        Access::require($user,'ppm.read');
        $id=Values::uuid($id);
        $r=$this->db->table('form_records r')->select('r.*,t.department_id,t.title,t.document_number,v.revision,v.review_enabled')->join('form_versions v','v.id=r.form_version_id')->join('form_templates t','t.id=v.template_id')->where('r.id',$id)->get()->getRowArray();
        if(!$r)throw new DomainException('Record not found.');
        Access::department($this->db,$user,(int)$r['department_id']);
        if($r['status']==='draft'&&(int)$r['user_id']!==(int)$user->id&&!$user->can('ppm.configure'))throw new Forbidden('Draft belongs to another user.');
        $r['header']=Values::decode($r['header_json']);$r['summary']=Values::decode($r['summary_json']);
        unset($r['header_json'],$r['summary_json']);
        $r['rows']=[];$r['tables']=[];
        foreach($this->db->table('form_record_rows')->where('record_id',$id)->orderBy('row_index')->get()->getResultArray() as $stored){
            $row=Values::decode($stored['values_json']);$table=$stored['table_key'];
            $r['rows'][]=$row+['_table'=>$table];$r['tables'][$table][]=$row;
        }
        return $r;
    }
    public function saveDraft(object $user,array $data): array
    {
        Access::require($user,'ppm.submit');
        $id=Values::uuid(isset($data['id'])?(string)$data['id']:null);
        $tid=(int)($data['form_version_id']??0);$t=$this->template($user,$tid);
        $date=Values::date($data['production_date']??null);
        $header=$data['header']??[];$rows=$data['rows']??[];
        $definitions=array_column(Schema::tables($t['schema']),null,'key');
        if(isset($data['tables'])){
            if(!is_array($data['tables'])||!empty($data['rows']))throw new DomainException('Use either rows or tables, not both.');
            $rows=[];
            foreach($data['tables'] as $key=>$tableRows){
                if(!isset($definitions[$key])||!is_array($tableRows)||!array_is_list($tableRows))throw new DomainException('Invalid production table.');
                foreach($tableRows as $row){if(!is_array($row))throw new DomainException('Invalid row.');$row['_table']=$key;$rows[]=$row;}
            }
        }
        if(!is_array($header)||!is_array($rows)||!array_is_list($rows)||count($rows)>500||strlen(Values::json([$header,$rows]))>2000000)throw new DomainException('Invalid or oversized draft.');
        $counts=[];
        foreach($rows as $row){
            if(!is_array($row))throw new DomainException('Invalid row.');$key=$row['_table']??'main';
            if(!is_string($key)||!isset($definitions[$key]))throw new DomainException('Unknown production table.');
            $counts[$key]=($counts[$key]??0)+1;
            if($counts[$key]>($definitions[$key]['max_rows']??500))throw new DomainException('Too many rows in '.$definitions[$key]['label'].'.');
        }
        // Canonical table order keeps displayed row numbers aligned with provenance and amendments.
        $ordered=[];foreach(array_keys($definitions) as $key)foreach($rows as $row)if(($row['_table']??'main')===$key)$ordered[]=$row;
        $paper = PaperLayout::load($t['schema']['paper_layout'] ?? null);
        $rows = $paper ? PaperLayout::placeRows($paper, $definitions, $ordered) : $ordered;
        if(SheetLayout::forSchema($t['schema']))$rows=SheetLayout::trimRows($definitions,$rows);
        $header=Schema::defaults($t['schema']['header'],$header,['user_id'=>$user->id]);
        foreach($rows as &$row)$row=Schema::defaults($definitions[$row['_table']??'main']['columns'],$row,['user_id'=>$user->id]);unset($row);
        $preview=$this->preview($t['schema'],$header,$rows,(int)$user->id);
        $draftSummary = $paper ? Values::json($preview['summary'] ?? new \stdClass()) : '{}';
        return Transaction::run($this->db,function()use($user,$data,$id,$tid,$t,$date,$header,$rows,$preview,$draftSummary){
            Transaction::graphLock($this->db);
            Access::department($this->db, $user, (int) $t['department_id'], 'ppm.read', 'ppm.submit');
            return $this->idempotent($user,$data,function()use($user,$data,$id,$tid,$t,$date,$header,$rows,$preview,$draftSummary){
                $existing=$this->db->query('SELECT * FROM form_records WHERE id=? FOR UPDATE',[$id])->getRowArray();
                $record=['production_date'=>$date,'header_json'=>Values::json($header),'summary_json'=>$draftSummary];
                if($existing){
                    if((int)$existing['user_id']!==(int)$user->id)throw new Forbidden('Cannot edit another user record.');
                    if($existing['status']!=='draft'||(int)$existing['form_version_id']!==$tid||(int)($data['version']??0)!==(int)$existing['version'])throw new Conflict('Record changed, submitted, or template differs.');
                    $version=(int)$existing['version']+1;$record['version']=$version;
                    $this->db->table('form_records')->where('id',$id)->update($record);
                    $this->db->table('form_record_rows')->where('record_id',$id)->delete();
                }else{
                    if(isset($data['version'])&&(int)$data['version']!==0)throw new Conflict('Draft does not exist.');
                    $this->requireCurrentPublished($t);
                    $version=1;
                    $this->db->table('form_records')->insert($record+['id'=>$id,'user_id'=>$user->id,'form_version_id'=>$tid,'version'=>$version,'status'=>'draft']);
                }
                foreach($rows as $i=>$row){
                    $key=$row['_table']??'main';unset($row['_table']);
                    $this->db->table('form_record_rows')->insert(['record_id'=>$id,'row_index'=>$i+1,'table_key'=>$key,'values_json'=>Values::json($row)]);
                }
                Transaction::audit($this->db,(int)$user->id,'record.draft',$id,['version'=>$version]);
                return ['id'=>$id,'version'=>$version,'status'=>'draft','preview'=>$preview];
            });
        });
    }
    public function submit(object $user,string $id,array $data): array
    {
        Access::require($user,'ppm.submit');$id=Values::uuid($id);
        return Transaction::run($this->db,function()use($user,$id,$data){
            Transaction::graphLock($this->db);
            $r=$this->get($user,$id);
            Access::department($this->db, $user, (int) $r['department_id'], 'ppm.submit');
            return $this->idempotent($user,['record_id'=>$id,'action'=>'submit']+$data,function()use($user,$id,$data,$r){
                if((int)$r['user_id']!==(int)$user->id)throw new Forbidden('Only the submitting personnel may post this draft.');
                if($r['status']!=='draft'||(int)$r['version']!==(int)($data['version']??0))throw new Conflict('Draft version no longer current.');
                $t=$this->template($user,(int)$r['form_version_id']);$schema=$t['schema'];
                $header=Schema::values($schema['header'],$r['header'],$this->db,['user_id'=>$user->id]);
                $definitions=array_column(Schema::tables($schema),null,'key');$counts=[];
                foreach($r['rows'] as $row)$counts[$row['_table']??'main']=($counts[$row['_table']??'main']??0)+1;
                foreach($definitions as $key=>$definition){
                    $count=$counts[$key]??0;
                    if($count<($definition['min_rows']??0)||$count>($definition['max_rows']??500))throw new DomainException('Check the number of rows in '.$definition['label'].'.');
                }
                $rows=[];$process=null;$sheet=SheetLayout::forSchema($schema)!==null;
                if($t['process_version_id']){
                    $p=$this->db->table('process_versions')->where('id',$t['process_version_id'])->get()->getRowArray();
                    $process=Values::decode($p['definition']);
                }
                foreach($r['rows'] as $i=>$row){
                    $key=$row['_table']??'main';
                    if(!isset($definitions[$key]))throw new DomainException('Record contains an unknown table.');
                    // An unused printed line between entries is not a production row.
                    if($sheet&&SheetLayout::blank($definitions[$key]['columns'],$row))continue;
                    $row=Schema::values($definitions[$key]['columns'],$row,$this->db,$header+['user_id'=>$user->id]);$rows[]=$row+['_table'=>$key];
                    $this->db->table('form_record_rows')->where(['record_id'=>$id,'row_index'=>$i+1])->update(['values_json'=>Values::json($row)]);
                    if($process!==null){
                        $mapped=[];foreach(['inputs','outputs'] as $kind)$mapped[$kind]=array_values(array_filter($process[$kind],static fn($m)=>($m['table']??'main')===$key));
                        if($mapped['inputs']||$mapped['outputs'])$this->postRow($r,$i+1,$row,(int)$t['process_version_id'],$mapped,$key);
                    }
                }
                if($sheet&&!$rows&&SheetLayout::blank($schema['header'],$header))throw new DomainException('Enter at least one value before submitting.');
                $summary=Schema::summarize($schema['summary'],$rows,$header);$version=(int)$r['version']+1;
                $this->db->table('form_records')->where('id',$id)->update(['status'=>'submitted','version'=>$version,'header_json'=>Values::json($header),'summary_json'=>Values::json($summary),'submitted_at'=>gmdate('Y-m-d H:i:s')]);
                if($process!==null)$this->db->query('UPDATE plants SET graph_revision=graph_revision+1 WHERE id=1');
                Transaction::audit($this->db,(int)$user->id,'record.submit',$id,['version'=>$version]);
                // No optional reviewer action is required to commit.
                return ['id'=>$id,'version'=>$version,'status'=>'submitted','summary'=>$summary];
            });
        });
    }
    public function withDraftPreview(array $schema, array $record): array
    {
        if ($record['status'] !== 'draft') {
            return $record;
        }

        $calculated = static fn (array $fields): array => array_column(
            array_filter($fields, static fn (array $field): bool => isset($field['formula'])),
            null,
            'key',
        );
        $headerFields = $calculated($schema['header']);
        $tableFields = [];
        foreach (Schema::tables($schema) as $table) {
            $tableFields[$table['key']] = $calculated($table['columns']);
        }
        if (!$schema['summary'] && !$headerFields && !array_filter($tableFields)) {
            return $record;
        }

        $preview = $this->preview($schema, $record['header'], $record['rows'], (int) $record['user_id']);
        if (isset($preview['error'])) {
            return $record;
        }

        $record['summary'] = $preview['summary'];
        $record['header'] = array_replace($record['header'], array_intersect_key($preview['header'], $headerFields));
        $record['tables'] = [];
        foreach ($record['rows'] as $index => $row) {
            $key = $row['_table'];
            $row = array_replace($row, array_intersect_key($preview['rows'][$index], $tableFields[$key]));
            $record['rows'][$index] = $row;
            unset($row['_table']);
            $record['tables'][$key][] = $row;
        }
        return $record;
    }

    /** Preview uses the same decimal engine as submission, with required checks deferred. */
    private function preview(array $schema,array $header,array $rows,int $user):array
    {
        $optional=static function(array $fields):array{return array_map(static function($field){$field['required']=false;return $field;},$fields);};
        try{
            $header=Schema::values($optional($schema['header']),$header,$this->db,['user_id'=>$user]);
            $tables=array_column(Schema::tables($schema),null,'key');$out=[];
            foreach($rows as $row){$key=$row['_table']??'main';$out[]=Schema::values($optional($tables[$key]['columns']),$row,$this->db,$header+['user_id'=>$user])+['_table'=>$key];}
            return ['header'=>$header,'rows'=>$out,'summary'=>Schema::summarize($schema['summary'],$out,$header)];
        }catch(DomainException $error){return ['error'=>$error->getMessage()];}
    }

    private function idempotent(object $user,array $data,callable $work): array
    {
        if(empty($data['operation_id']))return $work();
        $op=Values::uuid((string)$data['operation_id']);$hash=Values::fingerprint($data);
        $prior=$this->db->table('sync_operations')->where(['user_id'=>$user->id,'operation_id'=>$op])->get()->getRowArray();
        if($prior){
            if(!hash_equals($prior['request_hash'],$hash))throw new Conflict('Operation ID was reused for a different request.');
            return Values::canonical(Values::decode($prior['response_json']));
        }
        $result=Values::canonical($work());
        $this->db->table('sync_operations')->insert(['user_id'=>$user->id,'operation_id'=>$op,'request_hash'=>$hash,'response_json'=>Values::json($result)]);
        return $result;
    }
    private function postRow(array $r,int $number,array $row,int $pv,array $process,string $table='main'): void
    {
        $event=Values::uuid();$inputs=[];$allocations=[];$stock=new InventoryService($this->db);
        foreach($process['inputs'] as $m){
            $lot=Values::uuid((string)($row[$m['lot_field']]??''));
            $qty=$this->mappedQuantity($row,$m);
            $actual=$this->db->query('SELECT l.*,b.quantity FROM material_lots l JOIN inventory_balances b ON b.lot_id=l.id WHERE l.id=? AND l.plant_id=1 FOR UPDATE',[$lot])->getRowArray();
            if(!$actual||(int)$actual['material_id']!==$m['material_id'])throw new DomainException('Input lot is unavailable or is not the mapped material.');
            LotState::assertUsable($actual,$r['production_date']);
            $location=isset($m['location_field'])&&$m['location_field']!==''?(int)($row[$m['location_field']]??0):1;
            $stock->location($location);
            $total=bcadd($allocations[$lot][$location]??'0',$qty,6);
            if(bccomp($stock->available($lot,$location),$total,6)<0)throw new Conflict('Insufficient material balance for '.$actual['code'].' at the selected location.');
            $allocations[$lot][$location]=$total;
            $inputs[$lot]=bcadd($inputs[$lot]??'0',$qty,6);
        }
        $this->db->table('production_events')->insert(['id'=>$event,'record_id'=>$r['id'],'row_index'=>$number,'process_version_id'=>$pv,'table_key'=>$table]);
        foreach($inputs as $lot=>$qty){
            $this->db->table('production_event_inputs')->insert(['event_id'=>$event,'lot_id'=>$lot,'quantity'=>$qty]);
            foreach($allocations[$lot] as $location=>$amount)$stock->move($lot,(int)$location,bcsub('0',$amount,6),'consumption',(int)$r['user_id'],'Production input',$event);
            $this->db->table('inventory_movements')->insert(['event_id'=>$event,'lot_id'=>$lot,'movement_type'=>'consumption','quantity'=>$qty]);
        }
        foreach($process['outputs'] as $m){
            if(!$this->db->table('materials')->where(['id'=>$m['material_id'],'active'=>1])->countAllResults())throw new DomainException('Output material is archived or unavailable.');
            $lot=Values::uuid();$qty=$this->mappedQuantity($row,$m);
            $code=isset($m['code_rule'])?$this->productionCode($m['code_rule'],$r['production_date'],(int)$m['material_id']):($m['code_field']!==''?Values::text($row[$m['code_field']]??null,160):'LOT-'.strtoupper($lot));
            if($this->db->table('material_lots')->where(['plant_id'=>1,'code'=>$code])->countAllResults())throw new Conflict('Duplicate output lot code: '.$code);
            $expiry=$row[$m['expiry_field']]??null;
            if($expiry!==null&&$expiry<$r['production_date'])throw new DomainException('Output expiry precedes production.');
            $this->db->table('material_lots')->insert(['id'=>$lot,'plant_id'=>1,'material_id'=>$m['material_id'],'code'=>$code,'quality_status'=>($m['release_policy']??'')==='released'?'released':'pending','supplier_id'=>$row[$m['supplier_field']]??null,'supplier_code'=>$row[$m['supplier_code_field']]??null,'expires_on'=>$expiry]);
            $this->db->table('production_event_outputs')->insert(['event_id'=>$event,'lot_id'=>$lot,'quantity'=>$qty]);
            $location=isset($m['location_field'])&&$m['location_field']!==''?(int)($row[$m['location_field']]??0):1;
            $stock->move($lot,$location,$qty,'production',(int)$r['user_id'],'Production output',$event);
            $this->db->table('inventory_movements')->insert(['event_id'=>$event,'lot_id'=>$lot,'movement_type'=>'production','quantity'=>$qty]);
            foreach($inputs as $parent=>$unused){
                if(Graph::reachable($lot,$parent,fn($node)=>array_column($this->db->table('lot_trace_edges')->select('child_lot_id')->where('parent_lot_id',$node)->get()->getResultArray(),'child_lot_id')))throw new Conflict('Traceability cycle rejected.');
                $this->db->table('lot_trace_edges')->insert(['parent_lot_id'=>$parent,'child_lot_id'=>$lot,'production_event_id'=>$event]);
            }
        }
    }
    private function mappedQuantity(array $row,array $mapping):string
    {
        $qty=Values::quantity($row[$mapping['quantity_field']]??null);
        $factor=Values::quantity($mapping['quantity_factor']??'1');
        $exact=bcmul($qty,$factor,12);$converted=bcmul($qty,$factor,6);
        if(bccomp($exact,$converted,12)!==0)throw new DomainException('Unit conversion exceeds six-decimal inventory precision.');
        return Values::quantity($converted);
    }
    /** Called under the plant lock; one transactional counter per prefix/date. */
    private function productionCode(array $rule,string $date,int $material):string
    {
        $prefix=Values::text($rule['prefix']??null,40);$format=$rule['date_format']??'Ymd';$digits=(int)($rule['digits']??4);
        if(!preg_match('/^[A-Za-z0-9_-]+$/D',$prefix)||!in_array($format,['Ymd','ymd','Ym','none'],true)||$digits<3||$digits>8)throw new DomainException('Invalid production code rule.');
        $stamp=$format==='none'?'':(new \DateTimeImmutable($date))->format($format);$base=$prefix.($stamp!==''?'-'.$stamp:'');
        $scope=hash('sha256',$base); // Shared prefixes cannot generate conflicting lot codes.
        $counter=$this->db->table('production_code_counters')->where('scope_hash',$scope)->get()->getRowArray();
        $number=(int)($counter['next_number']??1);
        do{
            if(strlen((string)$number)>$digits)throw new DomainException('Production code sequence is exhausted.');
            $code=$base.'-'.str_pad((string)$number,$digits,'0',STR_PAD_LEFT);$number++;
        }while($this->db->table('material_lots')->where(['plant_id'=>1,'code'=>$code])->countAllResults());
        if($counter)$this->db->table('production_code_counters')->where('scope_hash',$scope)->update(['next_number'=>$number]);
        else $this->db->table('production_code_counters')->insert(['scope_hash'=>$scope,'next_number'=>$number]);
        return $code;
    }
}
