<?php
namespace App\Controllers\Api\V1;
use App\Controllers\BaseController;
use App\Modules\Core\{Access,Forbidden,Conflict,Values};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Forms\Schema;
use App\Modules\Production\{RecordService,FollowupService,CorrectionService,ReviewWorkflowService};
use App\Modules\Production\OfflineProductionService;
use App\Modules\Traceability\TraceService;
use App\Modules\Reporting\QueryService;
use DomainException;
use Throwable;

final class Ppm extends BaseController
{
    private function run(callable $work)
    {
        $this->response->setHeader('Cache-Control','no-store');
        try {
            $user=auth('tokens')->user();
            if(!$user)throw new Forbidden('Authentication required.');
            Access::require($user,'ppm.read');
            $db=db_connect();
            return $this->response->setJSON(['success'=>true,'data'=>$work($user,$db),'errors'=>[]]);
        }catch(Forbidden $e){return $this->fail(403,$e->getMessage());}
        catch(Conflict $e){return $this->fail(409,$e->getMessage());}
        catch(DomainException|\JsonException $e){return $this->fail(422,$e->getMessage());}
        catch(Throwable $e){log_message('error','PPMS API failure: {message}',['message'=>$e->getMessage()]);return $this->fail(500,'Unexpected server error.');}
    }
    private function fail(int $status,string $message){return $this->response->setStatusCode($status)->setJSON(['success'=>false,'message'=>$message,'errors'=>[]]);}
    private function body():array{$data=$this->request->getJSON(true);if(!is_array($data))throw new DomainException('JSON object required.');return $data;}
    public function me(){return $this->run(fn($u,$db)=>[
        'id'=>$u->id, 'username'=>$u->username, 'groups'=>$u->getGroups(),
        'account_key'=>Values::fingerprint([(string) $u->id, (string) $u->created_at]),
    ]);}
    public function mobileOfflinePack()
    {
        return $this->run(function ($user, $db) {
            $this->requireProductionPersonnel($user);
            return (new OfflineProductionService($db))->pack($user, native: true);
        });
    }

    public function mobileOfflineReplay()
    {
        return $this->run(function ($user, $db) {
            $this->requireProductionPersonnel($user);
            if (strlen($this->request->getBody() ?? '') > 3000000) {
                throw new DomainException('Invalid or oversized offline record.');
            }
            return (new OfflineProductionService($db))->replay($user, $this->body());
        });
    }

    private function requireProductionPersonnel(object $user): void
    {
        if (!$user->inGroup('personnel')) {
            throw new Forbidden('The mobile production workspace requires the Production Personnel role.');
        }
    }
    public function master(){return $this->run(fn($u,$db)=>(new QueryService($db))->references($u));}
    public function templates(){return $this->run(fn($u,$db)=>(new QueryService($db))->templates($u));}
    public function template($id){return $this->run(fn($u,$db)=>(new RecordService($db))->template($u,(int)$id));}
    public function records(){return $this->run(fn($u,$db)=>(new QueryService($db))->grid($u,'records',$this->request->getGet()));}
    public function record($id)
    {
        return $this->run(function ($user, $db) use ($id) {
            $records = new RecordService($db);
            $record = $records->get($user, $id);
            if ($this->request->getGet('include') === 'worksheet') {
                $schema = $records->template($user, (int) $record['form_version_id'])['schema'];
                $record['worksheet'] = [
                    'header' => $schema['header'],
                    'tables' => Schema::tables($schema),
                    'summary' => $schema['summary'] ?? [],
                ];
            }
            $workflow = (new ReviewWorkflowService($db))->state($user, $record);
            return $workflow ? $record + ['review_workflow' => $workflow] : $record;
        });
    }
    public function save(){return $this->run(fn($u,$db)=>(new RecordService($db))->saveDraft($u,$this->body()));}
    public function patch($id){return $this->run(fn($u,$db)=>(new RecordService($db))->saveDraft($u,['id'=>$id]+$this->body()));}
    public function submit($id){return $this->run(fn($u,$db)=>(new RecordService($db))->submit($u,$id,$this->body()));}
    public function amend($id){return $this->run(fn($u,$db)=>(new CorrectionService($db))->amend($u,$id,$this->body()));}
    public function reverse($id){return $this->run(fn($u,$db)=>(new CorrectionService($db))->reverse($u,$id,$this->body()));}
    public function lots(){return $this->run(fn($u,$db)=>(new QueryService($db))->grid($u,'lots',$this->request->getGet()));}
    public function search(){return $this->run(fn($u,$db)=>(new TraceService($db))->search($u,(string)$this->request->getGet('code')));}
    public function trace($id,$direction){return $this->run(fn($u,$db)=>(new TraceService($db))->page($u,$id,$direction,(int)($this->request->getGet('limit')??100),$this->request->getGet('cursor')));}
    public function review($id){return $this->run(function($u,$db)use($id){(new FollowupService($db))->review($u,$id,$this->body());return ['record_status'=>'submitted'];});}
    public function report(){return $this->run(fn($u,$db)=>(new QueryService($db))->reports($u,(string)$this->request->getGet('from'),(string)$this->request->getGet('to')));}
    public function push(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->push($u,$this->body()));}
    public function pull(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->pull($u,$this->request->getGet()));}
    public function registerDevice(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->register($u,$this->body()));}
    public function devices(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->devices($u));}
    public function revokeDevice($id){return $this->run(function($u,$db)use($id){(new \App\Modules\Synchronization\SyncService($db))->revoke($u,$id);return ['revoked'=>true];});}
    public function conflicts(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->conflicts($u));}
    public function resolveConflict($id){return $this->run(function($u,$db)use($id){(new \App\Modules\Synchronization\SyncService($db))->resolve($u,(int)$id,$this->body());return ['resolved'=>true];});}
    public function lookup($kind){return $this->run(fn($u,$db)=>(new QueryService($db))->lookup($u,$kind,$this->request->getGet()));}
    public function lot($id){return $this->run(fn($u,$db)=>(new QueryService($db))->lot($u,$id));}
    public function pendingReviews(){return $this->run(fn($u,$db)=>(new QueryService($db))->reviews($u,$this->request->getGet()));}
    public function reviewApprove($id){return $this->run(function($u,$db)use($id){(new FollowupService($db))->review($u,$id,['action'=>'approved']+$this->body());return ['record_status'=>'submitted'];});}
    public function reviewReject($id){return $this->run(function($u,$db)use($id){(new FollowupService($db))->review($u,$id,['action'=>'correction_requested']+$this->body());return ['record_status'=>'submitted'];});}
}
