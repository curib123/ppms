<?php
namespace App\Commands;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use App\Modules\Core\{Values,Conflict};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Production\{RecordService,FollowupService,CorrectionService};
use App\Modules\Traceability\TraceService;
use App\Modules\Inventory\InventoryService;
use App\Modules\Distribution\DistributionService;

final class Smoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:smoke';
    protected $description='Run production, graph and inventory integration checks on a disposable MySQL test database.';
    private function check(bool $ok,string $message):void{if(!$ok)throw new \RuntimeException($message);}
    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){
            CLI::error('Use a disposable ppms_test* database and PPMS_INTEGRATION_TEST=1.');return EXIT_ERROR;
        }
        $actor=new class {
            public int $id=1;public string $username='integration-test';
            public function can(string $p):bool{return true;}
            public function inGroup(string ...$g):bool{return true;}
            public function isActivated():bool{return true;}
            public function isBanned():bool{return false;}
        };
        try{
            $config=new ConfigurationService($db);$records=new RecordService($db);$quality=new FollowupService($db);$trace=new TraceService($db);
            $prefix='smoke_'.bin2hex(random_bytes(4));
            $dept=$config->master($actor,'departments',['code'=>$prefix,'name'=>'Test department']);
            $raw=$config->master($actor,'materials',['code'=>$prefix.'_raw','name'=>'Test raw','unit'=>'kg']);
            $mid=$config->master($actor,'materials',['code'=>$prefix.'_mid','name'=>'Test intermediate','unit'=>'kg']);
            $finished=$config->master($actor,'materials',['code'=>$prefix.'_finished','name'=>'Test finished','unit'=>'kg','dispatchable'=>true]);
            $qty=['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true];
            $code=['key'=>'code','label'=>'Lot code','type'=>'text','required'=>true];
            $lot=['key'=>'source','label'=>'Source lot','type'=>'lot_reference','required'=>true];
            $publish=function(string $key,array $columns,array $process,bool $review=false)use($config,$actor,$prefix,$dept){
                return $config->publish($actor,['template_key'=>$prefix.'_'.$key,'document_number'=>'TEST','title'=>'Test '.$key,'department_id'=>$dept,'schema'=>['header'=>[['key'=>'remarks','label'=>'Remarks','type'=>'text']],'columns'=>$columns,'summary'=>[['key'=>'total','label'=>'Total','op'=>'SUM','column'=>'qty']]],'process'=>$process,'review_enabled'=>$review]);
            };
            $receipt=$publish('receipt',[$qty,$code],['outputs'=>[['material_id'=>$raw,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'released']]]);
            $transform=$publish('transform',[$lot,$qty,$code],['inputs'=>[['material_id'=>$raw,'lot_field'=>'source','quantity_field'=>'qty']],'outputs'=>[['material_id'=>$mid,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'released']]],true);
            $finish=$publish('finish',[$lot,$qty,$code],['inputs'=>[['material_id'=>$mid,'lot_field'=>'source','quantity_field'=>'qty']],'outputs'=>[['material_id'=>$finished,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'pending']]]);
            $create=function(int $tid,array $rows)use($records,$actor){
                $payload=['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$tid,'production_date'=>'2026-12-02','header'=>[],'rows'=>$rows];
                $draft=$records->saveDraft($actor,$payload);
                $this->check($records->saveDraft($actor,$payload)===$draft,'Draft retry was not idempotent.');
                return $draft;
            };
            $submit=function(array $draft)use($records,$actor){
                $payload=['version'=>$draft['version'],'operation_id'=>Values::uuid()];
                $result=$records->submit($actor,$draft['id'],$payload);
                $this->check($result['status']==='submitted'&&$records->submit($actor,$draft['id'],$payload)===$result,'Submission retry failed.');
                return $result;
            };
            $lotId=fn($code)=>$db->table('material_lots')->where('code',$code)->get()->getRowArray()['id'];
            $balance=fn($id)=>$db->table('inventory_balances')->where('lot_id',$id)->get()->getRowArray()['quantity'];
            $a=$submit($create($receipt,[['qty'=>'10.5','code'=>$prefix.'A']]));
            $root=$lotId($prefix.'A');
            $b=$submit($create($transform,[['source'=>$root,'qty'=>'3.25','code'=>$prefix.'B'],['source'=>$root,'qty'=>'2.25','code'=>$prefix.'C']]));
            $bLot=$lotId($prefix.'B');$cLot=$lotId($prefix.'C');
            $this->check(bccomp($balance($root),'5',6)===0,'Balance not reconciled.');
            $this->check($db->table('review_actions')->where('record_id',$b['id'])->countAllResults()===0,'Unexpected required review.');
            $quality->review($actor,$b['id'],['version'=>$b['version'],'action'=>'checked','position'=>'Test supervisor','remarks'=>'Optional follow-up']);
            $this->check($records->get($actor,$b['id'])['status']==='submitted','Review mutated submission status.');
            $c=$submit($create($finish,[['source'=>$bLot,'qty'=>'1','code'=>$prefix.'D']]));
            $dLot=$lotId($prefix.'D');
            $this->check($db->table('material_lots')->where('id',$dLot)->get()->getRowArray()['quality_status']==='pending','Release policy ignored.');
            $bad=$create($transform,[['source'=>$root,'qty'=>'4','code'=>$prefix.'ROLLBACK1'],['source'=>$root,'qty'=>'4','code'=>$prefix.'ROLLBACK2']]);
            try{$submit($bad);throw new \RuntimeException('Insufficient stock was accepted.');}catch(Conflict){}
            $this->check(bccomp($balance($root),'5',6)===0,'Failed submission deducted stock.');
            $this->check($db->table('material_lots')->where('code',$prefix.'ROLLBACK1')->countAllResults()===0,'Failed submission generated output.');
            $this->check($records->get($actor,$bad['id'])['status']==='draft','Failed submission posted draft.');
            $allNodes=[];$allEdges=[];$cursor=null;$pages=0;
            do{
                $page=$trace->page($actor,$root,'forward',1,$cursor);
                foreach($page['nodes'] as $n){$this->check(!isset($allNodes[$n['id']]),'Duplicate traversal node.');$allNodes[$n['id']]=true;}
                foreach($page['edges'] as $e){$this->check(!isset($allEdges[$e['id']]),'Duplicate traversal edge.');$allEdges[$e['id']]=true;}
                $cursor=$page['next_cursor'];$this->check(++$pages<30,'Traversal did not terminate.');
            }while($cursor!==null);
            $this->check(count($allNodes)===4&&count($allEdges)===3&&isset($allNodes[$cLot],$allNodes[$dLot]),'Forward traversal incorrect.');
            $back=$trace->page($actor,$dLot,'backward',100);
            $this->check(count($back['nodes'])===3&&count($back['edges'])===2,'Backward traversal incorrect.');
            $cursor=$trace->page($actor,$root,'forward',1)['next_cursor'];
            $quality->quality($actor,$dLot,['status'=>'held','reason'=>'Integration check']);
            try{$trace->page($actor,$root,'forward',1,$cursor);throw new \RuntimeException('Stale traversal accepted.');}catch(Conflict){}
            $this->check($trace->audit($actor)['acyclic'],'Graph integrity failed.');
            $stock=new InventoryService($db);$distribution=new DistributionService($db);
            $destination=$stock->createLocation($actor,['code'=>$prefix.'_store','name'=>'Test warehouse']);
            $transfer=['operation_id'=>Values::uuid(),'kind'=>'transfer','lot_id'=>$root,'location_id'=>1,'target_location_id'=>$destination,'quantity'=>'2','reason'=>'Test transfer'];
            $moved=$stock->operation($actor,$transfer);
            $this->check($stock->operation($actor,$transfer)===$moved&&bccomp($balance($root),'5',6)===0,'Transfer duplicated or changed global balance.');
            $reserve=['operation_id'=>Values::uuid(),'kind'=>'reserve','lot_id'=>$root,'location_id'=>$destination,'quantity'=>'1.5','reason'=>'Test reservation'];
            $stock->operation($actor,$reserve);
            try{$stock->operation($actor,['operation_id'=>Values::uuid(),'kind'=>'transfer','lot_id'=>$root,'location_id'=>$destination,'target_location_id'=>1,'quantity'=>'1','reason'=>'Reserved stock test']);throw new \RuntimeException('Reserved stock was consumed.');}catch(Conflict){}
            $stock->operation($actor,['operation_id'=>Values::uuid(),'kind'=>'release_reservation','reservation_id'=>$reserve['operation_id'],'lot_id'=>$root,'location_id'=>$destination,'reason'=>'Release test']);
            $quality->quality($actor,$dLot,['status'=>'released','reason'=>'Test release']);
            $customer=$config->master($actor,'customers',['code'=>$prefix.'_customer','name'=>'Test customer']);
            $shipment=['operation_id'=>Values::uuid(),'reference'=>$prefix.'_shipment','customer_id'=>$customer,'shipped_on'=>'2026-12-02','items'=>[['lot_id'=>$dLot,'location_id'=>1,'quantity'=>'0.5']]];
            $posted=$distribution->dispatch($actor,$shipment);
            $this->check($distribution->dispatch($actor,$shipment)===$posted&&bccomp($balance($dLot),'0.5',6)===0,'Dispatch was not atomic or idempotent.');
            $case=$distribution->recall($actor,['operation_id'=>Values::uuid(),'lot_id'=>$root,'reason'=>'Mock recall']);
            $this->check($case['affected_lots']===4&&$case['shipment_lines']===1,'Recall coverage failed.');
            $this->check($stock->reconcile($actor)['reconciled'],'Stock ledger reconciliation failed.');
            $corrections=new CorrectionService($db);
            $amend=['version'=>$b['version'],'operation_id'=>Values::uuid(),'reason'=>'Correct monitoring note','changes'=>[['scope'=>'header','key'=>'remarks','value'=>'Corrected note']]];
            $amended=$corrections->amend($actor,$b['id'],$amend);
            $this->check($corrections->amend($actor,$b['id'],$amend)===$amended&&$records->get($actor,$b['id'])['header']['remarks']==='Corrected note','Audited amendment failed.');
            try{$corrections->amend($actor,$b['id'],['version'=>$amended['version'],'operation_id'=>Values::uuid(),'reason'=>'Bad change','changes'=>[['scope'=>'row','row_index'=>1,'key'=>'qty','value'=>'1']]]);throw new \RuntimeException('Stock-affecting amendment was accepted.');}catch(Conflict){}
            try{$corrections->reverse($actor,$a['id'],['version'=>$a['version'],'operation_id'=>Values::uuid(),'reason'=>'Used lot']);throw new \RuntimeException('Consumed output reversal was accepted.');}catch(Conflict){}
            $unused=$submit($create($receipt,[['qty'=>'2','code'=>$prefix.'UNUSED']]));
            $unusedLot=$lotId($prefix.'UNUSED');
            $reversed=$corrections->reverse($actor,$unused['id'],['version'=>$unused['version'],'operation_id'=>Values::uuid(),'reason'=>'Duplicate test receipt']);
            $this->check($reversed['status']==='reversed'&&bccomp($balance($unusedLot),'0',6)===0&&$records->get($actor,$unused['id'])['reversed_at']!==null,'Controlled reversal failed.');
            $this->check($stock->reconcile($actor)['reconciled'],'Ledger mismatch after reversal.');
            $reports=new \App\Modules\Reporting\SummaryReportService($db);
            $reports->publish($actor,'egg',['accepted'=>[['form_version_id'=>$receipt,'section'=>'rows','field'=>'qty','op'=>'SUM','factor'=>'1']]]);
            $report=$reports->monthly($actor,'egg','2026-12');
            $this->check($report['days'][1]['accepted']==='10.500000'&&$report['days'][1]['cracked']===null,'Monthly summary included reversed or unmapped data.');
            $xlsx=\App\Modules\Reporting\NativeExport::bytes('xlsx','Test report',['Month'=>'2026-12'],['Metric','Value'],[['Test','10.500000']]);
            $pdf=\App\Modules\Reporting\NativeExport::bytes('pdf','Test report',['Month'=>'2026-12'],['Metric','Value'],[['Test','10.500000']]);
            $this->check(str_starts_with($xlsx,'PK')&&str_starts_with($pdf,'%PDF-'),'Native report export failed.');
            CLI::write('MySQL production, review, idempotency, rollback, graph, cursor, stock, recall, corrections and native report smoke checks passed.','green');
            return EXIT_SUCCESS;
        }catch(\Throwable $e){CLI::error($e->getMessage());CLI::error($e->getTraceAsString());return EXIT_ERROR;}
    }
}
