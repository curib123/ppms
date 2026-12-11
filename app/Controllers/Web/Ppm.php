<?php
namespace App\Controllers\Web;

use App\Controllers\BaseController;
use App\Modules\Core\{Access,Values,Forbidden,Conflict};
use App\Modules\Forms\{ConfigurationService,PaperLayout};
use App\Modules\Production\{RecordService,FollowupService,CorrectionService,ReviewWorkflowService};
use App\Modules\Production\OfflineProductionService;
use App\Modules\Inventory\LotState;
use App\Modules\Reporting\QueryService;
use App\Modules\Traceability\TraceService;
use Config\AuthGroups;
use DomainException;
use Throwable;

final class Ppm extends BaseController
{
    private function run(callable $work,bool $json=false,bool $post=false)
    {
        helper(['url','form']);
        $this->response->setHeader('Cache-Control','no-store');
        try{
            $user=auth('session')->user();
            if(!$user)throw new Forbidden('Login required.');
            Access::require($user,'ppm.read');
            return $work($user,db_connect());
        }catch(Forbidden|Conflict|DomainException|\JsonException $e){
            $status=$e instanceof Forbidden?403:($e instanceof Conflict?409:422);
            if($json)return $this->response->setStatusCode($status)->setJSON(['message'=>$e->getMessage(),'csrf'=>$this->csrfMetadata()]);
            if($post)return redirect()->back()->withInput()->with('error',$e->getMessage());
            return $this->response->setStatusCode($status)->setBody(view('ppm/error',['message'=>$e->getMessage()]));
        }catch(Throwable $e){
            log_message('error','PPMS web failure: {message}',['message'=>$e->getMessage()]);
            if($json)return $this->response->setStatusCode(500)->setJSON(['message'=>'Unexpected server error.','csrf'=>$this->csrfMetadata()]);
            return $this->response->setStatusCode(500)->setBody(view('ppm/error',['message'=>'Unexpected server error.']));
        }
    }
    private function csrfMetadata(): array {return ['name'=>csrf_token(),'hash'=>csrf_hash()];}
    public function draftToken()
    {
        return $this->run(function($user){
            Access::require($user,'ppm.submit');
            return $this->response->setJSON(['csrf'=>$this->csrfMetadata()]);
        },true);
    }
    public function offlineAccess()
    {
        return $this->run(function ($user, $db) {
            $owner = (new OfflineProductionService($db))->profile($user);
            return $this->response->setJSON(['owner' => $owner, 'csrf' => $this->csrfMetadata()]);
        }, true);
    }
    public function offlinePack()
    {
        return $this->run(fn ($user, $db) => $this->response->setJSON((new OfflineProductionService($db))->pack($user)), true);
    }
    public function offlineReplay()
    {
        return $this->run(function ($user, $db) {
            $payload = $this->request->getPost('entry');
            if (!is_string($payload) || strlen($payload) > 3000000) {
                throw new DomainException('Invalid or oversized offline record.');
            }
            $entry = Values::decode($payload);
            $record = (new OfflineProductionService($db))->replay($user, $entry);
            return $this->response->setJSON(['record' => $record, 'csrf' => $this->csrfMetadata()]);
        }, true);
    }
    private function page(string $page,array $data=[]){return view('ppm/layout',$data+['page'=>$page,'user'=>auth('session')->user()]);}
    public function dashboard(){return $this->run(fn($u,$db)=>$this->page('dashboard',['metrics'=>(new QueryService($db))->dashboard($u),'analytics'=>(new QueryService($db))->analytics($u)]));}
    public function production()
    {
        return $this->run(function ($user, $db) {
            $queries = new QueryService($db);
            $templates = $user->can('ppm.submit') ? $queries->templates($user, false, 'ppm.submit') : [];
            return $this->page('production', ['templates' => $templates, 'references' => $queries->references($user)]);
        });
    }
    public function newRecord($id)
    {
        return $this->run(function($u,$db)use($id){
            $t=(new RecordService($db))->newDraftTemplate($u,(int)$id);
            return $this->recordPage($u,$db,$t,['id'=>Values::uuid(),'version'=>0,'status'=>'draft','production_date'=>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d'),'header'=>[],'rows'=>[[]],'summary'=>[],'user_id'=>$u->id]);
        });
    }
    public function record($id)
    {
        return $this->run(function($u,$db)use($id){
            $s=new RecordService($db);$r=$s->get($u,$id);$t=$s->template($u,(int)$r['form_version_id']);
            return $this->recordPage($u,$db,$t,$s->withDraftPreview($t['schema'],$r));
        });
    }
    private function recordPage($u,$db,$t,$r)
    {
        $refs=(new QueryService($db))->references($u);
        $lots=(new QueryService($db))->lots($u)->orderBy('l.created_at','DESC')->limit(1000)->get()->getResultArray();
        $reviews=$db->table('review_actions')->where('record_id',$r['id'])->orderBy('id')->get()->getResultArray();
        // Material movement is derived from the posted record: nothing here is typed in twice.
        $outputs=$db->table('production_events e')->select("e.row_index,l.id,l.code,m.name AS material,o.quantity,m.unit,l.quality_status,b.quantity AS remaining",false)
            ->join('production_event_outputs o','o.event_id=e.id')->join('material_lots l','l.id=o.lot_id')->join('materials m','m.id=l.material_id')->join('inventory_balances b','b.lot_id=l.id','left')->where('e.record_id',$r['id'])->orderBy('e.row_index')->get()->getResultArray();
        foreach($outputs as &$output){$output['availability']=LotState::availability($output);}
        unset($output);
        $consumed=$db->table('production_events e')->select('e.row_index,l.id,l.code,m.name AS material,i.quantity,m.unit,b.quantity AS remaining')
            ->join('production_event_inputs i','i.event_id=e.id')->join('material_lots l','l.id=i.lot_id')->join('materials m','m.id=l.material_id')->join('inventory_balances b','b.lot_id=l.id','left')->where('e.record_id',$r['id'])->orderBy('e.row_index')->get()->getResultArray();
        $amendments=$db->table('record_amendments')->where('record_id',$r['id'])->orderBy('created_at')->get()->getResultArray();
        $assigned = Access::assignedDepartment($db, $u, (int) $t['department_id']);
        $reviewService = new ReviewWorkflowService($db);
        $workflow = $reviewService->state($u, $r);
        $replacements = $workflow ? $reviewService->replacements($u, $r, $workflow, $assigned) : [];
        return $this->page('record',['template'=>$t,'record'=>$r,'references'=>$refs,'lots'=>$lots,'reviews'=>$reviews,'reviewWorkflow'=>$workflow,'reviewerReplacements'=>$replacements,'assignedDepartment'=>$assigned,'outputs'=>$outputs,'consumed'=>$consumed,'amendments'=>$amendments]);
    }
    public function save()
    {
        $ajax=$this->request->isAJAX();
        return $this->run(function($u,$db)use($ajax){
            $raw=$this->request->getPost('record_json');
            $data=is_string($raw)&&$raw!==''?Values::decode($raw):$this->request->getPost();
            $result=(new RecordService($db))->saveDraft($u,$data);
            if($ajax)return $this->response->setJSON($result+['csrf'=>$this->csrfMetadata()]);
            return redirect()->to(site_url('production/record/'.$result['id']))->with('success','Draft saved.');
        },$ajax,true);
    }
    public function submit($id)
    {
        return $this->run(function($u,$db)use($id){
            (new RecordService($db))->submit($u,$id,$this->request->getPost());
            return redirect()->to(site_url('production/record/'.$id))->with('success','Submitted. Production data is official.');
        },false,true);
    }
    public function review($id)
    {
        return $this->run(function ($user, $db) use ($id) {
            $data = $this->request->getPost();
            (new FollowupService($db))->review($user, $id, $data);
            $message = isset($data['workflow_id']) ? 'Document review recorded.' : 'Optional review recorded.';
            return redirect()->to(site_url('production/record/' . $id))->with('success', $message);
        }, false, true);
    }
    public function reassignReview($id)
    {
        return $this->run(function ($user, $db) use ($id) {
            (new ReviewWorkflowService($db))->reassign($user, $id, $this->request->getPost());
            return redirect()->to(site_url('production/record/' . $id))->with('success', 'Review step reassigned.');
        }, false, true);
    }
    public function amend($id){return $this->run(function($u,$db)use($id){
        $data=$this->request->getPost();
        $data['changes']=[['scope'=>$data['scope']??'','key'=>$data['key']??'','row_index'=>$data['row_index']??0,'value'=>$data['value']??null]];
        (new CorrectionService($db))->amend($u,$id,$data);
        return redirect()->to(site_url('production/record/'.$id))->with('success','Audited amendment recorded.');
    },false,true);}
    public function reverse($id){return $this->run(function($u,$db)use($id){
        if($this->request->getPost('confirm')!=='REVERSE')throw new DomainException('Type REVERSE to confirm this operation.');
        (new CorrectionService($db))->reverse($u,$id,$this->request->getPost());
        return redirect()->to(site_url('production/record/'.$id))->with('success','Record reversed. Original genealogy and audit history retained.');
    },false,true);}
    public function traceability()
    {
        return $this->run(function ($user) {
            Access::require($user, AuthGroups::TRACEABILITY);
            return $this->page('traceability', ['root' => (string) $this->request->getGet('root')]);
        });
    }
    public function traceSearch(){return $this->run(fn($u,$db)=>$this->response->setJSON((new TraceService($db))->search($u,(string)$this->request->getGet('code'))),true);}
    public function tracePage($id,$direction){return $this->run(fn($u,$db)=>$this->response->setJSON((new TraceService($db))->page($u,$id,$direction,(int)($this->request->getGet('limit')??100),$this->request->getGet('cursor'))),true);}
    public function grid($kind){return $this->run(fn($u,$db)=>$this->response->setJSON((new QueryService($db))->grid($u,$kind,$this->request->getGet())),true);}
    public function lookup($kind){return $this->run(fn($u,$db)=>$this->response->setJSON((new QueryService($db))->lookup($u,$kind,$this->request->getGet())),true);}
    public function configuration()
    {
        return $this->run(function($u,$db){
            Access::require($u,'ppm.configure');
            $q=new QueryService($db);
            $creating = $this->request->getGet('create') === '1' || is_string(old('schema_json', null, false));
            return $this->page('configuration', $creating
                ? ['creating'=>true, 'references'=>$q->references($u)]
                : ['templates'=>$q->templates($u,true), 'currentForms'=>$u->can(AuthGroups::MANAGE_REVIEW_WORKFLOWS)
                    ? array_column($q->templates($u, false, AuthGroups::MANAGE_REVIEW_WORKFLOWS), null, 'id') : []]);
        });
    }
    public function editTemplate($id)
    {
        return $this->run(function($u,$db)use($id){
            Access::require($u,'ppm.configure');$t=(new RecordService($db))->template($u,(int)$id);$process=null;
            if($t['process_version_id'])$process=Values::decode($db->table('process_versions')->where('id',$t['process_version_id'])->get()->getRowArray()['definition']);
            $t['schema'] = PaperLayout::worksheetSchema($t['schema'], $process);
            $duplicating=$this->request->getGet('duplicate')==='1';
            if($duplicating){$t['template_key']='';$t['title'].=' (copy)';$t['id']=null;}
            return $this->page('configuration',['templates'=>[],'references'=>(new QueryService($db))->references($u),'editing'=>$t,'process'=>$process,'duplicating'=>$duplicating]);
        });
    }
    public function master(){return $this->run(function($u,$db){(new ConfigurationService($db))->master($u,(string)$this->request->getPost('type'),$this->request->getPost());return redirect()->to(site_url('configuration'))->with('success','Master record created.');},false,true);}
    public function publish()
    {
        return $this->run(function($u,$db){
            $data=$this->request->getPost();
            $data['schema']=Values::decode((string)($data['schema_json']??'{}'));
            $raw=trim((string)($data['process_json']??''));$data['process']=$raw===''?null:Values::decode($raw);
            $draft=($data['intent']??'publish')==='draft';
            $service=new ConfigurationService($db);
            $id=$draft?$service->saveDraft($u,$data):$service->publish($u,$data);
            return redirect()->to(site_url($draft?'configuration/template/'.$id:'configuration'))->with('success',$draft?'Template draft saved. Continue editing or publish when ready.':'New immutable template revision published.');
        },false,true);
    }
    public function archiveTemplate($id){return $this->run(function($u,$db)use($id){
        (new ConfigurationService($db))->archive($u,(int)$id,$this->request->getPost('reason'));
        return redirect()->to(site_url('configuration'))->with('success','Revision archived. Existing records and their history remain available.');
    },false,true);}
    public function templateData($id){return $this->run(function($u,$db)use($id){
        Access::require($u,'ppm.configure');
        return $this->response->setJSON((new RecordService($db))->template($u,(int)$id));
    },true);}
    private function dates(): array
    {
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')));
        return [(string)($this->request->getGet('from')??$today->format('Y-m-01')),(string)($this->request->getGet('to')??$today->format('Y-m-d'))];
    }
    public function reports(){return $this->run(function($u,$db){[$from,$to]=$this->dates();return $this->page('reports',['from'=>$from,'to'=>$to,'rows'=>(new QueryService($db))->reports($u,$from,$to)]);});}
    public function export()
    {
        return $this->run(function($u,$db){
            [$from,$to]=$this->dates();$rows=(new QueryService($db))->reports($u,$from,$to);
            if(count($rows)>10000)throw new DomainException('Narrow the report date range.');
            $fp=fopen('php://temp','w+');
            fputcsv($fp,['Document','Title','Production date','Status','Record ID'],',','"','');
            foreach($rows as $r){
                $cells=[$r['document_number'],$r['title'],$r['production_date'],$r['status'],$r['id']];
                $cells=array_map(static fn($v)=>preg_match('/^[\s]*[=+\-@\t\r]/',(string)$v)?"'".$v:$v,$cells);
                fputcsv($fp,$cells,',','"','');
            }
            rewind($fp);$csv=stream_get_contents($fp);fclose($fp);
            return $this->response->download('production-'.$from.'-'.$to.'.csv',$csv)->setContentType('text/csv');
        });
    }
    public function graphAudit(){return $this->run(fn($u,$db)=>$this->response->setJSON((new TraceService($db))->audit($u)),true);}
}
