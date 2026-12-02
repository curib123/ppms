<?php
namespace App\Controllers\Api\V1;

use App\Controllers\BaseController;
use App\Modules\Core\{Conflict,Forbidden};
use App\Modules\Quality\QualityService;
use DomainException;

final class Quality extends BaseController
{
    private function run(callable $work)
    {
        $this->response->setHeader('Cache-Control','no-store');
        try {
            $u=auth('tokens')->user();if(!$u)throw new Forbidden('Authentication required.');
            return $this->response->setJSON(['success'=>true,'data'=>$work($u,new QualityService(db_connect())),'errors'=>[]]);
        } catch (Forbidden|Conflict|DomainException|\JsonException $e) {
            return $this->response->setStatusCode($e instanceof Forbidden?403:($e instanceof Conflict?409:422))->setJSON(['success'=>false,'message'=>$e->getMessage(),'errors'=>[]]);
        } catch (\Throwable $e) {
            log_message('error','Quality API request failed: {kind}',['kind'=>get_class($e)]);
            return $this->response->setStatusCode(500)->setJSON(['success'=>false,'message'=>'Unexpected server error.','errors'=>[]]);
        }
    }
    private function body():array{$data=$this->request->getJSON(true);if(!is_array($data)||array_is_list($data))throw new DomainException('JSON object required.');return $data;}
    public function index(){return $this->run(fn($u,$s)=>$s->overview($u,$this->request->getGet('lot')?:null));}
    public function specifications(){return $this->run(fn($u,$s)=>$s->publish($u,$this->body()));}
    public function inspect(){return $this->run(fn($u,$s)=>$s->inspect($u,$this->body()));}
    public function createAction(){return $this->run(fn($u,$s)=>$s->createAction($u,$this->body()));}
    public function updateAction($id){return $this->run(fn($u,$s)=>$s->updateAction($u,$id,$this->body()));}
}
