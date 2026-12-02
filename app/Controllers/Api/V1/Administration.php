<?php
namespace App\Controllers\Api\V1;

use App\Controllers\BaseController;
use App\Modules\Core\{Conflict,Forbidden};
use App\Modules\Administration\AdministrationService;
use DomainException;

final class Administration extends BaseController
{
    private function run(callable $work)
    {
        $this->response->setHeader('Cache-Control','no-store');
        try {
            $u=auth('tokens')->user();if(!$u)throw new Forbidden('Authentication required.');
            return $this->response->setJSON(['success'=>true,'data'=>$work($u,new AdministrationService(db_connect())),'errors'=>[]]);
        } catch (Forbidden|Conflict|DomainException|\JsonException $e) {
            return $this->response->setStatusCode($e instanceof Forbidden?403:($e instanceof Conflict?409:422))->setJSON(['success'=>false,'message'=>$e->getMessage(),'errors'=>[]]);
        } catch (\Throwable $e) {
            log_message('error','Administration API request failed: {kind}',['kind'=>get_class($e)]);
            return $this->response->setStatusCode(500)->setJSON(['success'=>false,'message'=>'Unexpected server error.','errors'=>[]]);
        }
    }
    private function body():array{$data=$this->request->getJSON(true);if(!is_array($data)||array_is_list($data))throw new DomainException('JSON object required.');return $data;}
    public function index(){return $this->run(fn($u,$s)=>$s->userGrid($u,$this->request->getGet()));}
    public function createUser(){return $this->run(fn($u,$s)=>$s->createUser($u,$this->body()));}
    public function updateUser($id){return $this->run(fn($u,$s)=>$s->updateUser($u,(int)$id,$this->body()));}
    public function updateMaster($type,$id){return $this->run(fn($u,$s)=>$s->updateMaster($u,$type,(int)$id,$this->body()));}
}
