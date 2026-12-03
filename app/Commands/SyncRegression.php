<?php
namespace App\Commands;

use App\Modules\Administration\AdministrationService;
use App\Modules\Core\{Forbidden,Values};
use App\Modules\Distribution\DistributionService;
use App\Modules\Forms\ConfigurationService;
use App\Modules\Production\RecordService;
use App\Modules\Reporting\QueryService;
use App\Modules\Synchronization\SyncService;
use CodeIgniter\CLI\{BaseCommand,CLI};
use CodeIgniter\Shield\Entities\User;

final class SyncRegression extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:sync-regression';
    protected $description='Verify inventory synchronization across restricted production, shipment and recall events.';

    private function check(bool $ok,string $message): void
    {
        if(!$ok)throw new \RuntimeException($message);
    }

    private function changes(SyncService $sync,object $user,string $device,?string &$cursor): array
    {
        $changes=[];$pages=0;
        do{
            $page=$sync->pull($user,['device_id'=>$device,'cursor'=>$cursor,'limit'=>100]);
            $changes=array_merge($changes,$page['changes']);$cursor=$page['next_cursor'];
            $this->check(++$pages<=1000,'Synchronization feed did not finish.');
        }while($page['has_more']);
        return $changes;
    }

    private function inventoryRefresh(array $changes,string $message): void
    {
        $this->check(count($changes)===1,$message.': expected one inventory invalidation.');
        $change=$changes[0];
        $this->check($change['resource']==='lots' && $change['id']==='*' && $change['action']==='refresh',$message.': restricted event details leaked.');
        $this->check(array_keys($change)===['sequence','resource','id','action','changed_at'] && $change['sequence']>0,$message.': unexpected invalidation payload.');
    }

    private function lot(QueryService $queries,object $user,string $id): array
    {
        return $queries->lots($user)->where('l.id',$id)->get()->getRowArray()??throw new \RuntimeException('Authorized inventory refetch omitted the lot.');
    }

    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test') || getenv('PPMS_INTEGRATION_TEST')!=='1'){
            CLI::error('Use a disposable ppms_test* database and PPMS_INTEGRATION_TEST=1.');return EXIT_ERROR;
        }
        try{
            $prefix='sync_'.bin2hex(random_bytes(4));$password='PPMS-Sync-Regression-only-12!';
            $users=auth()->getProvider();
            if(!$users->save(new User(['username'=>$prefix.'_admin','email'=>$prefix.'_admin@example.test','password'=>$password,'active'=>1])))throw new \RuntimeException('Could not create the test administrator.');
            $admin=$users->findById($users->getInsertID());$admin->addGroup('admin');
            $configuration=new ConfigurationService($db);$administration=new AdministrationService($db);
            $records=new RecordService($db);$distribution=new DistributionService($db);$queries=new QueryService($db);$sync=new SyncService($db);
            $departmentA=$configuration->master($admin,'departments',['code'=>$prefix.'_a','name'=>'Sync reader department']);
            $departmentB=$configuration->master($admin,'departments',['code'=>$prefix.'_b','name'=>'Sync producer department']);
            $createUser=function(string $suffix,string $role,array $departments=[])use($administration,$admin,$users,$prefix,$password){
                $created=$administration->createUser($admin,['username'=>$prefix.'_'.$suffix,'email'=>$prefix.'_'.$suffix.'@example.test','password'=>$password,'groups'=>[$role],'department_ids'=>$departments,'enabled'=>true]);
                return $users->findById($created['id']);
            };
            $personnel=$createUser('reader','personnel',[$departmentA]);
            $producer=$createUser('producer','personnel',[$departmentB]);
            $warehouse=$createUser('warehouse','warehouse');$qa=$createUser('qa','qa');
            $this->check($personnel->can('ppm.read') && !$personnel->can('ppm.dispatch') && !$personnel->can('ppm.recall'),'The personnel fixture has unexpected permissions.');
            $this->check($warehouse->can('ppm.dispatch') && !$warehouse->can('ppm.recall'),'The warehouse fixture has unexpected permissions.');
            $material=$configuration->master($admin,'materials',['code'=>$prefix.'_product','name'=>'Sync test product','unit'=>'kg','dispatchable'=>true]);
            $output=$configuration->master($admin,'materials',['code'=>$prefix.'_output','name'=>'Sync transformed product','unit'=>'kg']);
            $customer=$configuration->master($admin,'customers',['code'=>$prefix.'_customer','name'=>'Sync test customer']);
            $quantity=['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true];
            $code=['key'=>'code','label'=>'Lot code','type'=>'text','required'=>true];
            $receipt=$configuration->publish($admin,['template_key'=>$prefix.'_receipt','document_number'=>'TEST-SYNC-RECEIPT','title'=>'Sync receipt','department_id'=>$departmentB,
                'schema'=>['header'=>[],'columns'=>[$quantity,$code],'summary'=>[]],
                'process'=>['outputs'=>[['material_id'=>$material,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'released']]]]);
            $transform=$configuration->publish($admin,['template_key'=>$prefix.'_transform','document_number'=>'TEST-SYNC-TRANSFORM','title'=>'Sync transform','department_id'=>$departmentB,
                'schema'=>['header'=>[],'columns'=>[$quantity,$code,['key'=>'source','label'=>'Input lot','type'=>'lot_reference','required'=>true]],'summary'=>[]],
                'process'=>['inputs'=>[['material_id'=>$material,'quantity_field'=>'qty','lot_field'=>'source']],
                    'outputs'=>[['material_id'=>$output,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'released']]]]);
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
            $post=function(int $template,array $rows)use($records,$producer,$today){
                $draft=$records->saveDraft($producer,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$template,'production_date'=>$today,'header'=>[],'rows'=>$rows]);
                return $records->submit($producer,$draft['id'],['operation_id'=>Values::uuid(),'version'=>$draft['version']]);
            };
            $post($receipt,[['qty'=>'10','code'=>$prefix.'_root']]);
            $root=$db->table('material_lots')->where('code',$prefix.'_root')->get()->getRowArray()['id'];
            $this->check(bccomp($this->lot($queries,$personnel,$root)['quantity'],'10',6)===0,'Personnel could not read the initial inventory.');
            $personnelDevice=Values::uuid();$warehouseDevice=Values::uuid();
            $sync->register($personnel,['id'=>$personnelDevice,'name'=>'Personnel sync regression']);
            $sync->register($warehouse,['id'=>$warehouseDevice,'name'=>'Warehouse sync regression']);
            $personnelCursor=null;$warehouseCursor=null;
            $this->changes($sync,$personnel,$personnelDevice,$personnelCursor);
            $this->changes($sync,$warehouse,$warehouseDevice,$warehouseCursor);

            // A shipment is private to dispatch roles, but its stock change is visible to personnel.
            $distribution->dispatch($warehouse,['operation_id'=>Values::uuid(),'reference'=>$prefix.'_shipment','customer_id'=>$customer,'shipped_on'=>$today,
                'items'=>[['lot_id'=>$root,'location_id'=>1,'quantity'=>'3']]]);
            $this->inventoryRefresh($this->changes($sync,$personnel,$personnelDevice,$personnelCursor),'Shipment to personnel');
            $this->check(bccomp($this->lot($queries,$personnel,$root)['quantity'],'7',6)===0,'Personnel inventory refetch missed the shipment quantity.');
            $this->check($this->changes($sync,$personnel,$personnelDevice,$personnelCursor)===[],'Shipment cursor did not advance.');

            // A different department's record stays private while both changed lots are refreshed.
            $production=$post($transform,[['source'=>$root,'qty'=>'2','code'=>$prefix.'_child']]);
            try{$records->get($personnel,$production['id']);throw new \RuntimeException('The other department record was readable.');}catch(Forbidden){}
            $this->inventoryRefresh($this->changes($sync,$personnel,$personnelDevice,$personnelCursor),'Other-department production to personnel');
            $child=$db->table('material_lots')->where('code',$prefix.'_child')->get()->getRowArray()['id'];
            $this->check(bccomp($this->lot($queries,$personnel,$root)['quantity'],'5',6)===0 && bccomp($this->lot($queries,$personnel,$child)['quantity'],'2',6)===0,'Personnel inventory refetch missed production input/output quantities.');
            $this->check($this->changes($sync,$personnel,$personnelDevice,$personnelCursor)===[],'Production cursor did not advance.');
            $this->changes($sync,$warehouse,$warehouseDevice,$warehouseCursor);

            // The recall ID, reason and affected-customer details remain hidden from warehouse staff.
            $case=$distribution->recall($qa,['operation_id'=>Values::uuid(),'lot_id'=>$root,'reason'=>'Private QA recall regression details.']);
            $this->check($this->changes($sync,$warehouse,$warehouseDevice,$warehouseCursor)===[],'Recall snapshot leaked to a warehouse device.');
            $distribution->followup($qa,$case['id'],['version'=>1,'action'=>'hold_stock','notes'=>'Private QA containment regression details.']);
            $this->inventoryRefresh($this->changes($sync,$warehouse,$warehouseDevice,$warehouseCursor),'Recall hold to warehouse');
            $this->inventoryRefresh($this->changes($sync,$personnel,$personnelDevice,$personnelCursor),'Recall hold to personnel');
            $this->check($this->lot($queries,$warehouse,$root)['quality_status']==='held' && $this->lot($queries,$warehouse,$child)['quality_status']==='held','Warehouse inventory refetch missed recall holds.');
            $this->check($this->changes($sync,$warehouse,$warehouseDevice,$warehouseCursor)===[] && $this->changes($sync,$personnel,$personnelDevice,$personnelCursor)===[],'Recall cursors did not advance.');
            CLI::write('Restricted-role synchronization passed: shipment quantities, other-department production, recall holds, cursor advancement and private event filtering.','green');
            return EXIT_SUCCESS;
        }catch(\Throwable $error){
            CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;
        }
    }
}
