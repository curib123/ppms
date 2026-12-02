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
    public function me(){return $this->run(fn($u,$db)=>['id'=>$u->id,'username'=>$u->username,'groups'=>$u->getGroups()]);}
    public function master(){return $this->run(fn($u,$db)=>(new QueryService($db))->references($u));}
    public function templates(){return $this->run(fn($u,$db)=>(new QueryService($db))->templates($u));}
    public function template($id){return $this->run(fn($u,$db)=>(new RecordService($db))->template($u,(int)$id));}
    public function records(){return $this->run(fn($u,$db)=>(new QueryService($db))->grid($u,'records',$this->request->getGet()));}
    public function record($id){return $this->run(fn($u,$db)=>(new RecordService($db))->get($u,$id));}
    public function save(){return $this->run(fn($u,$db)=>(new RecordService($db))->saveDraft($u,$this->body()));}
    public function patch($id){return $this->run(fn($u,$db)=>(new RecordService($db))->saveDraft($u,['id'=>$id]+$this->body()));}
    public function submit($id){return $this->run(fn($u,$db)=>(new RecordService($db))->submit($u,$id,$this->body()));}
    public function amend($id){return $this->run(fn($u,$db)=>(new CorrectionService($db))->amend($u,$id,$this->body()));}
    public function reverse($id){return $this->run(fn($u,$db)=>(new CorrectionService($db))->reverse($u,$id,$this->body()));}
    public function lots(){return $this->run(fn($u,$db)=>(new QueryService($db))->grid($u,'lots',$this->request->getGet()));}
    public function search(){return $this->run(fn($u,$db)=>(new TraceService($db))->search($u,(string)$this->request->getGet('code')));}
    public function trace($id,$direction){return $this->run(fn($u,$db)=>(new TraceService($db))->page($u,$id,$direction,(int)($this->request->getGet('limit')??100),$this->request->getGet('cursor')));}
    public function quality($id){return $this->run(function($u,$db)use($id){(new FollowupService($db))->quality($u,$id,$this->body());return ['updated'=>true];});}
    public function review($id){return $this->run(function($u,$db)use($id){(new FollowupService($db))->review($u,$id,$this->body());return ['record_status'=>'submitted'];});}
    public function report(){return $this->run(fn($u,$db)=>(new QueryService($db))->reports($u,(string)$this->request->getGet('from'),(string)$this->request->getGet('to')));}
    public function stockOperation(){return $this->run(fn($u,$db)=>(new InventoryService($db))->operation($u,$this->body()));}
    public function stockReconcile(){return $this->run(fn($u,$db)=>(new InventoryService($db))->reconcile($u));}
    public function dispatch(){return $this->run(fn($u,$db)=>(new DistributionService($db))->dispatch($u,$this->body()));}
    public function recall(){return $this->run(fn($u,$db)=>(new DistributionService($db))->recall($u,$this->body()));}
    public function recallDetails($id){return $this->run(fn($u,$db)=>(new DistributionService($db))->details($u,$id));}
    public function push()
    {
        // Each operation is atomic and independently acknowledged. No mobile client is included.
        return $this->run(function($u,$db){
            $batch=$this->body()['operations']??null;
            if(!is_array($batch)||!array_is_list($batch)||count($batch)>50)throw new DomainException('Provide at most 50 operations.');
            $out=[];$service=new RecordService($db);
            foreach($batch as $op){
                try{
                    if(!is_array($op)||!is_array($op['payload']??null))throw new DomainException('Invalid operation.');
                    $operation=Values::uuid((string)($op['operation_id']??''));
                    $payload=['operation_id'=>$operation]+$op['payload'];
                    $result=match($op['type']??''){
                        'save_draft'=>$service->saveDraft($u,$payload),
                        'submit'=>$service->submit($u,(string)($payload['id']??''),$payload),
                        default=>throw new DomainException('Unsupported operation.'),
                    };
                    $out[]=['operation_id'=>$operation,'status'=>'committed','data'=>$result];
                }catch(Forbidden|Conflict|DomainException $e){
                    $out[]=['operation_id'=>$op['operation_id']??null,'status'=>'rejected','message'=>$e->getMessage()];
                    break; // preserve dependency order; retry subsequent operations after resolving
                }
            }
            return $out;
        });
    }
}
