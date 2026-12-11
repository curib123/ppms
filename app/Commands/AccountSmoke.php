<?php
namespace App\Commands;

use App\Modules\Administration\{AdministrationService, RoleService};
use App\Modules\Core\{Access, Conflict, Forbidden, Transaction, Values};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Inventory\LotState;
use App\Modules\Production\{FollowupService, RecordService, ReviewWorkflowService};
use App\Modules\Reporting\QueryService;
use CodeIgniter\CLI\{BaseCommand,CLI};
use CodeIgniter\Shield\Entities\User;
use Config\AuthGroups;

final class AccountSmoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:account-smoke';
    protected $description='Check account administration, roles and the lot rules production enforces against disposable MySQL.';

    private function check(bool $ok,string $message): void
    {
        if (!$ok) throw new \RuntimeException($message);
    }

    private function rejects(callable $operation,string $exception,string $message): void
    {
        try {$operation();} catch (\Throwable $error) {if ($error instanceof $exception) return; throw $error;}
        throw new \RuntimeException($message);
    }

    private function scopedReviews($db, object $admin, string $prefix, string $password, int $department): void
    {
        $forms = new ConfigurationService($db);
        $records = new RecordService($db);
        $reviews = new FollowupService($db);
        $workflows = new ReviewWorkflowService($db);
        $queries = new QueryService($db);
        $roles = new RoleService($db);
        $accounts = new AdministrationService($db);
        $other = $forms->master($admin, 'departments', ['code' => $prefix . '_other', 'name' => 'Other review department']);
        $create = function (string $suffix, array $groups, array $departments) use ($accounts, $admin, $prefix, $password): object {
            $username = $prefix . '_' . $suffix;
            $account = $accounts->createUser($admin, [
                'username' => $username, 'email' => $username . '@example.test', 'password' => $password,
                'groups' => $groups, 'department_ids' => $departments, 'enabled' => true,
            ]);
            return auth()->getProvider()->findById($account['id']);
        };
        $teamLeader = $create('mixed', ['warehouse', 'team_leader'], [$department]);
        $outsider = $create('other', ['warehouse', 'team_leader'], [$other]);
        $managerRole = $roles->save($admin, null, [
            'code' => $prefix . '_workflow', 'title' => 'Scoped workflow manager', 'department_scope' => 'assigned',
            'permissions' => ['ppm.read', AuthGroups::MANAGE_REVIEW_WORKFLOWS],
        ]);
        $manager = $create('manager', ['warehouse', $managerRole], [$department]);
        $this->check(!$manager->can('ppm.configure') && !$manager->can('ppm.review'), 'Workflow management granted unrelated permissions.');

        $plantRole = $roles->save($admin, null, [
            'code' => $prefix . '_plant', 'title' => 'Plant reader', 'department_scope' => 'all', 'permissions' => ['ppm.read'],
        ]);
        $create('plant', [$plantRole], []);
        $reporter = $create('reports', [$plantRole, 'team_leader'], [$department]);
        $this->rejects(fn () => $roles->save($admin, null, [
            'code' => $prefix . '_trace', 'title' => 'Department trace', 'department_scope' => 'assigned',
            'permissions' => [AuthGroups::TRACEABILITY],
        ]), \DomainException::class, 'An assigned-department role accepted plant-wide traceability.');
        $this->rejects(fn () => $roles->save($admin, $plantRole, [
            'title' => 'Plant reader', 'department_scope' => 'assigned', 'permissions' => ['ppm.read'], 'version' => 1,
        ]), Conflict::class, 'Role scope narrowed without first assigning its active member a department.');

        $form = static function (string $suffix, int $dept) use ($forms, $admin, $prefix): int {
            return $forms->publish($admin, [
                'template_key' => $prefix . '_' . $suffix, 'document_number' => $prefix, 'title' => 'Permission test ' . $suffix,
                'department_id' => $dept, 'review_enabled' => true,
                'schema' => ['columns' => [['key' => 'qty', 'type' => 'decimal', 'label' => 'Quantity', 'required' => true]]],
            ]);
        };
        $localForm = $form('local', $department);
        $outsideForm = $form('outside', $other);
        $draft = fn (object $user, int $formId): array => $records->saveDraft($user, [
            'form_version_id' => $formId, 'operation_id' => Values::uuid(), 'production_date' => LotState::today(),
            'rows' => [['qty' => '1']],
        ]);
        $post = fn (array $draft): array => $records->submit($admin, $draft['id'], [
            'operation_id' => Values::uuid(), 'version' => $draft['version'],
        ]);
        $localRecord = $post($draft($admin, $localForm));
        $outsideRecord = $post($draft($admin, $outsideForm));
        $this->check($records->get($reporter, $outsideRecord['id'])['id'] === $outsideRecord['id'],
            'The reporting scope fixture lost plant-wide read access.');
        $date = LotState::today();
        $this->check(array_column($queries->reports($reporter, $date, $date), 'id') === [$localRecord['id']],
            'Plant-wide record reading widened the department reporting permission.');
        $this->check($records->get($teamLeader, $outsideRecord['id'])['id'] === $outsideRecord['id'], 'Plant-wide read access was lost.');
        $this->check($draft($teamLeader, $localForm)['status'] === 'draft', 'Department production access was lost.');
        $this->rejects(fn () => $draft($teamLeader, $outsideForm), Forbidden::class, 'Plant-wide reading widened department submission.');
        $this->check(!Access::allDepartments($teamLeader, 'ppm.review'), 'Plant-wide reading widened department reviews.');
        $listed = $queries->reviews($teamLeader, ['status' => 'all', 'search' => ['value' => $prefix]]);
        $this->check(array_column($listed['data'], 'id') === [$localRecord['id']], 'Review queue included a record outside review scope.');
        $this->rejects(fn () => $reviews->review($teamLeader, $outsideRecord['id'], [
            'version' => $outsideRecord['version'], 'action' => 'reviewed', 'position' => 'Team leader', 'remarks' => 'Out of scope.',
        ]), Forbidden::class, 'Plant-wide reading widened review actions.');
        $this->rejects(fn () => $workflows->editor($teamLeader, $localForm), Forbidden::class, 'A reviewer gained access to the workflow builder.');
        $this->rejects(fn () => $workflows->editor($manager, $outsideForm), Conflict::class, 'Workflow management exceeded its department.');
        $this->rejects(fn () => $workflows->save($manager, $localForm, 0, [
            ['action' => 'reviewed', 'reviewer_id' => $outsider->id],
        ]), \DomainException::class, 'A reviewer outside the department was assignable.');
        $workflow = $workflows->save($manager, $localForm, 0, [['action' => 'reviewed', 'reviewer_id' => $teamLeader->id]]);
        $reassignment = [
            'version' => $localRecord['version'], 'workflow_id' => $workflow, 'workflow_step' => 1,
            'current_reviewer_id' => $teamLeader->id, 'reviewer_id' => $admin->id, 'reason' => 'Reassign the pending review.',
        ];
        $this->rejects(fn () => $workflows->reassign($teamLeader, $localRecord['id'], $reassignment), Forbidden::class, 'A reviewer could manage their own assignment.');
        $workflows->reassign($manager, $localRecord['id'], $reassignment);
        $this->rejects(fn () => $workflows->reassign($manager, $localRecord['id'], $reassignment), Conflict::class, 'A stale reassignment overwrote the current reviewer.');
        $reviewData = $reassignment + ['action' => 'reviewed', 'position' => 'Administrator', 'remarks' => 'Complete.'];
        $this->rejects(fn () => $reviews->review($teamLeader, $localRecord['id'], $reviewData), Forbidden::class, 'The original reviewer retained authority after reassignment.');
        $reviews->review($admin, $localRecord['id'], $reviewData);
        $state = $workflows->state($admin, $records->get($admin, $localRecord['id']));
        $this->check($state['status'] === 'completed' && (int) $state['steps'][0]['reviewer_id'] === (int) $admin->id,
            'The replacement reviewer could not complete the original workflow step.');
    }

    public function run(array $params)
    {
        $db=db_connect();
        if (!str_starts_with((string)$db->getDatabase(),'ppms_test') || getenv('PPMS_INTEGRATION_TEST')!=='1') {
            CLI::error('Use a disposable ppms_test* database and PPMS_INTEGRATION_TEST=1.');return EXIT_ERROR;
        }
        try {
            $prefix='acc_'.bin2hex(random_bytes(4));
            $password='PPMS-Account-Smoke-only-12!';
            $today=LotState::today();
            $users=auth()->getProvider();
            $users->save(new User(['username'=>$prefix.'_admin','email'=>$prefix.'@example.test','password'=>$password,'active'=>1]));
            $admin=$users->findById($users->getInsertID());$admin->addGroup('admin');
            $configuration=new ConfigurationService($db);$administration=new AdministrationService($db);$records=new RecordService($db);
            $department=$configuration->master($admin,'departments',['code'=>$prefix,'name'=>'Account test department']);
            $material=$configuration->master($admin,'materials',['code'=>$prefix,'name'=>'Account test material','unit'=>'kg']);
            $personPayload=['username'=>$prefix.'_person','email'=>$prefix.'_person@example.test','password'=>$password,'groups'=>['personnel'],'department_ids'=>[$department],'enabled'=>true];
            $personResult=$administration->createUser($admin,$personPayload);$person=$users->findById($personResult['id']);
            $reviewerPayload=['username'=>$prefix.'_qa','email'=>$prefix.'_qa@example.test','password'=>$password,'groups'=>['qa'],'department_ids'=>[],'enabled'=>true];
            $reviewerResult=$administration->createUser($admin,$reviewerPayload);$reviewer=$users->findById($reviewerResult['id']);
            $this->check($person->can('ppm.submit') && !$person->can('ppm.manage') && !$person->can('ppm.review'),'Personnel role assignment is wrong.');
            $this->check($reviewer->can('ppm.review') && $reviewer->can('ppm.amend') && !$reviewer->can('ppm.submit'),'Quality officer role assignment is wrong.');
            $this->rejects(fn()=>$administration->createUser($person,$reviewerPayload),Forbidden::class,'Personnel created an account.');
            $this->rejects(fn()=>$administration->createUser($admin,array_replace($reviewerPayload,['groups'=>['unknown']])),\DomainException::class,'Invalid role was accepted.');
            $this->rejects(fn()=>$administration->createUser($admin,array_replace($reviewerPayload,['groups'=>['personnel'],'department_ids'=>[]])),\DomainException::class,'Personnel without a department was accepted.');
            $this->scopedReviews($db, $admin, $prefix, $password, $department);

            // ---- Lot rules that production enforces.
            $qty=['key'=>'qty','type'=>'decimal','label'=>'Quantity','required'=>true];
            $code=['key'=>'code','type'=>'text','label'=>'Lot code','required'=>true];
            $source=['key'=>'source','type'=>'lot_reference','label'=>'Source lot','required'=>true];
            $form=function(array $columns,array $process)use($configuration,$admin,$department,$prefix){
                static $count=0;$count++;
                return $configuration->publish($admin,['template_key'=>$prefix.'_f'.$count,'document_number'=>'TEST-LOT','title'=>'Lot rule form '.$count,'department_id'=>$department,
                    'schema'=>['header'=>[],'columns'=>$columns,'summary'=>[]],'process'=>$process]);
            };
            // The retired "held" policy is accepted from earlier revisions and makes an available lot.
            $receipt=$form([$qty,$code],['outputs'=>[['material_id'=>$material,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'held']]]);
            $use=$form([$source,$qty],['inputs'=>[['material_id'=>$material,'lot_field'=>'source','quantity_field'=>'qty']]]);
            $post=function(int $formId,array $rows)use($records,$admin,$today){
                $draft=$records->saveDraft($admin,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$formId,'production_date'=>$today,'header'=>[],'rows'=>$rows]);
                $records->submit($admin,$draft['id'],['version'=>$draft['version'],'operation_id'=>Values::uuid()]);
            };
            $post($receipt,[['qty'=>'3','code'=>$prefix.'_a']]);
            $lot=$db->table('material_lots')->where('code',$prefix.'_a')->get()->getRowArray();
            $this->check($lot['quality_status']==='pending'&&LotState::availability($lot)==='available','A new lot was not available.');
            $balance=fn()=>$db->table('inventory_balances')->where('lot_id',$lot['id'])->get()->getRowArray()['quantity'];
            $mark=fn(array $changes)=>$db->table('material_lots')->where('id',$lot['id'])->update($changes);
            // Holds and rejections recorded before quality assurance was retired are still enforced.
            foreach(['held','rejected'] as $blocked){
                $mark(['quality_status'=>$blocked]);
                $this->rejects(fn()=>$post($use,[['source'=>$lot['id'],'qty'=>'1']]),Conflict::class,'A '.$blocked.' lot was consumed.');
            }
            $mark(['quality_status'=>'released']);
            $this->rejects(fn()=>$post($use,[['source'=>$lot['id'],'qty'=>'3.5']]),Conflict::class,'More than the remaining quantity was consumed.');
            $mark(['expires_on'=>date('Y-m-d',strtotime($today.' -2 days'))]);
            $this->rejects(fn()=>$post($use,[['source'=>$lot['id'],'qty'=>'1']]),Conflict::class,'An expired lot was consumed.');
            $this->check(bccomp($balance(),'3',6)===0,'A refused consumption changed the balance.');
            $mark(['expires_on'=>null]);
            $post($use,[['source'=>$lot['id'],'qty'=>'1']]);
            $this->check(bccomp($balance(),'2',6)===0,'An available lot could not be consumed.');

            // ---- Accounts and administration.
            $person->generateAccessToken('account-smoke-device');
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
            CLI::write('MySQL accounts, roles, permission checks and enforced lot rules passed.','green');
            return EXIT_SUCCESS;
        } catch (\Throwable $e) {
            CLI::error($e->getMessage()); CLI::error($e->getTraceAsString()); return EXIT_ERROR;
        }
    }
}
