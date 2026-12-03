<?php
declare(strict_types=1);
namespace App\Commands;

use App\Modules\Core\{Conflict,Transaction,Values};
use App\Modules\Distribution\DistributionService;
use App\Modules\Forms\ConfigurationService;
use App\Modules\Inventory\InventoryService;
use App\Modules\Production\RecordService;
use CodeIgniter\CLI\{BaseCommand,CLI};

final class RecallRegression extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:recall-regression';
    protected $description='Verify live recall containment, immutable snapshots and rollback on a disposable MySQL database.';

    private function check(bool $ok,string $message): void
    {
        if(!$ok)throw new \RuntimeException($message);
    }

    private function rejects(callable $work,string $type,string $message): void
    {
        try{$work();}
        catch(\Throwable $error){if($error instanceof $type)return;throw $error;}
        throw new \RuntimeException($message);
    }

    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){
            CLI::error('Use a disposable ppms_test* database and PPMS_INTEGRATION_TEST=1.');
            return EXIT_ERROR;
        }
        $actor=new class {
            public int $id=1;public string $username='recall-regression';
            public function can(string $permission):bool{return true;}
            public function inGroup(string ...$groups):bool{return true;}
            public function isActivated():bool{return true;}
            public function isBanned():bool{return false;}
        };
        try{
            $config=new ConfigurationService($db);$records=new RecordService($db);$distribution=new DistributionService($db);
            $prefix='recall_'.bin2hex(random_bytes(4));
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
            $department=$config->master($actor,'departments',['code'=>$prefix,'name'=>'Recall regression']);
            $material=$config->master($actor,'materials',['code'=>$prefix,'name'=>'Recall regression product','unit'=>'kg','dispatchable'=>true]);
            $customer=$config->master($actor,'customers',['code'=>$prefix,'name'=>'Recall regression customer']);
            $quantity=['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true];
            $code=['key'=>'code','label'=>'Lot code','type'=>'text','required'=>true];
            $source=['key'=>'source','label'=>'Source lot','type'=>'lot_reference','required'=>true];
            $base=['document_number'=>'TEST-RECALL','department_id'=>$department];
            $output=['material_id'=>$material,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'released'];
            $receipt=$config->publish($actor,$base+['template_key'=>$prefix.'_receipt','title'=>'Recall receipt','schema'=>['columns'=>[$quantity,$code]],'process'=>['outputs'=>[$output]]]);
            $transform=$config->publish($actor,$base+['template_key'=>$prefix.'_transform','title'=>'Recall transformation','schema'=>['columns'=>[$source,$quantity,$code]],'process'=>['inputs'=>[['material_id'=>$material,'lot_field'=>'source','quantity_field'=>'qty']],'outputs'=>[$output]]]);

            $produce=function(int $template,array $row)use($db,$records,$actor,$today):string{
                $draft=$records->saveDraft($actor,['form_version_id'=>$template,'production_date'=>$today,'header'=>[],'rows'=>[$row]]);
                $records->submit($actor,$draft['id'],['version'=>$draft['version'],'operation_id'=>Values::uuid()]);
                return $db->table('material_lots')->where('code',$row['code'])->get()->getRowArray()['id'];
            };
            $ship=function(array $items,string $reference)use($distribution,$actor,$customer,$today):array{
                return $distribution->dispatch($actor,['operation_id'=>Values::uuid(),'reference'=>$reference,'customer_id'=>$customer,'shipped_on'=>$today,'items'=>$items]);
            };
            $root=$produce($receipt,['qty'=>'10','code'=>$prefix.'_root']);
            $unrelated=$produce($receipt,['qty'=>'3','code'=>$prefix.'_unrelated']);
            $case=$distribution->recall($actor,['operation_id'=>Values::uuid(),'lot_id'=>$root,'reason'=>'Interleaved production regression']);
            $this->check($case['affected_lots']===1&&$case['shipment_lines']===0,'Original recall fixture is not isolated.');
            $this->rejects(fn()=>$distribution->followup($actor,$case['id'],['version'=>1,'action'=>'contained','shipments_verified'=>true,'notes'=>'No hold yet']),Conflict::class,'Containment accepted without a hold.');
            $snapshot=function()use($db,$case):array{
                return [
                    'items'=>$db->table('recall_items')->where('recall_id',$case['id'])->orderBy('lot_id')->get()->getResultArray(),
                    'shipments'=>$db->table('recall_shipments')->where('recall_id',$case['id'])->orderBy('shipment_item_id')->get()->getResultArray(),
                    'revision'=>(string)$db->table('recall_cases')->where('id',$case['id'])->get()->getRowArray()['graph_revision'],
                ];
            };
            $original=Values::fingerprint($snapshot());

            // Both descendant levels and shipments appear after the immutable investigation.
            $child=$produce($transform,['source'=>$root,'qty'=>'4','code'=>$prefix.'_child']);
            $grandchild=$produce($transform,['source'=>$child,'qty'=>'1','code'=>$prefix.'_grandchild']);
            $ship([['lot_id'=>$grandchild,'location_id'=>1,'quantity'=>'0.25']],$prefix.'_grandchild_shipment');
            // Exercise exact shipment totals with a deliberately bounded evidence sample.
            foreach([100,100,5] as $index=>$count){
                $ship(array_fill(0,$count,['lot_id'=>$child,'location_id'=>1,'quantity'=>'0.001']),$prefix.'_shipment_'.$index);
            }
            $affected=[$root,$child,$grandchild];
            $lotState=fn()=>$db->table('material_lots')->select('id,quality_status')->whereIn('id',$affected)->orderBy('id')->get()->getResultArray();
            $revision=fn()=>(string)$db->table('plants')->where('id',1)->get()->getRowArray()['graph_revision'];
            $caseState=fn()=>$db->table('recall_cases')->where('id',$case['id'])->get()->getRowArray();
            $actions=fn()=>$db->table('recall_actions')->where('recall_id',$case['id'])->countAllResults();
            $holds=fn()=>$db->table('audit_logs')->where(['target'=>$case['id'],'action'=>'recall.hold_stock'])->countAllResults();
            $qualityCount=fn()=>$db->table('quality_checks')->whereIn('lot_id',$affected)->countAllResults();
            $before=['lots'=>$lotState(),'case'=>$caseState(),'revision'=>$revision(),'actions'=>$actions(),'holds'=>$holds(),'quality'=>$qualityCount()];
            $this->check($before['revision']!==(string)$case['graph_revision'],'Interleaved production did not change the graph.');

            // A caller abort after containment must roll back every lot, case and audit write.
            try{
                Transaction::run($db,function()use($distribution,$actor,$case){
                    $distribution->followup($actor,$case['id'],['version'=>1,'action'=>'hold_stock','notes'=>'Containment rollback regression']);
                    throw new \RuntimeException('EXPECTED_RECALL_ROLLBACK');
                });
            }catch(\RuntimeException $error){if($error->getMessage()!=='EXPECTED_RECALL_ROLLBACK')throw $error;}
            $after=['lots'=>$lotState(),'case'=>$caseState(),'revision'=>$revision(),'actions'=>$actions(),'holds'=>$holds(),'quality'=>$qualityCount()];
            $this->check($before===$after,'Failed containment left partial status, version, graph or audit changes.');

            $held=$distribution->followup($actor,$case['id'],['version'=>1,'action'=>'hold_stock','notes'=>'Hold all current descendants and identify new shipments.']);
            $evidence=$held['containment']??[];
            $this->check(($evidence['affected_lot_count']??0)===3&&$evidence['held_lot_count']===3&&$evidence['additional_lot_count']===2,'Containment omitted descendants created after the snapshot.');
            $this->check(!array_diff($affected,$evidence['affected_lot_ids'])&&!array_diff([$child,$grandchild],$evidence['additional_lot_ids']),'Containment evidence identifies the wrong lots.');
            $this->check($evidence['shipment_line_count']===206&&$evidence['additional_shipment_line_count']===206,'Containment omitted shipments made after the snapshot.');
            $this->check(count($evidence['additional_shipment_item_ids'])===200&&$evidence['additional_shipments_truncated']===true&&$evidence['additional_lots_truncated']===false,'Containment evidence is not explicitly bounded.');
            $this->check($evidence['snapshot_graph_revision']===(string)$case['graph_revision']&&$evidence['graph_revision']===$before['revision'],'Containment lost its original or evaluated graph revision.');
            $this->check(count(array_filter($lotState(),static fn($lot)=>$lot['quality_status']==='held'))===3,'Not all live descendant lots were held.');
            $this->check($db->table('material_lots')->where('id',$unrelated)->get()->getRowArray()['quality_status']==='released','Containment held an unrelated lot.');
            $this->check(Values::fingerprint($snapshot())===$original,'Containment rewrote the original investigation snapshot.');
            $details=$distribution->details($actor,$case['id']);
            $this->check(count($details['lots'])===1&&count($details['shipments'])===0,'Recall details no longer preserve the original snapshot.');
            $this->check(Values::fingerprint($details['actions'][0]['containment']??[])===Values::fingerprint($evidence),'Hold action does not expose its committed containment evidence.');

            $quality=new \App\Modules\Production\FollowupService($db);
            $this->rejects(fn()=>$quality->quality($actor,$child,['status'=>'released','reason'=>'Attempt to bypass recall']),Conflict::class,'A routine QA release bypassed a recall hold.');
            $this->check($db->table('recall_lot_holds')->where('recall_id',$case['id'])->countAllResults()===3,'Persistent recall membership is incomplete.');
            $this->rejects(fn()=>$distribution->followup($actor,$case['id'],['version'=>$held['version'],'action'=>'contained','notes'=>'Unverified shipment scope']),Conflict::class,'Containment accepted unverified shipments.');
            $this->check($details['additionalShipmentTotal']===206&&count($details['additionalShipments'])===100,'Expanded shipment evidence is incomplete or unpaginated.');
            $version=$caseState()['version'];$actionCount=$actions();$holdCount=$holds();$heldRevision=$revision();
            $this->rejects(fn()=>$distribution->followup($actor,$case['id'],['version'=>1,'action'=>'hold_stock','notes'=>'Stale hold must not apply.']),Conflict::class,'A stale recall version was accepted.');
            $this->check($caseState()['version']===$version&&$actions()===$actionCount&&$holds()===$holdCount&&$revision()===$heldRevision,'A stale hold changed the recall.');

            // The first shipment line would deduct valid unrelated stock; the held second
            // line must reject the whole shipment and restore that first deduction.
            $balance=fn(string $id)=>(string)$db->table('inventory_balances')->where('lot_id',$id)->get()->getRowArray()['quantity'];
            $unrelatedBalance=$balance($unrelated);$childBalance=$balance($child);$blockedReference=$prefix.'_blocked';
            $this->rejects(fn()=>$ship([
                ['lot_id'=>$unrelated,'location_id'=>1,'quantity'=>'0.2'],
                ['lot_id'=>$child,'location_id'=>1,'quantity'=>'0.1'],
            ],$blockedReference),Conflict::class,'A newly discovered held child was dispatched.');
            $this->check($balance($unrelated)===$unrelatedBalance&&$balance($child)===$childBalance&&!$db->table('shipments')->where('reference',$blockedReference)->countAllResults(),'A rejected dispatch retained stock or shipment writes.');
            $draft=$records->saveDraft($actor,['form_version_id'=>$transform,'production_date'=>$today,'header'=>[],'rows'=>[['source'=>$grandchild,'qty'=>'0.1','code'=>$prefix.'_blocked_output']]]);
            $this->rejects(fn()=>$records->submit($actor,$draft['id'],['version'=>$draft['version'],'operation_id'=>Values::uuid()]),\DomainException::class,'A held descendant was consumed.');
            $this->check($records->get($actor,$draft['id'])['status']==='draft'&&!$db->table('material_lots')->where('code',$prefix.'_blocked_output')->countAllResults(),'Rejected production retained an output or submitted the record.');
            $this->check((new InventoryService($db))->reconcile($actor)['reconciled'],'Recall regression left an unreconciled stock ledger.');

            $second=$distribution->recall($actor,['operation_id'=>Values::uuid(),'lot_id'=>$child,'reason'=>'Overlapping recall']);
            $secondHold=$distribution->followup($actor,$second['id'],['version'=>1,'action'=>'hold_stock','notes'=>'Independent restriction']);
            $contained=$distribution->followup($actor,$case['id'],['version'=>(int)$version,'action'=>'contained','shipments_verified'=>true,'notes'=>'All affected shipment lines reconciled']);
            $closed=$distribution->followup($actor,$case['id'],['version'=>$contained['version'],'action'=>'closed','notes'=>'Authorized closure']);
            $this->check($closed['status']==='closed','Verified recall failed to close.');
            $this->rejects(fn()=>$quality->quality($actor,$child,['status'=>'released','reason'=>'Other hold still active']),Conflict::class,'Closing one recall cleared a second recall restriction.');
            $quality->quality($actor,$root,['status'=>'released','reason'=>'Independent QA release after authorized closure']);
            $reopened=$distribution->followup($actor,$case['id'],['version'=>$closed['version'],'action'=>'reopen','notes'=>'New evidence requires re-hold']);
            $this->check($reopened['status']==='open','Reopening did not reset containment.');
            $this->rejects(fn()=>$quality->quality($actor,$root,['status'=>'released','reason'=>'Reopened investigation']),Conflict::class,'Reopened recall allowed release.');

            $obsolete=$records->saveDraft($actor,['form_version_id'=>$receipt,'production_date'=>$today,'header'=>[],'rows'=>[['qty'=>'1','code'=>$prefix.'_archived']]]);
            $config->archive($actor,$receipt);
            $this->rejects(fn()=>$records->submit($actor,$obsolete['id'],['version'=>$obsolete['version'],'operation_id'=>Values::uuid()]),Conflict::class,'Archived template draft was posted.');
            $this->check($records->get($actor,$obsolete['id'])['status']==='draft'&&!$db->table('material_lots')->where('code',$prefix.'_archived')->countAllResults(),'Archived draft was modified or posted.');
            CLI::write('Live recall containment passed: interleaved descendants and shipments, bounded evidence, immutable snapshot, blocked dispatch/consumption, stale version and atomic rollback.','green');
            return EXIT_SUCCESS;
        }catch(\Throwable $error){
            CLI::error($error->getMessage());CLI::error($error->getTraceAsString());
            return EXIT_ERROR;
        }
    }
}
