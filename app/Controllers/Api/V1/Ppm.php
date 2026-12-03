<?php
namespace App\Controllers\Api\V1;
use App\Controllers\BaseController;
use App\Modules\Core\{Forbidden,Conflict,Access,Values};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Production\{RecordService,FollowupService,CorrectionService};
use App\Modules\Traceability\TraceService;
use App\Modules\Reporting\QueryService;
use App\Modules\Inventory\InventoryService;
use App\Modules\Distribution\DistributionService;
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
            $db=db_connect();
            return $this->response->setJSON(['success'=>true,'data'=>$work($user,$db),'errors'=>[]]);
        }catch(Forbidden $e){return $this->fail(403,$e->getMessage());}
        catch(Conflict $e){return $this->fail(409,$e->getMessage());}
        catch(DomainException|\JsonException $e){return $this->fail(422,$e->getMessage());}
        catch(Throwable $e){log_message('error','PPMS API failure: {message}',['message'=>$e->getMessage()]);return $this->fail(500,'Unexpected server error.');}
    }
    private function fail(int $status,string $message){return $this->response->setStatusCode($status)->setJSON(['success'=>false,'message'=>$message,'errors'=>[]]);}
    private function body():array{$data=$this->request->getJSON(true);if(!is_array($data))throw new DomainException('JSON object required.');return $data;}
    private function mutationBody(): array
    {
        $data=$this->body();
        if(!is_string($data['operation_id']??null))throw new DomainException('A UUID operation_id is required for safe mutation retries.');
        Values::uuid($data['operation_id']);return $data;
    }
    public function me(){return $this->run(fn($u,$db)=>['id'=>$u->id,'username'=>$u->username,'groups'=>$u->getGroups()]);}
    public function master(){return $this->run(function($u,$db){
        $q=new QueryService($db);$p=$this->request->getGet();
        return isset($p['collection'])||isset($p['page'])||isset($p['limit'])?$q->referencePage($u,$p):$q->references($u,true);
    });}
    public function templates(){return $this->run(function($u,$db){
        $q=new QueryService($db);$p=$this->request->getGet();
        return isset($p['page'])||isset($p['limit'])?$q->templatePage($u,$p):$q->templates($u,false,true);
    });}
    public function template($id){return $this->run(fn($u,$db)=>(new RecordService($db))->template($u,(int)$id));}
    public function records(){return $this->run(fn($u,$db)=>(new QueryService($db))->grid($u,'records',$this->request->getGet()));}
    public function record($id){return $this->run(fn($u,$db)=>(new RecordService($db))->get($u,$id));}
    public function save(){return $this->run(fn($u,$db)=>(new RecordService($db))->saveDraft($u,$this->mutationBody()));}
    public function patch($id){return $this->run(fn($u,$db)=>(new RecordService($db))->saveDraft($u,['id'=>$id]+$this->mutationBody()));}
    public function submit($id){return $this->run(fn($u,$db)=>(new RecordService($db))->submit($u,$id,$this->mutationBody()));}
    public function amend($id){return $this->run(fn($u,$db)=>(new CorrectionService($db))->amend($u,$id,$this->body()));}
    public function reverse($id){return $this->run(fn($u,$db)=>(new CorrectionService($db))->reverse($u,$id,$this->body()));}
    public function lots(){return $this->run(fn($u,$db)=>(new QueryService($db))->grid($u,'lots',$this->request->getGet()));}
    public function search(){return $this->run(fn($u,$db)=>(new TraceService($db))->search($u,(string)$this->request->getGet('code')));}
    public function trace($id,$direction){return $this->run(fn($u,$db)=>(new TraceService($db))->page($u,$id,$direction,(int)($this->request->getGet('limit')??100),$this->request->getGet('cursor')));}
    public function quality($id){return $this->run(function($u,$db)use($id){(new FollowupService($db))->quality($u,$id,$this->body());return ['updated'=>true];});}
    public function review($id){return $this->run(function($u,$db)use($id){(new FollowupService($db))->review($u,$id,$this->body());return ['record_status'=>'submitted'];});}
    public function report(){return $this->run(function($u,$db){
        $q=new QueryService($db);$p=$this->request->getGet();
        if(isset($p['page'])||isset($p['limit']))return $q->reportPage($u,$p);
        $rows=$q->reports($u,(string)($p['from']??''),(string)($p['to']??''));
        if(count($rows)>10000)throw new Conflict('Report exceeds 10,000 rows. Supply page and limit or narrow the dates.');
        return $rows;
    });}
    public function stockOperation(){return $this->run(fn($u,$db)=>(new InventoryService($db))->operation($u,$this->body()));}
    public function stockReconcile(){return $this->run(fn($u,$db)=>(new InventoryService($db))->reconcile($u));}
    public function dispatch(){return $this->run(fn($u,$db)=>(new DistributionService($db))->dispatch($u,$this->body()));}
    public function recall(){return $this->run(fn($u,$db)=>(new DistributionService($db))->recall($u,$this->body()));}
    public function recallDetails($id){return $this->run(fn($u,$db)=>(new DistributionService($db))->details($u,$id,(int)($this->request->getGet('shipment_page')??1)));}
    public function push(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->push($u,$this->body()));}
    public function pull(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->pull($u,$this->request->getGet()));}
    public function registerDevice(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->register($u,$this->body()));}
    public function devices(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->devices($u));}
    public function revokeDevice($id){return $this->run(function($u,$db)use($id){(new \App\Modules\Synchronization\SyncService($db))->revoke($u,$id);return ['revoked'=>true];});}
    public function conflicts(){return $this->run(fn($u,$db)=>(new \App\Modules\Synchronization\SyncService($db))->conflicts($u));}
    public function resolveConflict($id){return $this->run(function($u,$db)use($id){(new \App\Modules\Synchronization\SyncService($db))->resolve($u,(int)$id,$this->body());return ['resolved'=>true];});}
    public function lookup($kind){return $this->run(fn($u,$db)=>(new QueryService($db))->lookup($u,$kind,$this->request->getGet()));}
    public function lot($id){return $this->run(function($u,$db)use($id){
        Access::require($u,'ppm.read');$lot=(new InventoryService($db))->lot(Values::uuid($id));
        $lot['locations']=$db->table('location_balances b')->select('b.location_id,s.name,b.quantity')->join('storage_locations s','s.id=b.location_id')->where('b.lot_id',$id)->get()->getResultArray();
        return $lot;
    });}
    public function pendingReviews(){return $this->run(fn($u,$db)=>(new QueryService($db))->reviews($u,$this->request->getGet()));}
    public function reviewApprove($id){return $this->run(function($u,$db)use($id){(new FollowupService($db))->review($u,$id,['action'=>'approved']+$this->body());return ['record_status'=>'submitted'];});}
    public function reviewReject($id){return $this->run(function($u,$db)use($id){(new FollowupService($db))->review($u,$id,['action'=>'correction_requested']+$this->body());return ['record_status'=>'submitted'];});}
    public function recallAction($id){return $this->run(fn($u,$db)=>(new DistributionService($db))->followup($u,$id,$this->body()));}
}
