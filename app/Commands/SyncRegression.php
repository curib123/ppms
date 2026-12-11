<?php
namespace App\Commands;

use App\Modules\Administration\{AdministrationService,RoleService};
use App\Modules\Core\{Forbidden,Values,Transaction};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Production\{RecordService, ReviewWorkflowService};
use App\Modules\Inventory\LotState;
use App\Modules\Reporting\QueryService;
use App\Modules\Synchronization\SyncService;
use CodeIgniter\CLI\{BaseCommand,CLI};
use CodeIgniter\Shield\Entities\User;
use Config\AuthGroups;

final class SyncRegression extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:sync-regression';
    protected $description='Verify lot and personnel synchronization without exposing restricted event details.';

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

    private function refresh(array $changes,string $resource,string $message): void
    {
        $this->check(count($changes)===1,$message.': expected one resource invalidation.');
        $change=$changes[0];
        $this->check($change['resource']===$resource && $change['id']==='*' && $change['action']==='refresh',$message.': restricted event details leaked.');
        $this->check(array_keys($change)===['sequence','resource','id','action','changed_at'] && $change['sequence']>0,$message.': unexpected invalidation payload.');
    }

    /** One named change to a specific lot, with nothing else attached. */
    private function lotEvent(array $change,string $lot,string $action,string $message): void
    {
        $this->check($change['resource']==='lots' && $change['id']===$lot && $change['action']===$action,$message.': unexpected invalidation.');
        $this->check(array_keys($change)===['sequence','resource','id','action','changed_at'] && $change['sequence']>0,$message.': unexpected invalidation payload.');
    }

    private function provision(string $email,string $username,string $password): void
    {
        $environment=getenv();$environment['PPMS_USER_PASSWORD']=$password;$pipes=[];
        $process=proc_open([PHP_BINARY,ROOTPATH.'spark','ppm:user',$email,$username,'auditor'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,ROOTPATH,$environment);
        if(!is_resource($process))throw new \RuntimeException('Could not start the personnel provisioning regression.');
        fclose($pipes[0]);$output=stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
        $this->check(proc_close($process)===EXIT_SUCCESS,'Personnel provisioning failed: '.$output);
    }

    private function lot(QueryService $queries,object $user,string $id): array
    {
        return $queries->lot($user, $id);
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
            $records=new RecordService($db);$queries=new QueryService($db);$sync=new SyncService($db);
            $departmentA=$configuration->master($admin,'departments',['code'=>$prefix.'_a','name'=>'Sync reader department']);
            $departmentB=$configuration->master($admin,'departments',['code'=>$prefix.'_b','name'=>'Sync producer department']);
            $createUser=function(string $suffix,string $role,array $departments=[])use($administration,$admin,$users,$prefix,$password){
                $created=$administration->createUser($admin,['username'=>$prefix.'_'.$suffix,'email'=>$prefix.'_'.$suffix.'@example.test','password'=>$password,'groups'=>[$role],'department_ids'=>$departments,'enabled'=>true]);
                return $users->findById($created['id']);
            };
            $personnel=$createUser('reader','personnel',[$departmentA]);
            $teamLeader=$createUser('team','team_leader',[$departmentA]);
            $locator=$createUser('trace','team_leader',[$departmentA]);
            $traceRole = (new RoleService($db))->save($admin, null, [
                'code' => $prefix . '_trace_role', 'title' => 'Plant lot reader',
                'department_scope' => 'all', 'permissions' => [AuthGroups::TRACEABILITY],
            ]);
            $locator->addGroup($traceRole);
            $producer=$createUser('producer','personnel',[$departmentB]);
            $warehouse=$createUser('warehouse','warehouse');$qa=$createUser('qa','qa');
            $legacy=function(string $action,string $target,array $payload)use($db,$qa){
                Transaction::run($db,function()use($db,$qa,$action,$target,$payload){
                    Transaction::graphLock($db);
                    Transaction::audit($db,(int)$qa->id,$action,$target,$payload);
                });
            };
            $this->check($personnel->can('ppm.read') && $personnel->can('ppm.submit'),'The personnel fixture has unexpected permissions.');
            try {
                $sync->register($personnel, ['id' => Values::uuid(), 'name' => 'Production device']);
                throw new \RuntimeException('Production personnel could register a synchronization device.');
            } catch (Forbidden) {}
            $this->check($warehouse->can('ppm.read') && !$warehouse->can('ppm.submit'),'The warehouse fixture has unexpected permissions.');
            $this->check($qa->can('ppm.review') && !$qa->can('ppm.submit'),'The quality officer fixture has unexpected permissions.');
            $material=$configuration->master($admin,'materials',['code'=>$prefix.'_product','name'=>'Sync test product','unit'=>'kg']);
            $output=$configuration->master($admin,'materials',['code'=>$prefix.'_output','name'=>'Sync transformed product','unit'=>'kg']);
            $quantity=['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true];
            $code=['key'=>'code','label'=>'Lot code','type'=>'text','required'=>true];
            $receipt=$configuration->publish($admin,['template_key'=>$prefix.'_receipt','document_number'=>'TEST-SYNC-RECEIPT','title'=>'Sync receipt','department_id'=>$departmentB,
                'schema'=>['header'=>[],'columns'=>[$quantity,$code],'summary'=>[]],
                'process'=>['outputs'=>[['material_id'=>$material,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'pending']]]]);
            $transform=$configuration->publish($admin,['template_key'=>$prefix.'_transform','document_number'=>'TEST-SYNC-TRANSFORM','title'=>'Sync transform','department_id'=>$departmentB,
                'schema'=>['header'=>[],'columns'=>[$quantity,$code,['key'=>'source','label'=>'Input lot','type'=>'lot_reference','required'=>true]],'summary'=>[]],
                'process'=>['inputs'=>[['material_id'=>$material,'quantity_field'=>'qty','lot_field'=>'source']],
                    'outputs'=>[['material_id'=>$output,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'pending']]]]);
            $today=LotState::today();
            $post=function(int $template,array $rows)use($records,$producer,$today){
                $draft=$records->saveDraft($producer,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$template,'production_date'=>$today,'header'=>[],'rows'=>$rows]);
                return $records->submit($producer,$draft['id'],['operation_id'=>Values::uuid(),'version'=>$draft['version']]);
            };
            $post($receipt,[['qty'=>'10','code'=>$prefix.'_root']]);
            $root=$db->table('material_lots')->where('code',$prefix.'_root')->get()->getRowArray()['id'];
            $this->check(bccomp($this->lot($queries,$locator,$root)['quantity'],'10',6)===0,'The lot reader could not read the initial balance.');

            // One device per observer; each poll advances that observer's own cursor.
            $observers=['locator'=>$locator,'team_leader'=>$teamLeader,'warehouse'=>$warehouse,'qa'=>$qa];$devices=[];$cursors=[];
            foreach($observers as $name=>$observer){
                $devices[$name]=Values::uuid();
                $sync->register($observer,['id'=>$devices[$name],'name'=>ucfirst($name).' sync regression']);
                $initial = $sync->pull($observer, ['device_id' => $devices[$name]]);
                $this->check(isset($initial['bootstrap']['lots']) === ($name !== 'team_leader'),
                    'Synchronization advertised a lot endpoint outside the device account permissions.');
                $cursors[$name] = $initial['next_cursor'];
            }
            $poll=function(string $name)use($sync,$observers,$devices,&$cursors){
                return $this->changes($sync,$observers[$name],$devices[$name],$cursors[$name]);
            };
            foreach(array_keys($observers) as $name)$poll($name);

            // A different department's record stays private while both changed lots are refreshed.
            $production=$post($transform,[['source'=>$root,'qty'=>'2','code'=>$prefix.'_child']]);
            try{$records->get($personnel,$production['id']);throw new \RuntimeException('The other department record was readable.');}catch(Forbidden){}
            $this->refresh($poll('locator'),'lots','Other-department production to a lot reader');
            $this->check($poll('team_leader') === [], 'A device without traceability received an unrelated lot or record change.');
            $child=$db->table('material_lots')->where('code',$prefix.'_child')->get()->getRowArray()['id'];
            $this->check(bccomp($this->lot($queries,$locator,$root)['quantity'],'8',6)===0 && bccomp($this->lot($queries,$locator,$child)['quantity'],'2',6)===0,'Lot refetch missed production input/output quantities.');
            $this->check($poll('locator')===[],'Production cursor did not advance.');
            // Warehouse and quality read every department, so they are also told about the record itself.
            foreach(['warehouse'=>'Production to read-only warehouse staff','qa'=>'Production to quality'] as $name=>$message){
                $seen=$poll($name);
                $recordChanges=array_values(array_filter($seen,fn(array $c)=>$c['resource']==='records'));
                $lotChanges=array_values(array_filter($seen,fn(array $c)=>$c['resource']==='lots'));
                $this->check($recordChanges!==[]&&count($recordChanges)+count($lotChanges)===count($seen)&&array_unique(array_column($recordChanges,'id'))===[$production['id']],$message.': an authorized plant-wide reader was not told about exactly the producer record.');
                $this->check(count($lotChanges)===1&&$lotChanges[0]['id']==='*'&&$lotChanges[0]['action']==='refresh',$message.': lots were not refreshed exactly once.');
            }

            $workflows=new ReviewWorkflowService($db);
            $workflows->save($admin,$transform,0,[['action'=>'reviewed','reviewer_id'=>$qa->id]]);
            $this->check($poll('locator')===[],'A workflow change was disclosed outside the form department.');
            $this->refresh($poll('warehouse'),'records','Workflow change to a plant-wide reader');
            $this->refresh($poll('qa'),'records','Workflow change to quality');
            $this->check($workflows->state($qa,$records->get($qa,$production['id']))['can_act'],'Refetch omitted the updated workflow.');

            // Quality events written before that module was retired stay in the audit log. A device that has
            // not synchronized since still refreshes the lot, and the private details never travel with it.
            $legacy('quality.inspect',Values::uuid(),['lot_id'=>$root,'findings'=>'Private inspection findings.']);
            foreach(array_keys($observers) as $name){
                $seen=$poll($name);
                if ($name === 'team_leader') {
                    $this->check($seen === [], 'The inspection was exposed to a device without traceability.');
                    continue;
                }
                $this->check(count($seen)===1,'An earlier inspection was not announced exactly once to '.$name.'.');
                $this->lotEvent($seen[0],$root,'quality.inspect','Inspection to '.$name);
                $this->check(!str_contains(json_encode($seen),'Private'),'Inspection details leaked through synchronization to '.$name.'.');
            }
            $legacy('quality.held',$root,['lot_id'=>$root,'reason'=>'Private hold reason.','cascaded'=>1]);
            foreach(array_keys($observers) as $name){
                $seen=$poll($name);
                if ($name === 'team_leader') {
                    $this->check($seen === [], 'The hold was exposed to a device without traceability.');
                    continue;
                }
                $this->check(count($seen)===2,'An earlier cascading hold was not announced as the lot plus a lot refresh for '.$name.'.');
                $this->lotEvent($seen[0],$root,'quality.held','Hold to '.$name);
                $this->check($seen[1]['resource']==='lots' && $seen[1]['id']==='*' && $seen[1]['action']==='refresh','The cascade did not invalidate the other lots for '.$name.'.');
                $this->check(!str_contains(json_encode($seen),'Private'),'The hold reason leaked through synchronization to '.$name.'.');
            }
            $legacy('specification.publish','1',['material_id'=>$material]);
            foreach(array_keys($observers) as $name)$this->check($poll($name)===[],'A retired specification event was announced to '.$name.'.');

            // Another account changes the personnel reference list without changing
            // either observer's own permissions or cursor scope.
            $referenceData=['username'=>$prefix.'_reference','email'=>$prefix.'_reference@example.test','password'=>$password,'groups'=>['auditor'],'department_ids'=>[],'enabled'=>true];
            $created=$administration->createUser($admin,$referenceData);$referenceId=(int)$created['id'];$referenceVersion=$created['version'];
            $assertReference=function(bool $present,?string $name,string $context)use($poll,$personnel,$queries,&$referenceId){
                $this->refresh($poll('locator'),'master-data',$context.' to a department-scoped reader');
                $this->refresh($poll('warehouse'),'master-data',$context.' to warehouse');
                $references=array_column($queries->references($personnel)['personnel'],'name','id');
                $this->check(array_key_exists($referenceId,$references)===$present && (!$present || $references[$referenceId]===$name),$context.': personnel refetch is stale.');
                $this->check($poll('locator')===[] && $poll('warehouse')===[],$context.': cursor did not advance.');
            };
            $poll('qa');
            $assertReference(true,$referenceData['username'],'Account creation');
            foreach([
                ['username'=>$prefix.'_renamed','enabled'=>true,'label'=>'Account rename'],
                ['username'=>$prefix.'_renamed','enabled'=>false,'label'=>'Account suspension'],
                ['username'=>$prefix.'_renamed','enabled'=>true,'label'=>'Account re-enabling'],
            ] as $change){
                $referenceData['username']=$change['username'];$referenceData['enabled']=$change['enabled'];
                $updated=$administration->updateUser($admin,$referenceId,array_replace($referenceData,['password'=>'','version'=>$referenceVersion,'reason'=>'Private administrative reason omitted from synchronization.']));
                $referenceVersion=$updated['version'];
                $assertReference($change['enabled'],$change['enabled']?$change['username']:null,$change['label']);
            }
            $cliName=$prefix.'_cli_reference';$cliEmail=$cliName.'@example.test';
            $this->provision($cliEmail,$cliName,$password);
            $referenceId=(int)$users->findByCredentials(['email'=>$cliEmail])->id;
            $assertReference(true,$cliName,'CLI account provisioning');
            CLI::write('Restricted-role synchronization passed: lot changes, earlier quality events, personnel create/rename/suspend/re-enable/provision, cursor advancement and private event filtering.','green');
            return EXIT_SUCCESS;
        }catch(\Throwable $error){
            CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;
        }
    }
}
