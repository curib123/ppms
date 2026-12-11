<?php
namespace App\Controllers\Web;

use App\Controllers\BaseController;
use App\Modules\Core\{Access,Forbidden,Conflict};
use App\Modules\Production\ReviewWorkflowService;
use App\Modules\Reporting\QueryService;
use App\Modules\Synchronization\SyncService;
use DomainException;
use Throwable;

final class Operations extends BaseController
{
    private function run(callable $work,bool $post=false)
    {
        helper(['url','form']);$this->response->setHeader('Cache-Control','no-store');
        try{
            $u=auth('session')->user();if(!$u)throw new Forbidden('Authentication required.');
            Access::require($u,'ppm.read');return $work($u,db_connect());
        }catch(Forbidden|Conflict|DomainException|\JsonException $e){
            if($post && !($e instanceof Forbidden))return redirect()->back()->withInput()->with('error',$e->getMessage());
            return $this->response->setStatusCode($e instanceof Forbidden?403:($e instanceof Conflict?409:422))->setBody(view('ppm/error',['message'=>$e->getMessage()]));
        }catch(Throwable $e){
            log_message('error','Operations failure: {error}',['error'=>$e->getMessage()]);
            return $this->response->setStatusCode(500)->setBody(view('ppm/error',['message'=>'Unexpected server error.']));
        }
    }
    private function page($u,string $page,array $data=[]){return view('ppm/layout',$data+['page'=>$page,'user'=>$u]);}
    public function reviews(){return $this->run(function($u,$db){Access::require($u,'ppm.review');return $this->page($u,'reviews');});}
    public function reviewsGrid(){return $this->run(fn($u,$db)=>$this->response->setJSON((new QueryService($db))->reviews($u,$this->request->getGet())));}

    public function reviewWorkflow()
    {
        return $this->run(function ($user, $db) {
            $form = (int) $this->request->getGet('form');
            $editor = (new ReviewWorkflowService($db))->editor($user, $form);
            return $this->page($user, 'review-workflow', $editor);
        });
    }

    public function saveReviewWorkflow($id)
    {
        return $this->run(function ($user, $db) use ($id) {
            (new ReviewWorkflowService($db))->save($user, (int) $id, $this->request->getPost('workflow_id'), $this->request->getPost('steps') ?? []);
            return redirect()->to(site_url('reviews/workflow') . '?form=' . (int) $id)->with('success', 'Document review workflow saved.');
        }, true);
    }
    public function synchronization()
    {
        return $this->run(function ($user, $db) {
            $showConflicts = $this->request->getGet('tab') === 'conflicts';
            $service = new SyncService($db);
            $data = $showConflicts ? ['conflicts' => $service->conflicts($user)] : ['devices' => $service->devices($user)];
            return $this->page($user, 'synchronization', $data + ['showConflicts' => $showConflicts]);
        });
    }
    public function revokeDevice($id){return $this->run(function($u,$db)use($id){
        (new SyncService($db))->revoke($u,$id);
        return redirect()->to(site_url('synchronization'))->with('success','Device synchronization access revoked.');
    },true);}
    public function resolveConflict($id){return $this->run(function($u,$db)use($id){
        (new SyncService($db))->resolve($u,(int)$id,$this->request->getPost());
        return redirect()->to(site_url('synchronization') . '?tab=conflicts')->with('success','Conflict resolution recorded.');
    },true);}
    public function audit(){return $this->run(function($u,$db){
        Access::require($u,'ppm.audit');
        return $this->page($u,'audit');
    });}
    public function auditGrid(){return $this->run(function($u,$db){
        Access::require($u,'ppm.audit');$p=$this->request->getGet();
        $q=$db->table('audit_logs')->select('id,user_id,action,target,payload,created_at');
        $total=(clone $q)->countAllResults();$search=$p['search']['value']??'';
        if(is_string($search)&&$search!=='')$q->groupStart()->like('action',mb_substr($search,0,100))->orLike('target',mb_substr($search,0,100))->groupEnd();
        $filtered=(clone $q)->countAllResults();
        $data=$q->orderBy('id','DESC')->limit(min(100,max(1,(int)($p['length']??25))),max(0,(int)($p['start']??0)))->get()->getResultArray();
        return $this->response->setJSON(['draw'=>max(0,(int)($p['draw']??0)),'recordsTotal'=>$total,'recordsFiltered'=>$filtered,'data'=>$data]);
    });}
}
