<?php
namespace App\Controllers\Web;

use App\Controllers\BaseController;
use App\Modules\Core\{Access,Conflict,Forbidden};
use App\Modules\Quality\QualityService;
use DomainException;

final class Quality extends BaseController
{
    private function run(callable $work,bool $post=false)
    {
        helper(['url','form']); $this->response->setHeader('Cache-Control','no-store');
        try {
            $user=auth('session')->user();
            if (!$user) throw new Forbidden('Authentication required.');
            Access::require($user,'ppm.read');
            return $work($user,new QualityService(db_connect()));
        } catch (Forbidden|Conflict|DomainException|\JsonException $e) {
            if ($post) return redirect()->back()->withInput()->with('error',$e->getMessage());
            return $this->response->setStatusCode($e instanceof Forbidden?403:($e instanceof Conflict?409:422))->setBody(view('ppm/error',['message'=>$e->getMessage()]));
        } catch (\Throwable $e) {
            log_message('error','Quality request failed: {error}',['error'=>$e->getMessage()]);
            return $this->response->setStatusCode(500)->setBody(view('ppm/error',['message'=>'Unexpected server error.']));
        }
    }

    public function index()
    {
        return $this->run(fn($user,$service)=>view('ppm/layout',$service->overview($user,$this->request->getGet('lot')?:null)+['page'=>'quality','user'=>$user]));
    }

    public function specifications()
    {
        return $this->run(function($user,$service){
            $data=$this->request->getPost();
            if (!is_array($data['criteria']??null)) throw new DomainException('Add at least one quality check.');
            $data['criteria']=array_values($data['criteria']??[]);
            foreach ($data['criteria'] as &$criterion) {
                if (!is_array($criterion)) throw new DomainException('Invalid quality check.');
                if (($criterion['type']??'')==='select' && is_string($criterion['options']??null)) $criterion['options']=array_values(array_filter(array_map('trim',preg_split('/\r?\n/',$criterion['options']))));
            } unset($criterion);
            $service->publish($user,$data);
            return redirect()->to(site_url('quality'))->with('success','Quality specification published. Earlier revisions and inspection results are preserved.');
        },true);
    }

    public function inspect()
    {
        return $this->run(function($user,$service){
            $data=$this->request->getPost();$result=$service->inspect($user,$data);
            return redirect()->to(site_url('quality').'?lot='.rawurlencode($data['lot_id']))->with('success',$result['passed']?'Inspection saved. Lot disposition: '.$result['disposition'].'.':'Inspection saved. A check failed and the lot is held.');
        },true);
    }

    public function createAction()
    {
        return $this->run(function($user,$service){
            $data=$this->request->getPost();$service->createAction($user,$data);
            return redirect()->to(site_url('quality').'?lot='.rawurlencode($data['lot_id']))->with('success','Corrective action opened and the lot placed on hold.');
        },true);
    }

    public function updateAction($id)
    {
        return $this->run(function($user,$service)use($id){
            $service->updateAction($user,$id,$this->request->getPost());
            return redirect()->back()->with('success','Corrective action updated. Lot release remains a separate QA decision.');
        },true);
    }
}
