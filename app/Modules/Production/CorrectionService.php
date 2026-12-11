<?php
declare(strict_types=1);
namespace App\Modules\Production;

use App\Modules\Core\{Access,Values,Transaction,Conflict,Forbidden};
use App\Modules\Forms\{PaperLayout,Schema,SheetLayout};
use App\Modules\Inventory\InventoryService;
use DomainException;

/** Corrections are explicit and versioned. A reversal never deletes genealogy. */
final class CorrectionService
{
    public function __construct(private $db){}
    private function assertCurrent(array $r, array $data): void
    {
        if($r['status']!=='submitted'||$r['reversed_at']!==null)throw new Conflict('Only an active submitted record can be corrected.');
        if((int)$r['version']!==(int)($data['version']??0))throw new Conflict('Record version changed.');
    }
    public function amend(object $user,string $id,array $data): array
    {
        Access::require($user,'ppm.amend');$id=Values::uuid($id);
        $reason=Values::text($data['reason']??null,500);$operation=Values::uuid((string)($data['operation_id']??''));
        $changes=$data['changes']??null;
        if(!is_array($changes)||!array_is_list($changes)||count($changes)<1||count($changes)>100)throw new DomainException('Provide 1–100 field changes.');
        $stock=new InventoryService($this->db);
        return Transaction::run($this->db,function()use($user,$id,$data,$reason,$changes,$operation,$stock){
            Transaction::graphLock($this->db);
            $r=(new RecordService($this->db))->get($user,$id);
            Access::department($this->db, $user, (int) $r['department_id'], 'ppm.amend');
            return $stock->once($user,$operation,['action'=>'amend','record_id'=>$id]+$data,function()use($user,$id,$data,$reason,$changes,$operation,$r){
                $this->assertCurrent($r, $data);
                $t=(new RecordService($this->db))->template($user,(int)$r['form_version_id']);
                $schema=$t['schema'];$protected=[];
                $paper = PaperLayout::load($schema['paper_layout'] ?? null);
                $printedLines = array_column($paper['pages'] ?? [], 'line_field');
                if($t['process_version_id']){
                    $pv=$this->db->table('process_versions')->where('id',$t['process_version_id'])->get()->getRowArray();
                    $process=Values::decode($pv['definition']);
                    foreach(array_merge($process['inputs'],$process['outputs']) as $m)
                        foreach($m as $name=>$value)if(str_ends_with($name,'_field')&&is_string($value)&&$value!=='')$protected[$value]=true;
                }
                $protected=Schema::protectedFields($schema,array_keys($protected));
                $h=$r['header'];$rows=$r['rows'];$seen=[];
                $definitions=array_column(Schema::tables($schema),null,'key');
                $headerFields=array_column($schema['header'],null,'key');$rowFields=array_column(Schema::columns($schema),null,'key');
                foreach($changes as $c){
                    if(!is_array($c)||!array_key_exists('value',$c))throw new DomainException('Invalid change.');
                    $scope=$c['scope']??'';$key=$c['key']??'';
                    if(!is_string($key)||!in_array($scope,['header','row'],true))throw new DomainException('Invalid change field.');
                    $index=$scope==='row'?(int)($c['row_index']??0):0;
                    if($scope==='row'&&($index<1||$index>count($rows)))throw new DomainException('Invalid row number.');
                    $field=$scope==='row'?($rowFields[$key]??null):($headerFields[$key]??null);
                    if(!$field)throw new DomainException('Unknown field.');
                    if (in_array($key, $printedLines, true)) throw new Conflict('Printed line numbers are assigned by the paper layout.');
                    if($scope==='row'&&!in_array($key,array_column($definitions[$rows[$index-1]['_table']??'main']['columns'],'key'),true))throw new DomainException('Field belongs to a different table.');
                    if(isset($field['formula']))throw new Conflict('Calculated fields are recomputed from their inputs.');
                    if(isset($protected[$key])||in_array($field['type'],['lot_reference','location_reference','supplier_reference'],true))throw new Conflict('Stock or genealogy-affecting fields require a controlled reversal and new submission.');
                    $fingerprint="$scope:$index:$key";
                    if(isset($seen[$fingerprint]))throw new DomainException('Duplicate change.');
                    $seen[$fingerprint]=true;
                    $validationField=$field;unset($validationField['visible_when']);
                    $validated=Schema::values([$validationField],[$key=>$c['value']],$this->db)[$key];
                    if($scope==='header')$h[$key]=$validated;
                    else $rows[$index-1][$key]=$validated;
                }
                $h=Schema::values($schema['header'],$h,$this->db,['user_id'=>$r['user_id'],'_allow_inactive_refs'=>true]);
                $sheet=SheetLayout::forSchema($schema)!==null;
                foreach($rows as &$row){
                    $table=$row['_table']??'main';
                    if($sheet&&SheetLayout::blank($definitions[$table]['columns'],$row))continue; // unused printed line
                    $row=Schema::values($definitions[$table]['columns'],$row,$this->db,$h+['user_id'=>$r['user_id'],'_allow_inactive_refs'=>true])+['_table'=>$table];
                }unset($row);
                $summary=Schema::summarize($schema['summary'],$rows,$h);
                // Audit the values actually persisted, including dependent fields cleared
                // by visibility rules and calculated fields changed by their inputs.
                $entries=$this->fieldChanges('header',0,$r['header'],$h);
                foreach($rows as $i=>$row)foreach($this->fieldChanges('row',$i+1,$r['rows'][$i],$row) as $entry)$entries[]=$entry;
                if(!$entries&&Values::canonical($summary)===Values::canonical($r['summary']))throw new DomainException('No values changed.');
                $version=(int)$r['version']+1;
                $this->db->table('form_records')->where('id',$id)->update(['header_json'=>Values::json($h),'summary_json'=>Values::json($summary),'version'=>$version]);
                foreach($rows as $i=>$row){unset($row['_table']);$this->db->table('form_record_rows')->where(['record_id'=>$id,'row_index'=>$i+1])->update(['values_json'=>Values::json($row)]);}
                $audit=['kind'=>'amend','from_version'=>(int)$r['version'],'to_version'=>$version,'fields'=>$entries,'summary_before'=>$r['summary'],'summary_after'=>$summary];
                $this->db->table('record_amendments')->insert(['id'=>$operation,'record_id'=>$id,'user_id'=>$user->id,'reason'=>$reason,'changes_json'=>Values::json($audit)]);
                Transaction::audit($this->db,(int)$user->id,'record.amend',$id,$audit+['reason'=>$reason]);
                return ['id'=>$id,'version'=>$version,'status'=>'submitted'];
            });
        });
    }

