<?php
declare(strict_types=1);
namespace App\Commands;

use App\Modules\Core\{Conflict,Forbidden,Values};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Production\{CorrectionService,FollowupService,RecordService,ReviewWorkflowService};
use App\Modules\Reporting\QueryService;
use CodeIgniter\CLI\{BaseCommand,CLI};
use CodeIgniter\Shield\Entities\User;

final class ReviewRegression extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:review-regression';
    protected $description='Verify version-bound optional reviews and reopened queues against disposable MySQL.';

    private function check(bool $ok,string $message): void
    {
        if(!$ok)throw new \RuntimeException($message);
    }

    private function rejects(callable $operation,string $exception,string $message): void
    {
        try{$operation();}catch(\Throwable $error){if($error instanceof $exception)return;throw $error;}
        throw new \RuntimeException($message);
    }

    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){
            CLI::error('Use a disposable ppms_test* database and PPMS_INTEGRATION_TEST=1.');return EXIT_ERROR;
        }
        try{
            $prefix='review_'.bin2hex(random_bytes(4));$users=auth()->getProvider();
            $createUser=function(string $suffix,string $group)use($users,$prefix){
                $name=$prefix.'_'.$suffix;
                $users->save(new User(['username'=>$name,'email'=>$name.'@example.test','password'=>'PPMS-Review-Test-2026!','active'=>1]));
                $user=$users->findById($users->getInsertID());$user->addGroup($group);return $user;
            };
            $admin=$createUser('admin','admin');$qa=$createUser('qa','qa');
            $configuration=new ConfigurationService($db);$records=new RecordService($db);
            $followup=new FollowupService($db);$corrections=new CorrectionService($db);$queries=new QueryService($db);
            $department=$configuration->master($admin,'departments',['code'=>$prefix,'name'=>'Review regression department']);
            $material=$configuration->master($admin,'materials',['code'=>$prefix,'name'=>'Review regression material','unit'=>'kg']);
            $templateData=['template_key'=>$prefix,'document_number'=>$prefix,'title'=>'Review regression receipt','department_id'=>$department,'review_enabled'=>true,
                'schema'=>['header'=>[['key'=>'remarks','label'=>'Remarks','type'=>'text']],
                    'columns'=>[['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true],['key'=>'code','label'=>'Lot code','type'=>'text','required'=>true]]],
                'process'=>['outputs'=>[['material_id'=>$material,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'pending']]]];
            $template=$configuration->publish($admin,$templateData);
            $createRecord=function(int $form,string $suffix,string $date='2026-12-03')use($records,$admin,$prefix){
                $draft=$records->saveDraft($admin,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$form,
                    'production_date'=>$date,'header'=>['remarks'=>'Original entry'],'rows'=>[['qty'=>'2','code'=>$prefix.'_'.$suffix]]]);
                return $records->submit($admin,$draft['id'],['version'=>$draft['version'],'operation_id'=>Values::uuid()]);
            };
            $record=$createRecord($template,'current');$id=$record['id'];$version=(int)$record['version'];
            $this->check($records->get($admin,$id)['status']==='submitted','Optional review blocked official posting.');
            $this->check($db->table('review_actions')->where('record_id',$id)->countAllResults()===0,'Submission invented a review.');
            $lot=$db->table('material_lots')->where('code',$prefix.'_current')->get()->getRowArray();
            $this->check($lot!==null&&$lot['quality_status']==='pending','Posting did not leave the new lot available.');

            $queueState=function(string $recordId,bool $pending,?string $status)use($queries,$admin,$prefix){
                $params=['search'=>['value'=>$prefix],'length'=>100];
                $all=array_column($queries->reviews($admin,['status'=>'all']+$params)['data'],null,'id');
                $open=array_column($queries->reviews($admin,['status'=>'pending']+$params)['data'],null,'id');
                $this->check(isset($all[$recordId]),'Submitted optional-review record disappeared from the complete queue.');
                $this->check(isset($open[$recordId])===$pending,'Pending queue did not reflect the current review decision.');
                $this->check($all[$recordId]['review_status']===$status,'Review status was replaced by a note, intermediate action, or old version.');
            };
            $review=function(string $action,int $expectedVersion)use($followup,$admin,$id){
                $followup->review($admin,$id,['version'=>$expectedVersion,'action'=>$action,'position'=>'Regression reviewer','remarks'=>'Review regression '.$action]);
            };
            $queueState($id,true,null);
            $review('note',$version);$queueState($id,true,null);
            $review('evaluated',$version);$queueState($id,true,'evaluated');
            $review('reviewed',$version);$queueState($id,false,'reviewed');
            $review('note',$version);$queueState($id,false,'reviewed');
            $review('correction_requested',$version);$queueState($id,true,'correction_requested');
            foreach(['note','evaluated','checked'] as $action){
                $review($action,$version);$queueState($id,true,'correction_requested');
            }
            $review('approved',$version);$queueState($id,false,'approved');
            $review('note',$version);$queueState($id,false,'approved');
            $this->check((int)$records->get($admin,$id)['version']===$version,'Review changed the production record version.');
            $this->check($db->table('review_actions')->where('record_id',$id)->where('record_version !=',$version)->countAllResults()===0,'Review was not bound to the viewed version.');

            $amended=$corrections->amend($admin,$id,['version'=>$version,'operation_id'=>Values::uuid(),'reason'=>'Correct an entry after review',
                'changes'=>[['scope'=>'header','key'=>'remarks','value'=>'Amended entry']]]);
            $current=(int)$amended['version'];$queueState($id,true,null);
            $before=$db->table('review_actions')->where('record_id',$id)->countAllResults();
            $this->rejects(fn()=>$review('approved',$version),Conflict::class,'A stale page approved an amended record.');
            $this->rejects(fn()=>$followup->review($admin,$id,['action'=>'reviewed','position'=>'Reviewer','remarks'=>'Missing version']),\DomainException::class,'Review accepted an unknown record version.');
            $this->rejects(fn()=>$followup->review($admin,$id,['version'=>$current.'invalid','action'=>'reviewed','position'=>'Reviewer','remarks'=>'Invalid version']),\DomainException::class,'Review accepted a malformed record version.');
            $this->rejects(fn()=>$followup->review($qa,$id,['version'=>$current,'action'=>'approved','position'=>'Quality officer','remarks'=>'Missing approval permission']),Forbidden::class,'An evaluation role recorded an approval.');
            $this->check($db->table('review_actions')->where('record_id',$id)->countAllResults()===$before,'Rejected review appended history.');
            $review('checked',$current);$queueState($id,true,'checked');
            $review('approved',$current);$queueState($id,false,'approved');
            $review('note',$current);$queueState($id,false,'approved');
            $review('correction_requested',$current);$queueState($id,true,'correction_requested');
            $review('reviewed',$current);$queueState($id,false,'reviewed');

            // Model an existing pre-migration approval: NULL means its version was
            // never captured, not that it approves any later version of the record.
            $legacy=$createRecord($template,'legacy');
            $db->table('review_actions')->insert(['record_id'=>$legacy['id'],'record_version'=>null,'user_id'=>$admin->id,
                'reviewer_name'=>$admin->username,'reviewer_position'=>'Legacy reviewer','action'=>'approved','remarks'=>'Historical approval with no recorded version']);
            $legacyAction=(int)$db->insertID();$queueState($legacy['id'],true,null);
            $followup->review($admin,$legacy['id'],['version'=>(string)$legacy['version'],'action'=>'reviewed','position'=>'Current reviewer','remarks'=>'Current record version inspected']);
            $queueState($legacy['id'],false,'reviewed');
            $historical=$db->table('review_actions')->where('id',$legacyAction)->get()->getRowArray();
            $this->check($historical!==null&&$historical['record_version']===null&&$historical['action']==='approved','Legacy review history was rewritten.');

            $this->check($records->get($admin,$id)['status']==='submitted','Optional follow-up changed official posting.');
            $this->check($db->table('material_lots')->where('id',$lot['id'])->get()->getRowArray()['quality_status']==='pending','Document approval changed the lot status.');
            $balance=$db->table('inventory_balances')->where('lot_id',$lot['id'])->get()->getRowArray();
            $this->check(bccomp($balance['quantity'],'2',6)===0,'Optional follow-up changed posted stock.');

            $corrections->reverse($admin,$id,['version'=>$current,'operation_id'=>Values::uuid(),'reason'=>'Retire regression record']);
            $all=$queries->reviews($admin,['status'=>'all','search'=>['value'=>$prefix],'length'=>100]);
            $this->check(!in_array($id,array_column($all['data'],'id'),true),'Reversed record remained in the review queue.');
            $this->rejects(fn()=>$review('reviewed',$current),\DomainException::class,'Reversed record accepted a review.');

            $disabled=$configuration->publish($admin,array_replace($templateData,['template_key'=>$prefix.'_disabled','review_enabled'=>false]));
            $withoutReview=$createRecord($disabled,'disabled');
            $all=$queries->reviews($admin,['status'=>'all','search'=>['value'=>$prefix],'length'=>100]);
            $this->check(!in_array($withoutReview['id'],array_column($all['data'],'id'),true),'Review-disabled record appeared in the queue.');
            $this->rejects(fn()=>$followup->review($admin,$withoutReview['id'],['version'=>$withoutReview['version'],'action'=>'reviewed','position'=>'Reviewer','remarks'=>'Review disabled']),\DomainException::class,'Disabled optional review accepted an action.');

            $oldPayload = [
                'id' => Values::uuid(), 'operation_id' => Values::uuid(), 'form_version_id' => $template,
                'production_date' => '2026-12-03', 'rows' => [['qty' => '1', 'code' => $prefix . '_pinned']],
            ];
            $pinned = $records->saveDraft($admin, $oldPayload);
            $latest = $configuration->publish($admin, $templateData);
            $this->check((int)$records->newDraftTemplate($admin, $latest)['id']===$latest,'The latest form could not be opened.');
            $this->rejects(fn()=>$records->newDraftTemplate($admin,$template),Conflict::class,'A superseded version could open as a new record.');
            $outdated = array_replace($oldPayload, ['id' => Values::uuid(), 'operation_id' => Values::uuid()]);
            $this->rejects(fn()=>$records->saveDraft($admin,$outdated),Conflict::class,'A superseded version accepted a new draft.');
            $configuration->archive($admin, $template, 'Archive superseded revision for regression.');
            $updated = $records->saveDraft($admin, array_replace($oldPayload, [
                'operation_id' => Values::uuid(), 'version' => $pinned['version'],
            ]));
            $records->submit($admin, $updated['id'], ['version' => $updated['version'], 'operation_id' => Values::uuid()]);
            $saved = $records->get($admin, $updated['id']);
            $this->check($saved['status']==='submitted' && (int)$saved['form_version_id']===$template,'A saved draft lost its original revision after archival.');

            $workflows = new ReviewWorkflowService($db);
            $steps = [['action' => 'reviewed', 'reviewer_id' => (int) $qa->id]];
            $workflow = $workflows->save($admin, $latest, 0, $steps);
            $historicalRecord = $createRecord($latest, 'archived_workflow');
            $configuration->archive($admin, $latest, 'Archive the last published revision.');
            $archivedDraft = $configuration->saveDraft($admin, $templateData);
            $configuration->archive($admin, $archivedDraft, 'Archive an unpublished draft.');
            $replacement = $configuration->publish($admin, $templateData);
            $replacementRecord = $createRecord($replacement, 'replacement_workflow');
            $inherited = $workflows->state($qa, $records->get($qa, $replacementRecord['id']));
            $this->check($inherited && $inherited['can_act'] && $inherited['id'] !== $workflow,
                'Publishing a replacement after archiving the last published revision lost its reviewer.');
            $this->check($workflows->state($qa, $records->get($qa, $historicalRecord['id']))['id'] === $workflow,
                'Publishing a replacement changed an earlier record workflow.');
            $workflows->save($admin, $replacement, $inherited['id'], []);
            $configuration->archive($admin, $replacement, 'Archive a revision with its assigned workflow removed.');
            $cleared = $workflows->editor($admin, $configuration->publish($admin, $templateData));
            $this->check($cleared['steps'] === [], 'Publishing revived a workflow that had been explicitly removed.');

            $documents = [$prefix . '_sort_a', $prefix . '_sort_z'];
            foreach ($documents as $i => $document) {
                $form = $configuration->publish($admin, array_replace($templateData, ['template_key' => $document, 'document_number' => $document]));
                $candidate = $createRecord($form, 'sort_' . $i, $i === 0 ? '2026-12-01' : '2026-12-02');
                if ($i === 0) {
                    $followup->review($admin, $candidate['id'], [
                        'version' => $candidate['version'], 'action' => 'checked', 'position' => 'Reviewer', 'remarks' => 'Sorting fixture.',
                    ]);
                }
            }
            $params = ['status' => 'all', 'search' => ['value' => $prefix . '_sort_'], 'length' => 1];
            foreach (['asc' => $documents[0], 'desc' => $documents[1]] as $direction => $first) {
                $sorted = $queries->reviews($admin, $params + ['order' => [['column' => 0, 'dir' => $direction]]]);
                $this->check($sorted['recordsFiltered'] === 2 && array_column($sorted['data'], 'document_number') === [$first],
                    'The review queue ignored the requested document sort before paginating.');
            }
            $default = $queries->reviews($admin, $params);
            $this->check(array_column($default['data'], 'document_number') === [$documents[1]], 'The default queue order did not show the newest production date first.');
            $byStatus = $queries->reviews($admin, $params + ['order' => [['column' => 3, 'dir' => 'desc']]]);
            $this->check(array_column($byStatus['data'], 'document_number') === [$documents[0]], 'Sorting by status ignored the displayed review label.');
            CLI::write('Version-bound reviews, correction reopening, legacy history, independent posting, workflow inheritance and queue sorting checks passed.','green');
            return EXIT_SUCCESS;
        }catch(\Throwable $error){
            CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;
        }
    }
}
