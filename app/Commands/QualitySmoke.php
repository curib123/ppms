<?php
namespace App\Commands;

use App\Modules\Administration\AdministrationService;
use App\Modules\Core\{Conflict,Forbidden,Transaction,Values};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Production\{RecordService,FollowupService};
use App\Modules\Quality\QualityService;
use CodeIgniter\CLI\{BaseCommand,CLI};
use CodeIgniter\Shield\Entities\User;

final class QualitySmoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:quality-smoke';
    protected $description='Check quality controls and account administration against disposable MySQL.';

    private function check(bool $ok,string $message): void
    {
        if (!$ok) throw new \RuntimeException($message);
    }

    private function rejects(callable $operation,string $exception,string $message): void
    {
        try {$operation();} catch (\Throwable $error) {if ($error instanceof $exception) return; throw $error;}
        throw new \RuntimeException($message);
    }

    public function run(array $params)
    {
        $db=db_connect();
        if (!str_starts_with((string)$db->getDatabase(),'ppms_test') || getenv('PPMS_INTEGRATION_TEST')!=='1') {
            CLI::error('Use a disposable ppms_test* database and PPMS_INTEGRATION_TEST=1.');return EXIT_ERROR;
        }
        try {
            $prefix='qa_'.bin2hex(random_bytes(4));
            $password='PPMS-QA-Smoke-only-12!';
            $users=auth()->getProvider();
            $users->save(new User(['username'=>$prefix.'_admin','email'=>$prefix.'@example.test','password'=>$password,'active'=>1]));
            $admin=$users->findById($users->getInsertID());$admin->addGroup('admin');
            $configuration=new ConfigurationService($db);$administration=new AdministrationService($db);$quality=new QualityService($db);
            $department=$configuration->master($admin,'departments',['code'=>$prefix,'name'=>'QA test department']);
            $material=$configuration->master($admin,'materials',['code'=>$prefix,'name'=>'QA test material','unit'=>'kg','dispatchable'=>true]);
            $personPayload=['username'=>$prefix.'_person','email'=>$prefix.'_person@example.test','password'=>$password,'groups'=>['personnel'],'department_ids'=>[$department],'enabled'=>true];
            $personResult=$administration->createUser($admin,$personPayload);$person=$users->findById($personResult['id']);
            $reviewerPayload=['username'=>$prefix.'_qa','email'=>$prefix.'_qa@example.test','password'=>$password,'groups'=>['qa'],'department_ids'=>[],'enabled'=>true];
            $reviewerResult=$administration->createUser($admin,$reviewerPayload);$reviewer=$users->findById($reviewerResult['id']);
            $this->check($person->can('ppm.submit') && !$person->can('ppm.manage'),'Personnel role assignment is wrong.');
            $this->rejects(fn()=>$administration->createUser($person,$reviewerPayload),Forbidden::class,'Personnel created an account.');
            $this->rejects(fn()=>$administration->createUser($admin,array_replace($reviewerPayload,['groups'=>['unknown']])),\DomainException::class,'Invalid role was accepted.');
            $this->rejects(fn()=>$administration->createUser($admin,array_replace($reviewerPayload,['groups'=>['personnel'],'department_ids'=>[]])),\DomainException::class,'Personnel without a department was accepted.');

            $specPayload=['material_id'=>$material,'document_number'=>'PI-TEST','document_revision'=>'001','title'=>'Test material specification',
                'effective_on'=>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d'),'description'=>'Disposable test criteria, not production specifications.',
                'criteria'=>[['key'=>'moisture','label'=>'Moisture','type'=>'decimal','unit'=>'%','min'=>'1','max'=>'5'],['key'=>'appearance','label'=>'Appearance','type'=>'select','options'=>['Conforming']]],'expected_revision'=>0];
            $spec=$quality->publish($reviewer,$specPayload);
            $this->rejects(fn()=>$quality->publish($reviewer,$specPayload),Conflict::class,'Stale specification publication was accepted.');
            $this->rejects(fn()=>$quality->publish($person,$specPayload),Forbidden::class,'Personnel published QA criteria.');
            $this->check($quality->requiresInspection($material),'Current specification not detected.');
            $form=$configuration->publish($admin,['template_key'=>$prefix,'document_number'=>'TEST-QA','title'=>'QA test receipt','department_id'=>$department,
                'schema'=>['header'=>[],'columns'=>[['key'=>'qty','type'=>'decimal','label'=>'Quantity','required'=>true],['key'=>'code','type'=>'text','label'=>'Lot code','required'=>true]],'summary'=>[]],
                'process'=>['outputs'=>[['material_id'=>$material,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'released']]]]);
            $records=new RecordService($db);
            $draft=$records->saveDraft($admin,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$form,'production_date'=>$specPayload['effective_on'],'header'=>[],'rows'=>[['qty'=>'10','code'=>$prefix.'_lot']]]);
            $records->submit($admin,$draft['id'],['version'=>$draft['version'],'operation_id'=>Values::uuid()]);
            $lot=$db->table('material_lots')->where('code',$prefix.'_lot')->get()->getRowArray();
            $this->check($lot['quality_status']==='pending','Spec-controlled production output bypassed inspection.');
            $this->rejects(fn()=>$quality->assertReleaseAllowed($lot['id']),Conflict::class,'Uninspected lot was releasable.');

            $inspection=['operation_id'=>Values::uuid(),'lot_id'=>$lot['id'],'specification_id'=>$spec['id'],'measurements'=>['moisture'=>'7','appearance'=>'Conforming'],'notes'=>'Out-of-limit test sample','disposition'=>'released'];
            $failed=$quality->inspect($reviewer,$inspection);
            $this->check(!$failed['passed'] && $failed['disposition']==='held','Failed inspection did not hold the lot.');
            $this->check($quality->inspect($reviewer,$inspection)===$failed,'Inspection retry was not idempotent.');
            $this->check($db->table('quality_inspections')->where('lot_id',$lot['id'])->countAllResults()===1,'Inspection retry duplicated data.');
            $followup=new FollowupService($db);
            $this->rejects(fn()=>$followup->quality($reviewer,$lot['id'],['status'=>'released','reason'=>'Should fail']),Conflict::class,'Manual release bypassed a failed inspection.');
            $this->rejects(fn()=>$quality->inspect($person,$inspection),Forbidden::class,'Personnel recorded QA inspection.');
            $pass=array_replace($inspection,['operation_id'=>Values::uuid(),'measurements'=>['moisture'=>'3','appearance'=>'Conforming'],'notes'=>'Passing retained sample','disposition'=>'held']);
            $passed=$quality->inspect($reviewer,$pass);
            $this->check($passed['passed'],'Conforming inspection failed.');

            $action=$quality->createAction($reviewer,['id'=>Values::uuid(),'lot_id'=>$lot['id'],'inspection_id'=>$failed['id'],'title'=>'Investigate moisture deviation','description'=>'Identify the cause and document corrective work.','assigned_to'=>$person->id,'due_on'=>$specPayload['effective_on']]);
            $this->rejects(fn()=>$quality->assertReleaseAllowed($lot['id']),Conflict::class,'Open corrective action did not block release.');
            $progress=$quality->updateAction($person,$action['id'],['version'=>1,'status'=>'in_progress','remarks'=>'Investigation started.']);
            $this->rejects(fn()=>$quality->updateAction($person,$action['id'],['version'=>1,'status'=>'resolved','remarks'=>'Stale write.']),Conflict::class,'Stale corrective action update succeeded.');
            $resolved=$quality->updateAction($person,$action['id'],['version'=>$progress['version'],'status'=>'resolved','remarks'=>'Cause identified; adjustment documented and repeat sample passed.']);
            $this->rejects(fn()=>$quality->updateAction($person,$action['id'],['version'=>$resolved['version'],'status'=>'verified','remarks'=>'Self verification.']),Forbidden::class,'Assignee verified corrective action.');
            $verified=$quality->updateAction($reviewer,$action['id'],['version'=>$resolved['version'],'status'=>'verified','remarks'=>'Evidence independently checked.']);
            $this->check($verified['status']==='verified','Corrective action was not verified.');
            $this->check($db->table('corrective_action_history')->where('action_id',$action['id'])->countAllResults()===4,'Corrective action history is incomplete.');
            $this->check($db->table('material_lots')->where('id',$lot['id'])->get()->getRowArray()['quality_status']==='held','Verification automatically released a lot.');
            $followup->quality($reviewer,$lot['id'],['status'=>'released','reason'=>'Current inspection and corrective action verified.']);
            $quality->assertReleaseAllowed($lot['id']);

            $newSpec=$quality->publish($reviewer,array_replace($specPayload,['document_revision'=>'002','expected_revision'=>1]));
            $this->rejects(fn()=>$quality->assertReleaseAllowed($lot['id']),Conflict::class,'Old inspection satisfied a new specification.');
            $quality->inspect($reviewer,array_replace($pass,['operation_id'=>Values::uuid(),'specification_id'=>$newSpec['id'],'disposition'=>'released']));
            $quality->assertReleaseAllowed($lot['id']);

            $person->generateAccessToken('qa-smoke-device');
            $updated=$administration->updateUser($admin,(int)$person->id,array_replace($personPayload,['password'=>'','enabled'=>false,'version'=>1,'reason'=>'Test account suspension.']));
            $suspended=$users->findById($person->id);
            $this->check($suspended->isBanned() && !(bool)$suspended->active && count($suspended->accessTokens())===0,'Account suspension failed to revoke access.');
            $this->rejects(fn()=>$administration->updateUser($admin,(int)$person->id,array_replace($personPayload,['password'=>'','version'=>1,'reason'=>'Stale update'])),Conflict::class,'Stale account update succeeded.');
            $self=$administration->account($admin,(int)$admin->id);
            $this->rejects(fn()=>$administration->updateUser($admin,(int)$admin->id,['username'=>$self['username'],'email'=>$self['email'],'password'=>'','groups'=>['qa'],'department_ids'=>[],'enabled'=>true,'version'=>$self['version'],'reason'=>'Self demotion.']),Conflict::class,'Administrator removed own access.');
            // Exercise the last-admin guard independently of the self-lockout guard;
            // changes to the disposable fixture are rolled back even if the guard fails.
            $lastAdminBlocked=false;
            $serviceActor=new class {
                public int $id=999999999;
                public function can(string $permission):bool{return true;}
                public function inGroup(string ...$groups):bool{return true;}
                public function isBanned():bool{return false;}
                public function isActivated():bool{return true;}
            };
            try {
                Transaction::run($db,function()use($db,$admin,$administration,$self,$serviceActor,&$lastAdminBlocked){
                    Transaction::graphLock($db);
                    $db->table('users')->where('id !=',$admin->id)->update(['active'=>0]);
                    try {
                        $administration->updateUser($serviceActor,(int)$admin->id,['username'=>$self['username'],'email'=>$self['email'],'password'=>'','groups'=>['admin'],'department_ids'=>[],'enabled'=>false,'version'=>$self['version'],'reason'=>'Last administrator guard test.']);
                    } catch (Conflict) {$lastAdminBlocked=true;}
                    throw new \RuntimeException('rollback-last-admin-fixture');
                });
            } catch (\RuntimeException $rollback) {if($rollback->getMessage()!=='rollback-last-admin-fixture')throw $rollback;}
            $this->check($lastAdminBlocked,'The last active administrator could be disabled.');
            $this->check($db->table('audit_logs')->like('payload',$password)->countAllResults()===0,'Password appeared in audit history.');
            $master=$administration->master($admin,'materials',$material);
            $this->rejects(fn()=>$administration->updateMaster($admin,'materials',$material,['name'=>$master['name'],'unit'=>'g','active'=>true,'version'=>$master['version'],'reason'=>'Unsafe unit change.']),Conflict::class,'Historical stock unit was changed.');
            $this->rejects(fn()=>$administration->updateMaster($admin,'storage_locations',1,['name'=>'Main storage','active'=>false,'version'=>1,'reason'=>'Unsafe archive.']),Conflict::class,'Default storage location was archived.');
            CLI::write('MySQL QA specifications, inspection holds, corrective actions, release gates, accounts and permission checks passed.','green');
            return EXIT_SUCCESS;
        } catch (\Throwable $e) {
            CLI::error($e->getMessage()); CLI::error($e->getTraceAsString()); return EXIT_ERROR;
        }
    }
}
