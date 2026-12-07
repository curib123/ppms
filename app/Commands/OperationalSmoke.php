<?php
namespace App\Commands;

use App\Modules\Core\{Forbidden,Transaction,Values};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Inventory\InventoryService;
use App\Modules\Production\{FollowupService,RecordService};
use App\Modules\Quality\QualityService;
use App\Modules\Reporting\{NativeExport,OperationalReportService};
use CodeIgniter\CLI\{BaseCommand,CLI};
use CodeIgniter\Shield\Entities\User;

/** Proves local-date boundaries, exact stock totals, comparable yield and report scopes. */
final class OperationalSmoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:operational-smoke';
    protected $description='Verify operational reports against a disposable MySQL database.';
    private function check(bool $ok,string $message):void{if(!$ok)throw new \RuntimeException($message);}
    private function rejects(callable $call,string $class,string $message):void
    {
        try{$call();}catch(\Throwable $error){if($error instanceof $class)return;throw $error;}throw new \RuntimeException($message);
    }
    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){
            CLI::error('A disposable ppms_test* database and PPMS_INTEGRATION_TEST=1 are required.');return EXIT_ERROR;
        }
        try{
            $prefix='report_'.bin2hex(random_bytes(4));$provider=auth()->getProvider();
            $provider->save(new User(['username'=>$prefix,'email'=>$prefix.'@example.test','password'=>'PPMS-Report-Smoke-only-2026!','active'=>1]));
            $admin=$provider->findById($provider->getInsertID());$admin->addGroup('admin');
            $configuration=new ConfigurationService($db);$records=new RecordService($db);$stock=new InventoryService($db);
            $department=$configuration->master($admin,'departments',['code'=>$prefix,'name'=>'Report test department']);
            $kg=$configuration->master($admin,'materials',['code'=>$prefix.'_kg','name'=>$prefix.' kilograms','unit'=>'kg']);
            $pcs=$configuration->master($admin,'materials',['code'=>$prefix.'_pcs','name'=>$prefix.' pieces','unit'=>'pcs']);
            $location=$configuration->master($admin,'storage_locations',['code'=>$prefix,'name'=>'Report transfer location']);
            $quantity=['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true];
            $code=['key'=>'code','label'=>'Code','type'=>'text','required'=>true];
            $receipt=$configuration->publish($admin,['template_key'=>$prefix.'_receipt','document_number'=>'REPORT-RECEIPT','title'=>'Operational report receipt','department_id'=>$department,
                'schema'=>['columns'=>[$quantity,$code]],'process'=>['outputs'=>[['material_id'=>$kg,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'released']]]]);
            $draft=$records->saveDraft($admin,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$receipt,'production_date'=>'2026-12-02','header'=>[],'rows'=>[['qty'=>'10','code'=>$prefix.'_source']]]);
            $records->submit($admin,$draft['id'],['version'=>$draft['version'],'operation_id'=>Values::uuid()]);
            $source=$db->table('material_lots')->where('code',$prefix.'_source')->get()->getRowArray();
            $db->table('stock_ledger')->where('lot_id',$source['id'])->update(['created_at'=>'2026-12-01 15:59:59']);

            // Manual stock operations were retired, but entries made before then stay in the ledger and in
            // the report. Recreate three such historical movements to prove they still reconcile.
            $transfer=Values::uuid();$waste=Values::uuid();$adjust=Values::uuid();
            Transaction::run($db,function()use($db,$stock,$admin,$source,$location,$transfer,$waste,$adjust){
                Transaction::graphLock($db);
                $stock->move($source['id'],1,'-2','transfer_out',(int)$admin->id,'Historical transfer',null,$transfer);
                $stock->move($source['id'],$location,'2','transfer_in',(int)$admin->id,'Historical transfer',null,$transfer);
                $stock->move($source['id'],1,'-0.5','wastage',(int)$admin->id,'Historical wastage',null,$waste);
                $stock->move($source['id'],1,'0.25','adjustment',(int)$admin->id,'Historical adjustment just outside the report period',null,$adjust);
            });
            $db->table('stock_ledger')->where('operation_id',$transfer)->update(['created_at'=>'2026-12-01 16:00:00']);
            $db->table('stock_ledger')->where('operation_id',$waste)->update(['created_at'=>'2026-12-02 15:59:59']);
            $db->table('stock_ledger')->where('operation_id',$adjust)->update(['created_at'=>'2026-12-02 16:00:00']);

            $transform=$configuration->publish($admin,['template_key'=>$prefix.'_transform','document_number'=>'REPORT-PROCESS','title'=>'Operational report transformation','department_id'=>$department,'review_enabled'=>true,
                'schema'=>['columns'=>[['key'=>'lot','label'=>'Input lot','type'=>'lot_reference','required'=>true],$quantity,['key'=>'out','label'=>'Output kg','type'=>'decimal','required'=>true],['key'=>'pieces','label'=>'Output pieces','type'=>'number','required'=>true],$code]],
                'process'=>['inputs'=>[['material_id'=>$kg,'quantity_field'=>'qty','lot_field'=>'lot']],
                    'outputs'=>[['material_id'=>$kg,'quantity_field'=>'out','code_field'=>'code','release_policy'=>'released'],['material_id'=>$pcs,'quantity_field'=>'pieces','release_policy'=>'released']]]]);
            $production=$records->saveDraft($admin,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$transform,'production_date'=>'2026-12-02','header'=>[],
                'rows'=>[['lot'=>$source['id'],'qty'=>'3','out'=>'2','pieces'=>'1','code'=>$prefix.'_output']]]);
            $production=$records->submit($admin,$production['id'],['version'=>$production['version'],'operation_id'=>Values::uuid()]);
            $event=$db->table('production_events')->where('record_id',$production['id'])->get()->getRowArray();
            $db->table('stock_ledger')->where('event_id',$event['id'])->update(['created_at'=>'2026-12-02 01:00:00']);
            (new FollowupService($db))->review($admin,$production['id'],['version'=>$production['version'],'action'=>'reviewed','position'=>'Report acceptance reviewer','remarks'=>'Review activity date boundary verified.']);
            $db->table('review_actions')->where('record_id',$production['id'])->update(['created_at'=>'2026-12-01 16:00:00']);

            $service=new OperationalReportService($db);$range=OperationalReportService::dateRange('2026-12-02','2026-12-02');
            $this->check($range['start_utc']==='2026-12-01 16:00:00'&&$range['end_utc']==='2026-12-02 16:00:00','Plant calendar boundaries are wrong.');
            $inventory=$service->generate($admin,'inventory','2026-12-02','2026-12-02');
            $own=array_values(array_filter($inventory['rows'],fn($row)=>$row['lot_code']===$source['code']));
            $this->check(count($own)===2,'Transferred lot locations are missing.');
            $main=array_values(array_filter($own,fn($row)=>$row['location']==='MAIN'))[0];
            $this->check($main['opening']==='10.000000','Opening balance did not respect midnight in Manila.');
            $this->check($main['transfers']==='-2.000000'&&$main['consumption']==='-3.000000'&&$main['wastage']==='-0.500000','Report movement categories are wrong.');
            $this->check($main['adjustments']==='0.000000'&&$main['closing']==='4.500000','Next-day adjustment leaked into the closing balance.');
            $this->check($main['current_balance']==='4.750000'&&$main['current_difference']==='0.000000','Current reconciliation incorrectly used historical closing balance.');
            $yield=$service->generate($admin,'yield','2026-12-02','2026-12-02');
            $flows=array_values(array_filter($yield['rows'],fn($row)=>$row['record_id']===$production['id']));
            $this->check(count($flows)===2,'Unlike material flows were combined.');
            $mass=array_values(array_filter($flows,fn($row)=>$row['unit']==='kg'))[0];
            $count=array_values(array_filter($flows,fn($row)=>$row['unit']==='pcs'))[0];
            $this->check($mass['consumed']==='3.000000'&&$mass['produced']==='2.000000'&&$mass['yield_percent']==='66.666666','Same-material yield is not exact.');
            $this->check($count['consumed']==='0.000000'&&$count['produced']==='1.000000'&&$count['yield_percent']===null,'Unlike units acquired an invented percentage.');

            $quality=new QualityService($db);$spec=$quality->publish($admin,['material_id'=>$kg,'document_number'=>'REPORT-SPEC','document_revision'=>'001','title'=>'Report test specification','effective_on'=>'2000-01-01','description'=>'Disposable reporting criterion.',
                'criteria'=>[['key'=>'moisture','label'=>'Moisture','type'=>'decimal','unit'=>'%','min'=>'1','max'=>'5']]]);
            $inspection=$quality->inspect($admin,['operation_id'=>Values::uuid(),'lot_id'=>$source['id'],'specification_id'=>$spec['id'],'result'=>'passed','measurements'=>['moisture'=>'7'],'notes'=>'Report deviation evidence','disposition'=>'keep']);
            $this->check($inspection['result']==='failed'&&$inspection['disposition']==='held','The out-of-limit report inspection did not fail and hold the lot.');
            $db->table('quality_inspections')->where('id',$inspection['id'])->update(['created_at'=>'2026-12-02 01:30:00']);
            $action=$quality->createAction($admin,['id'=>Values::uuid(),'lot_id'=>$source['id'],'inspection_id'=>$inspection['id'],'title'=>'Report corrective action','description'=>'Retain deviation and investigation evidence.','assigned_to'=>$admin->id,'due_on'=>'2026-12-03']);
            $db->table('corrective_action_history')->where('action_id',$action['id'])->update(['created_at'=>'2026-12-02 02:00:00']);
            $db->table('quality_checks')->where('lot_id',$source['id'])->update(['created_at'=>'2026-12-02 01:30:00']);
            $qualityReport=$service->generate($admin,'quality','2026-12-02','2026-12-02');
            $failed=array_values(array_filter($qualityReport['rows'],fn($row)=>$row['reference']===$inspection['id']));
            $this->check(count($failed)===1&&str_contains($failed[0]['outcome'],'Failed')&&str_contains($failed[0]['details'],'7.000000'),'Inspection deviation evidence is missing.');
            $this->check(count(array_filter($qualityReport['rows'],fn($row)=>$row['reference']===$action['id']))===1,'Corrective action history is missing.');
            $reviews=$service->generate($admin,'reviews','2026-12-02','2026-12-02');
            $activity=array_values(array_filter($reviews['rows'],fn($row)=>$row['record_id']===$production['id']));
            $this->check(count($activity)===1&&$activity[0]['recorded_at']==='2026-12-02 00:00:00','Review date was not translated to plant time.');

            $restricted=new class((int)$admin->id){
                public function __construct(public int $id){}
                public function can($permission):bool{return in_array($permission,['ppm.read','ppm.review'],true);}
                public function inGroup(...$groups):bool{return false;}
                public function isBanned():bool{return false;}
                public function isActivated():bool{return true;}
            };
            // This principal has no department membership: report scoping must still hold.
            $this->check($service->generate($restricted,'yield','2026-12-02','2026-12-02')['rows']===[],'Department-restricted yield leaked records.');
            $this->check($service->generate($restricted,'reviews','2026-12-02','2026-12-02')['rows']===[],'Department-restricted reviews leaked records.');
            $this->rejects(fn()=>$service->generate($restricted,'quality','2026-12-02','2026-12-02'),Forbidden::class,'Quality report bypassed its permission.');
            $this->rejects(fn()=>$service->generate($admin,'inventory','2026-12-03','2026-12-02'),\DomainException::class,'Reversed report range was accepted.');

            $keys=array_keys($inventory['columns']);$sample=array_map(static fn($row)=>array_map(static fn($key)=>$row[$key]??null,$keys),$own);
            $xlsx=NativeExport::bytes('xlsx',$inventory['title'],$inventory['metadata'],array_values($inventory['columns']),$sample);
            $pdf=NativeExport::bytes('pdf',$inventory['title'],$inventory['metadata'],array_values($inventory['columns']),$sample);
            $this->check(str_starts_with($xlsx,'PK')&&str_starts_with($pdf,'%PDF'),'Native operational export failed.');
            $output=WRITEPATH.'qa';if(!is_dir($output))mkdir($output,0775,true);
            file_put_contents($output.'/operational-inventory.xlsx',$xlsx);file_put_contents($output.'/operational-inventory.pdf',$pdf);
            CLI::write('Operational reporting smoke checks passed: Manila boundaries, exact balance reconciliation including historical movements, material-safe yield, QA history, review scopes and native exports.','green');
            return EXIT_SUCCESS;
        }catch(\Throwable $error){CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;}
    }
}
