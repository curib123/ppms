<?php
namespace App\Commands;

use App\Modules\Administration\AdministrationService;
use App\Modules\Core\{Conflict,Forbidden,Transaction,Values};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Production\RecordService;
use App\Modules\Quality\QualityService;
use CodeIgniter\CLI\{BaseCommand,CLI};
use CodeIgniter\Shield\Entities\User;

final class QualitySmoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:quality-smoke';
    protected $description='Check optional quality assurance, enforceable holds, corrective actions and account administration against disposable MySQL.';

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
            $today=QualityService::today();
            $users=auth()->getProvider();
            $users->save(new User(['username'=>$prefix.'_admin','email'=>$prefix.'@example.test','password'=>$password,'active'=>1]));
            $admin=$users->findById($users->getInsertID());$admin->addGroup('admin');
            $configuration=new ConfigurationService($db);$administration=new AdministrationService($db);$quality=new QualityService($db);$records=new RecordService($db);
            $department=$configuration->master($admin,'departments',['code'=>$prefix,'name'=>'QA test department']);
            $material=$configuration->master($admin,'materials',['code'=>$prefix,'name'=>'QA test material','unit'=>'kg']);
            $derived=$configuration->master($admin,'materials',['code'=>$prefix.'_d','name'=>'QA derived material','unit'=>'kg']);
            $personPayload=['username'=>$prefix.'_person','email'=>$prefix.'_person@example.test','password'=>$password,'groups'=>['personnel'],'department_ids'=>[$department],'enabled'=>true];
            $personResult=$administration->createUser($admin,$personPayload);$person=$users->findById($personResult['id']);
            $reviewerPayload=['username'=>$prefix.'_qa','email'=>$prefix.'_qa@example.test','password'=>$password,'groups'=>['qa'],'department_ids'=>[],'enabled'=>true];
            $reviewerResult=$administration->createUser($admin,$reviewerPayload);$reviewer=$users->findById($reviewerResult['id']);
            $this->check($person->can('ppm.submit') && !$person->can('ppm.manage') && !$person->can('ppm.qa'),'Personnel role assignment is wrong.');
            $this->check($reviewer->can('ppm.qa') && $reviewer->can('ppm.specify') && !$reviewer->can('ppm.submit'),'Quality officer role assignment is wrong.');
            $this->rejects(fn()=>$administration->createUser($person,$reviewerPayload),Forbidden::class,'Personnel created an account.');
            $this->rejects(fn()=>$administration->createUser($admin,array_replace($reviewerPayload,['groups'=>['unknown']])),\DomainException::class,'Invalid role was accepted.');
            $this->rejects(fn()=>$administration->createUser($admin,array_replace($reviewerPayload,['groups'=>['personnel'],'department_ids'=>[]])),\DomainException::class,'Personnel without a department was accepted.');

            // ---- Specifications: immutable, revised, and never a reason to require inspection.
            $specPayload=['material_id'=>$material,'document_number'=>'PI-TEST','document_revision'=>'001','title'=>'Test material specification',
                'effective_on'=>$today,'description'=>'Disposable test criteria, not production specifications.',
                'criteria'=>[['key'=>'moisture','label'=>'Moisture','type'=>'decimal','unit'=>'%','min'=>'1','max'=>'5'],['key'=>'appearance','label'=>'Appearance','type'=>'select','options'=>['Conforming']]],'expected_revision'=>0];
            $spec=$quality->publish($reviewer,$specPayload);
            $this->rejects(fn()=>$quality->publish($reviewer,$specPayload),Conflict::class,'Stale specification publication was accepted.');
            $this->rejects(fn()=>$quality->publish($person,$specPayload),Forbidden::class,'Personnel published QA criteria.');
            $grid=$quality->specificationGrid($reviewer,['material_id'=>$material]);
            $this->check($grid['recordsFiltered']===1&&$grid['data'][0]['status']==='current'&&(int)$grid['data'][0]['checks']===2,'Specification grid is wrong.');
            $this->rejects(fn()=>$quality->specificationGrid($person,[]),Forbidden::class,'Personnel read the specification list.');

            $form=function(array $columns,array $process)use($configuration,$admin,$department,$prefix){
                static $count=0;$count++;
                return $configuration->publish($admin,['template_key'=>$prefix.'_f'.$count,'document_number'=>'TEST-QA','title'=>'QA test form '.$count,'department_id'=>$department,
                    'schema'=>['header'=>[],'columns'=>$columns,'summary'=>[]],'process'=>$process]);
            };
            $qty=['key'=>'qty','type'=>'decimal','label'=>'Quantity','required'=>true];
            $code=['key'=>'code','type'=>'text','label'=>'Lot code','required'=>true];
            $source=['key'=>'source','type'=>'lot_reference','label'=>'Source lot','required'=>true];
            $receipt=$form([$qty,$code],['outputs'=>[['material_id'=>$material,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'pending']]]);
            $heldReceipt=$form([$qty,$code],['outputs'=>[['material_id'=>$material,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'held']]]);
            $use=$form([$source,$qty],['inputs'=>[['material_id'=>$material,'lot_field'=>'source','quantity_field'=>'qty']]]);
            $transform=$form([$source,$qty,$code],['inputs'=>[['material_id'=>$material,'lot_field'=>'source','quantity_field'=>'qty']],'outputs'=>[['material_id'=>$derived,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'pending']]]);
            $post=function(int $formId,array $rows)use($records,$admin,$today){
                $draft=$records->saveDraft($admin,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$formId,'production_date'=>$today,'header'=>[],'rows'=>$rows]);
                $records->submit($admin,$draft['id'],['version'=>$draft['version'],'operation_id'=>Values::uuid()]);
                return $draft['id'];
            };
            $lotRow=fn(string $codeValue)=>$db->table('material_lots')->where('code',$codeValue)->get()->getRowArray();
            $balance=fn(string $id)=>$db->table('inventory_balances')->where('lot_id',$id)->get()->getRowArray()['quantity'];
            $state=fn(string $id)=>$db->table('material_lots')->where('id',$id)->get()->getRowArray()['quality_status'];

            // ---- A specification and no inspection: the record is official and the lot is usable.
            $recordA=$post($receipt,[['qty'=>'10','code'=>$prefix.'_a']]);
            $lotA=$lotRow($prefix.'_a');
            $this->check($lotA['quality_status']==='pending'&&QualityService::availability($lotA)==='available','A configured specification changed the lot status.');
            $this->check($db->table('quality_inspections')->where('lot_id',$lotA['id'])->countAllResults()===0,'An inspection was created without QA.');
            QualityService::assertUsable($lotA,$today);
            $post($use,[['source'=>$lotA['id'],'qty'=>'1']]);
            $this->check(bccomp($balance($lotA['id']),'9',6)===0,'A specification or missing inspection blocked consumption.');
            $detail=$quality->lotDetail($reviewer,$lotA['id']);
            $this->check($detail['lot']['inspection_status']==='not_inspected'&&$detail['lot']['availability']==='available','An uninspected lot must read not inspected, never passed.');
            $this->check(bccomp((string)$detail['quantities']['produced'],'10',6)===0&&bccomp($detail['quantities']['consumed'],'1',6)===0&&bccomp((string)$detail['quantities']['remaining'],'9',6)===0,'Lot detail did not derive quantities from the records.');
            $this->check($detail['lot']['record_id']===$recordA&&(int)($detail['specification']['id']??0)===(int)$spec['id']&&$detail['inspections']===[],'Lot detail did not retrieve the record and specification.');
            $this->rejects(fn()=>$quality->lotDetail($person,$lotA['id']),Forbidden::class,'Personnel read QA lot detail.');
            $queue=$quality->inspectionGrid($reviewer,['inspection_status'=>'not_inspected','search'=>['value'=>$prefix.'_a']]);
            $this->check($queue['recordsFiltered']===1&&$queue['data'][0]['id']===$lotA['id']&&$queue['data'][0]['inspection_status']==='not_inspected'&&$queue['data'][0]['availability']==='available','The not-inspected filter missed an uninspected lot.');

            // ---- A pending inspection does not block use either.
            $pendingResult=$quality->inspect($reviewer,['operation_id'=>Values::uuid(),'lot_id'=>$lotA['id'],'result'=>'pending','notes'=>'Sample sent to the laboratory.']);
            $this->check($pendingResult['result']==='pending'&&$state($lotA['id'])==='pending','A pending inspection changed the lot status.');
            $post($use,[['source'=>$lotA['id'],'qty'=>'1']]);
            $this->check(bccomp($balance($lotA['id']),'8',6)===0,'A pending inspection blocked consumption.');
            $this->check($quality->lotDetail($reviewer,$lotA['id'])['lot']['inspection_status']==='pending','Pending inspection status was not derived.');
            $this->rejects(fn()=>$quality->inspect($reviewer,['operation_id'=>Values::uuid(),'lot_id'=>$lotA['id'],'result'=>'failed']),\DomainException::class,'A failed inspection without any explanation was accepted.');
            $this->rejects(fn()=>$quality->inspect($reviewer,['operation_id'=>Values::uuid(),'lot_id'=>$lotA['id'],'result'=>'pending','disposition'=>'released']),\DomainException::class,'A pending inspection released a lot.');

            // ---- A failed inspection results in an enforceable hold.
            $inspection=['operation_id'=>Values::uuid(),'lot_id'=>$lotA['id'],'specification_id'=>$spec['id'],'result'=>'passed','measurements'=>['moisture'=>'7','appearance'=>'Conforming'],'notes'=>'Out-of-limit test sample','disposition'=>'keep'];
            $failed=$quality->inspect($reviewer,$inspection);
            $this->check($failed['result']==='failed'&&!$failed['passed']&&$failed['disposition']==='held'&&$state($lotA['id'])==='held','An out-of-limit measurement did not fail the inspection and hold the lot.');
            $this->check($quality->inspect($reviewer,$inspection)===$failed,'Inspection retry was not idempotent.');
            $this->check($db->table('quality_inspections')->where('lot_id',$lotA['id'])->countAllResults()===2,'Inspection retry duplicated data.');
            $this->rejects(fn()=>$post($use,[['source'=>$lotA['id'],'qty'=>'1']]),Conflict::class,'A lot held by a failed inspection was consumed.');
            $this->check(bccomp($balance($lotA['id']),'8',6)===0,'A refused consumption changed the balance.');
            $this->rejects(fn()=>QualityService::assertUsable($db->table('material_lots')->where('id',$lotA['id'])->get()->getRowArray(),$today),Conflict::class,'assertUsable allowed a held lot.');
            $this->rejects(fn()=>$quality->inspect($person,$inspection),Forbidden::class,'Personnel recorded a QA inspection.');
            $this->check($db->table('quality_checks')->where(['lot_id'=>$lotA['id'],'new_status'=>'held'])->countAllResults()===1,'The hold was not recorded in the lot history.');

            // ---- Corrective actions: linked to the record, lot and inspection, with accountable follow-up.
            $actionPayload=['id'=>Values::uuid(),'lot_id'=>$lotA['id'],'inspection_id'=>$failed['id'],'title'=>'Investigate moisture deviation','description'=>'Identify the cause and document corrective work.','assigned_to'=>$person->id,'due_on'=>$today];
            $action=$quality->createAction($reviewer,$actionPayload);
            $stored=$db->table('corrective_actions')->where('id',$action['id'])->get()->getRowArray();
            $this->check($stored['record_id']===$recordA&&$stored['lot_id']===$lotA['id']&&$stored['inspection_id']===$failed['id'],'The action was not linked to the lot, its inspection and the record that made it.');
            $this->rejects(fn()=>$quality->createAction($reviewer,$actionPayload),Conflict::class,'An action was created twice.');
            $this->rejects(fn()=>$quality->createAction($person,array_replace($actionPayload,['id'=>Values::uuid()])),Forbidden::class,'Personnel opened a corrective action.');
            $this->rejects(fn()=>$quality->createAction($reviewer,['id'=>Values::uuid(),'title'=>'Unlinked','description'=>'No link.','assigned_to'=>$person->id,'due_on'=>$today]),\DomainException::class,'An unlinked corrective action was accepted.');
            $this->rejects(fn()=>$quality->createAction($reviewer,array_replace($actionPayload,['id'=>Values::uuid(),'assigned_to'=>999999999])),\DomainException::class,'An unknown assignee was accepted.');
            $this->rejects(fn()=>$quality->setStatus($reviewer,$lotA['id'],['status'=>'released','reason'=>'Should wait for the action.']),Conflict::class,'An open corrective action did not block release.');
            $progress=$quality->updateAction($person,$action['id'],['version'=>1,'status'=>'in_progress','remarks'=>'Investigation started.']);
            $this->rejects(fn()=>$quality->updateAction($person,$action['id'],['version'=>1,'status'=>'resolved','remarks'=>'Stale write.']),Conflict::class,'A stale corrective action update succeeded.');
            $resolved=$quality->updateAction($person,$action['id'],['version'=>$progress['version'],'status'=>'resolved','remarks'=>'Cause identified; adjustment documented and repeat sample passed.']);
            $this->rejects(fn()=>$quality->updateAction($person,$action['id'],['version'=>$resolved['version'],'status'=>'verified','remarks'=>'Self verification.']),Forbidden::class,'The assignee verified the corrective action.');
            $verified=$quality->updateAction($reviewer,$action['id'],['version'=>$resolved['version'],'status'=>'verified','remarks'=>'Evidence independently checked.']);
            $this->check($verified['status']==='verified','The corrective action was not verified.');
            $this->check($db->table('corrective_action_history')->where('action_id',$action['id'])->countAllResults()===4,'Corrective action history is incomplete.');
            $this->check($state($lotA['id'])==='held','Verification automatically released a lot.');
            $this->check(count($quality->actionGrid($person,[])['data'])===1&&$quality->actionGrid($reviewer,['lot_id'=>$lotA['id']])['recordsFiltered']===1,'The action list is not scoped to the person.');
            $actionDetail=$quality->actionDetail($person,$action['id']);
            $this->check(count($actionDetail['history'])===4&&$actionDetail['lot']['availability']==='held'&&$actionDetail['lot']['inspection_status']==='failed','Corrective action detail is incomplete.');

            // ---- Release is a QA decision with gates; a failed result is never silently overridden.
            $this->rejects(fn()=>$quality->setStatus($reviewer,$lotA['id'],['status'=>'released','reason'=>'Action verified.']),Conflict::class,'A lot with a failed latest inspection was released without acknowledgement.');
            $this->rejects(fn()=>$quality->setStatus($person,$lotA['id'],['status'=>'released','reason'=>'No permission.','acknowledge_failed'=>'1']),Forbidden::class,'Personnel released a lot.');
            $newSpec=$quality->publish($reviewer,array_replace($specPayload,['document_revision'=>'002','expected_revision'=>1]));
            $this->rejects(fn()=>$quality->inspect($reviewer,array_replace($inspection,['operation_id'=>Values::uuid(),'measurements'=>['moisture'=>'3','appearance'=>'Conforming']])),Conflict::class,'An inspection against a superseded specification was accepted.');
            $passed=$quality->inspect($reviewer,['operation_id'=>Values::uuid(),'lot_id'=>$lotA['id'],'specification_id'=>$newSpec['id'],'result'=>'passed','measurements'=>['moisture'=>'3','appearance'=>'Conforming'],'findings'=>'Repeat sample conforms.','disposition'=>'released']);
            $this->check($passed['result']==='passed'&&$passed['disposition']==='released'&&$state($lotA['id'])==='released','A passing re-inspection did not release the lot.');
            $post($use,[['source'=>$lotA['id'],'qty'=>'1']]);
            $this->check(bccomp($balance($lotA['id']),'7',6)===0,'A released lot could not be consumed.');
            $revisions=$quality->specification($reviewer,(int)$spec['id']);
            $this->check($revisions['status']==='superseded'&&count($revisions['revisions'])===2&&$quality->specification($reviewer,(int)$newSpec['id'])['status']==='current','Specification revisions and history are wrong.');
            $this->check(count($quality->lotDetail($reviewer,$lotA['id'])['inspections'])===3,'The inspection history is incomplete.');
            $future=$quality->publish($reviewer,array_replace($specPayload,['document_revision'=>'003','effective_on'=>date('Y-m-d',strtotime($today.' +10 days')),'expected_revision'=>2]));
            $this->check($quality->specification($reviewer,(int)$future['id'])['status']==='scheduled'&&(int)$quality->currentSpecification($material)['id']===(int)$newSpec['id'],'A scheduled specification replaced the current one early.');

            // ---- Explicit hold, rejection and cascade stay enforceable until QA decides otherwise.
            $post($receipt,[['qty'=>'6','code'=>$prefix.'_b']]);
            $lotB=$lotRow($prefix.'_b');
            $post($transform,[['source'=>$lotB['id'],'qty'=>'2','code'=>$prefix.'_child']]);
            $child=$lotRow($prefix.'_child');
            $held=$quality->setStatus($reviewer,$lotB['id'],['status'=>'held','reason'=>'Supplier alert for this batch.','cascade'=>'1']);
            $this->check($held['cascaded']===1&&$state($lotB['id'])==='held'&&$state($child['id'])==='held','Cascading hold did not reach the lots made from the held lot.');
            $this->rejects(fn()=>$post($use,[['source'=>$lotB['id'],'qty'=>'1']]),Conflict::class,'An explicitly held lot was consumed.');
            $this->rejects(fn()=>$quality->setStatus($reviewer,$lotB['id'],['status'=>'held','reason'=>'Again.']),\DomainException::class,'A repeated hold was accepted.');
            $quality->setStatus($reviewer,$lotB['id'],['status'=>'released','reason'=>'Supplier cleared the batch.']);
            $post($use,[['source'=>$lotB['id'],'qty'=>'1']]);
            $this->check($state($child['id'])==='held','Releasing a lot silently released the lots made from it.');
            $quality->setStatus($reviewer,$lotB['id'],['status'=>'rejected','reason'=>'Contaminated.']);
            $this->rejects(fn()=>$post($use,[['source'=>$lotB['id'],'qty'=>'1']]),Conflict::class,'A rejected lot was consumed.');
            $stillRejected=$quality->inspect($reviewer,['operation_id'=>Values::uuid(),'lot_id'=>$lotB['id'],'result'=>'failed','findings'=>'Confirmed in the laboratory.']);
            $this->check($stillRejected['disposition']==='rejected'&&$state($lotB['id'])==='rejected','A failed inspection relaxed a rejection.');
            $this->rejects(fn()=>$post($use,[['source'=>$lotB['id'],'qty'=>'1']]),Conflict::class,'A rejected lot was consumed after a failed inspection.');
            $quality->setStatus($reviewer,$lotB['id'],['status'=>'released','reason'=>'Decision reversed after investigation.','acknowledge_failed'=>'1']);
            $this->check($state($lotB['id'])==='released','A rejection could not be lifted by an authorized QA decision.');

            // ---- Validations that protect data integrity stay on.
            $post($receipt,[['qty'=>'3','code'=>$prefix.'_c']]);
            $lotC=$lotRow($prefix.'_c');
            $this->rejects(fn()=>$post($use,[['source'=>$lotC['id'],'qty'=>'3.5']]),Conflict::class,'More than the remaining quantity was consumed.');
            $db->table('material_lots')->where('id',$lotC['id'])->update(['expires_on'=>date('Y-m-d',strtotime($today.' -2 days'))]);
            $this->rejects(fn()=>$post($use,[['source'=>$lotC['id'],'qty'=>'1']]),Conflict::class,'An expired lot was consumed.');
            $quality->setStatus($reviewer,$lotC['id'],['status'=>'held','reason'=>'Expired material.']);
            $this->rejects(fn()=>$quality->setStatus($reviewer,$lotC['id'],['status'=>'released','reason'=>'Try releasing.']),Conflict::class,'Expired material was released.');

            // ---- A plant requirement can still start a lot on hold.
            $post($heldReceipt,[['qty'=>'4','code'=>$prefix.'_h']]);
            $lotH=$lotRow($prefix.'_h');
            $this->check($lotH['quality_status']==='held','The hold release policy was ignored.');
            $this->rejects(fn()=>$post($use,[['source'=>$lotH['id'],'qty'=>'1']]),Conflict::class,'A lot created on hold was consumed.');
            $quality->setStatus($reviewer,$lotH['id'],['status'=>'released','reason'=>'QA release as the plant requires.']);
            $post($use,[['source'=>$lotH['id'],'qty'=>'1']]);

            // ---- Actions can start from a record or an inspection, and a hold is a deliberate choice.
            $recordAction=$quality->createAction($reviewer,['id'=>Values::uuid(),'record_id'=>$recordA,'title'=>'Review the receipt practice','description'=>'Record-level follow-up.','assigned_to'=>$person->id,'due_on'=>$today]);
            $this->check($db->table('corrective_actions')->where('id',$recordAction['id'])->get()->getRowArray()['lot_id']===null,'A record-only action gained a lot.');
            $this->check($state($lotH['id'])==='released','Opening an action held a lot without being asked.');
            $quality->createAction($reviewer,['id'=>Values::uuid(),'lot_id'=>$lotH['id'],'title'=>'Hold while investigating','description'=>'Deliberate hold.','assigned_to'=>$person->id,'due_on'=>$today,'hold_lot'=>'1']);
            $this->check($state($lotH['id'])==='held','The requested hold was not applied.');
            $this->check(count($quality->actionGrid($person,['assignee'=>'me'])['data'])===3,'The assigned actions are not all listed.');

            // ---- Overview and queue honour what each person may see.
            $overview=$quality->overview($reviewer);
            $this->check($overview['canQa']&&$overview['counts']['lots_held']>=3&&$overview['counts']['lots_not_inspected']>=1&&$overview['counts']['actions_open']>=2,'The quality overview counts are wrong.');
            $mine=$quality->overview($person);
            $this->check(!$mine['canQa']&&!isset($mine['counts']['lots_held'])&&$mine['counts']['actions_open']===2,'Personnel saw quality data beyond their assigned actions.');
            $heldQueue=$quality->inspectionGrid($reviewer,['availability'=>'held']);
            $this->check($heldQueue['recordsFiltered']>=3&&array_unique(array_column($heldQueue['data'],'availability'))===['held'],'The availability filter is wrong.');

            // ---- Accounts and administration (unchanged by the redesign).
            $person->generateAccessToken('qa-smoke-device');
            $administration->updateUser($admin,(int)$person->id,array_replace($personPayload,['password'=>'','enabled'=>false,'version'=>1,'reason'=>'Test account suspension.']));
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
            $this->rejects(fn()=>$administration->updateMaster($admin,'materials',$material,['name'=>$master['name'],'unit'=>'g','active'=>true,'version'=>$master['version'],'reason'=>'Unsafe unit change.']),Conflict::class,'Historical material unit was changed.');
            $this->rejects(fn()=>$administration->updateMaster($admin,'storage_locations',1,['name'=>'Main storage','active'=>false,'version'=>1,'reason'=>'Unsafe archive.']),Conflict::class,'Default storage location was archived.');
            CLI::write('MySQL optional QA, specifications, inspection results, enforceable holds and rejections, release gates, corrective actions, accounts and permission checks passed.','green');
            return EXIT_SUCCESS;
        } catch (\Throwable $e) {
            CLI::error($e->getMessage()); CLI::error($e->getTraceAsString()); return EXIT_ERROR;
        }
    }
}
