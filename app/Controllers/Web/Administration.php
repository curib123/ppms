<?php
namespace App\Controllers\Web;

use App\Controllers\BaseController;
use App\Modules\Core\{Access,Conflict,Forbidden};
use App\Modules\Administration\AdministrationService;
use DomainException;

final class Administration extends BaseController
{
    private function run(callable $work,bool $post=false)
    {
        helper(['url','form']);$this->response->setHeader('Cache-Control','no-store');
        try {
            $user=auth('session')->user();
            if (!$user) throw new Forbidden('Authentication required.');
            Access::require($user,'ppm.read');
            return $work($user,new AdministrationService(db_connect()));
        } catch (Forbidden|Conflict|DomainException $e) {
            // Account forms include passwords: never flash the posted input into the session.
            if ($post) return redirect()->back()->with('error',$e->getMessage());
            return $this->response->setStatusCode($e instanceof Forbidden?403:($e instanceof Conflict?409:422))->setBody(view('ppm/error',['message'=>$e->getMessage()]));
        } catch (\Throwable $e) {
            log_message('error','Administration request failed: {kind}',['kind'=>get_class($e)]);
            return $this->response->setStatusCode(500)->setBody(view('ppm/error',['message'=>'Unexpected server error.']));
        }
    }

    public function index(){return $this->run(fn($u,$s)=>view('ppm/layout',$s->overview($u,$this->request->getGet())+['page'=>'administration','user'=>$u]));}
    public function usersGrid(){return $this->run(fn($u,$s)=>$this->response->setJSON($s->userGrid($u,$this->request->getGet())));}
    public function masterGrid($type){return $this->run(fn($u,$s)=>$this->response->setJSON($s->masterGrid($u,$type,$this->request->getGet())));}
    public function createUser(){return $this->run(function($u,$s){$r=$s->createUser($u,$this->request->getPost());return redirect()->to(site_url('administration').'?user='.$r['id'])->with('success','Account created.');},true);}
    public function updateUser($id){return $this->run(function($u,$s)use($id){$s->updateUser($u,(int)$id,$this->request->getPost());return redirect()->to(site_url('administration').'?user='.(int)$id)->with('success','Account and department access updated.');},true);}
    public function updateMaster($type,$id){return $this->run(function($u,$s)use($type,$id){$s->updateMaster($u,$type,(int)$id,$this->request->getPost());return redirect()->to(site_url('administration').'?type='.rawurlencode($type).'&master='.(int)$id)->with('success','Master data updated. Historical references are preserved.');},true);}
}