    private function fieldChanges(string $scope,int $index,array $before,array $after): array
    {
        $entries=[];
        foreach(array_keys($before+$after) as $key){
            if($key==='_table')continue;
            $old=$before[$key]??null;$new=$after[$key]??null;
            if($old!==$new)$entries[]=['scope'=>$scope,'row_index'=>$index,'key'=>$key,'before'=>$old,'after'=>$new];
        }
        return $entries;
    }

    public function reverse(object $user,string $id,array $data): array
    {
        Access::require($user,'ppm.amend');Access::require($user,'ppm.reverse');
        $id=Values::uuid($id);$operation=Values::uuid((string)($data['operation_id']??''));
        $reason=Values::text($data['reason']??null,500);$stock=new InventoryService($this->db);
        return Transaction::run($this->db,function()use($user,$id,$data,$operation,$reason,$stock){
            Transaction::graphLock($this->db);
            $r=(new RecordService($this->db))->get($user,$id);
            Access::department($this->db, $user, (int) $r['department_id'], 'ppm.amend', 'ppm.reverse');
            return $stock->once($user,$operation,['action'=>'reverse','record_id'=>$id]+$data,function()use($user,$id,$data,$operation,$reason,$stock,$r){
                $this->assertCurrent($r, $data);
                $actor=(int)$user->id;
                $events=$this->db->table('production_events')->where('record_id',$id)->get()->getResultArray();
                // Reject dependent usage, earlier dispatch or stock changes, active reservations,
                // or legacy events lacking their original location allocations.
                $outputs=[];$restores=[];
                foreach($events as $e){
                    foreach($this->db->table('production_event_outputs')->where('event_id',$e['id'])->get()->getResultArray() as $o){
                        $lot=$o['lot_id'];$actual=$stock->lot($lot);
                        $balance=$this->db->table('inventory_balances')->where('lot_id',$lot)->get()->getRowArray()['quantity']??'0';
                        if($actual['retired_at']!==null||bccomp($balance,$o['quantity'],6)!==0
                            ||$this->db->table('production_event_inputs')->where('lot_id',$lot)->countAllResults()
                            ||$this->db->table('shipment_items')->where('lot_id',$lot)->countAllResults()
                            ||$this->db->table('stock_reservations')->where(['lot_id'=>$lot,'status'=>'active'])->countAllResults()
                            ||$this->db->table('stock_ledger')->where('lot_id',$lot)->whereNotIn('movement_type',['production','transfer_in','transfer_out'])->countAllResults())
                            throw new Conflict('Output has downstream use, earlier dispatch, a reservation or other stock changes. Reversal requires a separate investigation.');
                        $outputs[]=['lot'=>$lot,'event'=>$e['id'],'quantity'=>$o['quantity'],'quality'=>$actual['quality_status']];
                    }
                    foreach($this->db->table('production_event_inputs')->where('event_id',$e['id'])->get()->getResultArray() as $i){
                        $moves=$this->db->table('stock_ledger')->where(['event_id'=>$e['id'],'lot_id'=>$i['lot_id'],'movement_type'=>'consumption'])->get()->getResultArray();
                        $total='0';foreach($moves as $m)$total=bcsub($total,$m['delta'],6);
                        if(bccomp($total,$i['quantity'],6)!==0)throw new Conflict('Original consumption locations cannot be reconstructed safely.');
                        foreach($moves as $m)$restores[]=$m;
                    }
                }
                foreach($outputs as $o){
                    $balances=$this->db->table('location_balances')->where('lot_id',$o['lot'])->where('quantity >',0)->get()->getResultArray();
                    foreach($balances as $b)$stock->move($o['lot'],(int)$b['location_id'],bcsub('0',$b['quantity'],6),'reversal',$actor,$reason,$o['event'],$operation);
                    $this->db->table('material_lots')->where('id',$o['lot'])->update(['quality_status'=>'rejected','retired_at'=>gmdate('Y-m-d H:i:s')]);
                    $this->db->table('quality_checks')->insert(['lot_id'=>$o['lot'],'user_id'=>$actor,'previous_status'=>$o['quality'],'new_status'=>'rejected','reason'=>'Retired by record reversal: '.$reason]);
                }
                foreach($restores as $m)$stock->move($m['lot_id'],(int)$m['location_id'],bcsub('0',$m['delta'],6),'reversal',$actor,$reason,$m['event_id'],$operation);
                $version=(int)$r['version']+1;
                $this->db->table('form_records')->where('id',$id)->update(['reversed_at'=>gmdate('Y-m-d H:i:s'),'reversed_by'=>$actor,'reversal_reason'=>$reason,'version'=>$version]);
                $audit=['kind'=>'reverse','from_version'=>(int)$r['version'],'to_version'=>$version,'retired_lots'=>array_column($outputs,'lot')];
                $this->db->table('record_amendments')->insert(['id'=>$operation,'record_id'=>$id,'user_id'=>$actor,'reason'=>$reason,'changes_json'=>Values::json($audit)]);
                $this->db->query('UPDATE plants SET graph_revision=graph_revision+1 WHERE id=1');
                Transaction::audit($this->db,$actor,'record.reverse',$id,$audit+['reason'=>$reason]);
                return ['id'=>$id,'version'=>$version,'status'=>'reversed'];
            });
        });
    }
}
