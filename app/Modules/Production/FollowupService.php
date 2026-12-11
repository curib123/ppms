<?php
declare(strict_types=1);
namespace App\Modules\Production;

use App\Modules\Core\{Access,Transaction,Values,Conflict};
use DomainException;

final class FollowupService
{
    public function __construct(private $db){}
    public function review(object $user,string $id,array $data): void
    {
        Access::require($user,'ppm.review');
        $action=$data['action']??'';
        if(!in_array($action,['evaluated','checked','reviewed','approved','note','correction_requested'],true))throw new DomainException('Unknown review action.');
        Access::require($user,ReviewWorkflowService::permission($action));
        $version=filter_var($data['version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($version===false)throw new DomainException('The record version is required for review.');
        $position=Values::text($data['position']??null,180);
        $remarks=Values::text($data['remarks']??null,2000);
        Transaction::run($this->db,function()use($user,$id,$action,$version,$position,$remarks,$data){
            Transaction::graphLock($this->db);
            $r=(new RecordService($this->db))->get($user,$id);
            Access::department($this->db, $user, (int) $r['department_id'], 'ppm.review', ReviewWorkflowService::permission($action));
            if($r['status']!=='submitted'||$r['reversed_at']!==null)throw new DomainException('Review requires a submitted record that has not been reversed.');
            if((int)$r['version']!==$version)throw new Conflict('Record changed. Reload its current version before recording a review.');
            $workflow = new ReviewWorkflowService($this->db);
            $state = $workflow->state($user, $r);
            $audit = ['record_version' => $version];
            if ($state) {
                $workflow->advance($r, $state, $action, $data);
                $audit += ['workflow_id' => $state['id'], 'workflow_step' => $state['position']];
            } elseif (isset($data['workflow_id']) || isset($data['workflow_step'])) {
                throw new Conflict('The review workflow changed. Reload the record before continuing.');
            } elseif (!$r['review_enabled']) {
                throw new DomainException('Optional review is not enabled for this submitted record.');
            }
            $this->db->table('review_actions')->insert(['record_id'=>$id,'record_version'=>$version,'user_id'=>$user->id,'reviewer_name'=>$user->username??(string)$user->id,'reviewer_position'=>$position,'action'=>$action,'remarks'=>$remarks]);
            Transaction::audit($this->db,(int)$user->id,'review.'.$action,$id,$audit);
        });
    }
}
