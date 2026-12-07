<?php
namespace App\Controllers\Web;

use App\Controllers\BaseController;
use App\Modules\Core\{Access,Conflict,Forbidden};
use App\Modules\Quality\QualityService;
use DomainException;

final class Quality extends BaseController
{
    private function guard(callable $work,string $mode)
    {
        helper(['url','form']); $this->response->setHeader('Cache-Control','no-store');
        try {
            $user=auth('session')->user();
            if (!$user) throw new Forbidden('Authentication required.');
            Access::require($user,'ppm.read');
            return $work($user,new QualityService(db_connect()));
        } catch (Forbidden|Conflict|DomainException|\JsonException $e) {
            $status=$e instanceof Forbidden?403:($e instanceof Conflict?409:422);
            if ($mode==='json') return $this->response->setStatusCode($status)->setJSON(['message'=>$e->getMessage()]);
            if ($mode==='post') return redirect()->back()->withInput()->with('error',$e->getMessage());
            return $this->response->setStatusCode($status)->setBody(view('ppm/error',['message'=>$e->getMessage()]));
        } catch (\Throwable $e) {
            log_message('error','Quality request failed: {error}',['error'=>$e->getMessage()]);
            if ($mode==='json') return $this->response->setStatusCode(500)->setJSON(['message'=>'Unexpected server error.']);
            return $this->response->setStatusCode(500)->setBody(view('ppm/error',['message'=>'Unexpected server error.']));
        }
    }
    private function page(callable $work){return $this->guard($work,'page');}
    private function json(callable $work){return $this->guard(fn($user,$service)=>$this->response->setJSON($work($user,$service)),'json');}
    private function post(callable $work){return $this->guard($work,'post');}
    private function back(string $tab,string $message)
    {
        return redirect()->to(site_url('quality').'?tab='.$tab)->with('success',$message);
    }

    public function index()
    {
        return $this->page(function($user,$service){
            $data=$service->overview($user);
            $tabs=[];
            if ($data['canQa'] || $data['canSpecify']) $tabs[]='specifications';
            if ($data['canQa']) $tabs[]='inspections';
            if ($data['canCorrective'] || $data['canQa']) $tabs[]='actions';
            $tab=(string)$this->request->getGet('tab');
            // A deep link names what it opens: a lot opens inspections, an action opens corrective actions.
            if ($tab==='' && $this->request->getGet('lot') && in_array('inspections',$tabs,true)) $tab='inspections';
            if ($tab==='' && ($this->request->getGet('action') || $this->request->getGet('new_action'))) $tab='actions';
            if (!in_array($tab,$tabs,true)) $tab=$tabs[0]??'actions';
            return view('ppm/layout',$data+['page'=>'quality','user'=>$user,'tabs'=>$tabs,'tab'=>$tab,'open'=>[
                'lot'=>(string)$this->request->getGet('lot'),'action'=>(string)$this->request->getGet('action'),'new_action'=>(bool)$this->request->getGet('new_action'),
                'record'=>(string)$this->request->getGet('record'),'inspection'=>(string)$this->request->getGet('inspection'),
            ]]);
        });
    }

    public function specificationsGrid(){return $this->json(fn($u,$s)=>$s->specificationGrid($u,$this->request->getGet()));}
    public function specification($id){return $this->json(fn($u,$s)=>$s->specification($u,(int)$id));}
    public function inspectionsGrid(){return $this->json(fn($u,$s)=>$s->inspectionGrid($u,$this->request->getGet()));}
    public function lot($id){return $this->json(fn($u,$s)=>$s->lotDetail($u,$id));}
    public function actionsGrid(){return $this->json(fn($u,$s)=>$s->actionGrid($u,$this->request->getGet()));}
    public function action($id){return $this->json(fn($u,$s)=>$s->actionDetail($u,$id));}

    public function specifications()
    {
        return $this->post(function($user,$service){
            $data=$this->request->getPost();
            if (!is_array($data['criteria']??null)) throw new DomainException('Add at least one quality check.');
            $data['criteria']=array_values($data['criteria']??[]);
            foreach ($data['criteria'] as &$criterion) {
                if (!is_array($criterion)) throw new DomainException('Invalid quality check.');
                if (($criterion['type']??'')==='select' && is_string($criterion['options']??null)) $criterion['options']=array_values(array_filter(array_map('trim',preg_split('/\r?\n/',$criterion['options']))));
            } unset($criterion);
            $service->publish($user,$data);
            return $this->back('specifications','Quality specification published. Earlier revisions and inspection results are preserved.');
        });
    }

    public function inspect()
    {
        return $this->post(function($user,$service){
            $result=$service->inspect($user,$this->request->getPost());
            $message=match($result['result']){
                'passed'=>'Inspection recorded as passed.'.($result['disposition']==='held'||$result['disposition']==='rejected'?' The lot remains '.($result['disposition']==='held'?'on hold':'rejected').' until QA releases it.':''),
                'failed'=>'Inspection recorded as failed. The lot is '.($result['disposition']==='rejected'?'rejected.':'on hold.'),
                default=>'Inspection recorded as pending. It does not block use of the lot.',
            };
            return $this->back('inspections',$message);
        });
    }

    public function lotStatus($id)
    {
        return $this->post(function($user,$service)use($id){
            $result=$service->setStatus($user,$id,$this->request->getPost());
            $message=match($result['status']){'held'=>'Lot placed on hold. Production cannot use it until QA releases it.','rejected'=>'Lot rejected. Production cannot use it.',default=>'Lot released from hold.'};
            if ($result['cascaded']) $message.=' '.$result['cascaded'].' downstream lot(s) were also placed on hold.';
            return $this->back('inspections',$message);
        });
    }

    public function createAction()
    {
        return $this->post(function($user,$service){
            $service->createAction($user,$this->request->getPost());
            return $this->back('actions','Corrective action opened and assigned.');
        });
    }

    public function updateAction($id)
    {
        return $this->post(function($user,$service)use($id){
            $service->updateAction($user,$id,$this->request->getPost());
            return redirect()->to(site_url('quality').'?tab=actions&action='.rawurlencode($id))->with('success','Corrective action updated.');
        });
    }
}
