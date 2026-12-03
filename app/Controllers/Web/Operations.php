<?php
namespace App\Controllers\Web;

use App\Controllers\BaseController;
use App\Modules\Core\{Access,Values,Transaction,Forbidden,Conflict};
use App\Modules\Inventory\InventoryService;
use App\Modules\Distribution\DistributionService;
use App\Modules\Reporting\QueryService;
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
            if($post)return redirect()->back()->withInput()->with('error',$e->getMessage());
            return $this->response->setStatusCode($e instanceof Forbidden?403:($e instanceof Conflict?409:422))->setBody(view('ppm/error',['message'=>$e->getMessage()]));
        }catch(Throwable $e){
            log_message('error','Operations failure: {error}',['error'=>$e->getMessage()]);
            return $this->response->setStatusCode(500)->setBody(view('ppm/error',['message'=>'Unexpected server error.']));
        }
    }
    private function page($u,string $page,array $data=[]){return view('ppm/layout',$data+['page'=>$page,'user'=>$u]);}
    private function lots($db):array
    {
        return $db->table('location_balances b')->select('l.id,l.code,l.quality_status,m.name AS material,m.unit,b.quantity,s.id AS location_id,s.name AS location')
            ->join('material_lots l','l.id=b.lot_id')->join('materials m','m.id=l.material_id')->join('storage_locations s','s.id=b.location_id')
            ->where('l.plant_id',1)->where('b.quantity >',0)->orderBy('l.code')->limit(1000)->get()->getResultArray();
    }
    public function stock(){return $this->run(function($u,$db){
        Access::require($u,'ppm.inventory');
        $reservations=$db->table('stock_reservations r')->select('r.*,l.code,s.name AS location')->join('material_lots l','l.id=r.lot_id')->join('storage_locations s','s.id=r.location_id')->where('r.status','active')->orderBy('r.created_at','DESC')->limit(1000)->get()->getResultArray();
        $ledger=$db->table('stock_ledger x')->select('x.*,l.code,s.name AS location,m.unit')->join('material_lots l','l.id=x.lot_id')->join('materials m','m.id=l.material_id')->join('storage_locations s','s.id=x.location_id')->orderBy('x.id','DESC')->limit(200)->get()->getResultArray();
        return $this->page($u,'stock',['lots'=>$this->lots($db),'locations'=>$db->table('storage_locations')->orderBy('name')->get()->getResultArray(),'reservations'=>$reservations,'ledger'=>$ledger]);
    });}
    public function stockPost(){return $this->run(function($u,$db){(new InventoryService($db))->operation($u,$this->request->getPost());return redirect()->to(site_url('stock'))->with('success','Stock operation posted.');},true);}
    public function location(){return $this->run(function($u,$db){(new InventoryService($db))->createLocation($u,$this->request->getPost());return redirect()->to(site_url('stock'))->with('success','Storage location added.');},true);}
    public function reconcile(){return $this->run(fn($u,$db)=>$this->response->setJSON((new InventoryService($db))->reconcile($u)));}
    public function distribution(){return $this->run(function($u,$db){
        if(!$u->can('ppm.dispatch')&&!$u->can('ppm.recall'))throw new Forbidden('Distribution access denied.');
        $shipments=$db->table('shipments s')->select('s.id,s.reference,s.shipped_on,c.name AS customer')->join('customers c','c.id=s.customer_id')->orderBy('s.created_at','DESC')->limit(1000)->get()->getResultArray();
        $cases=$u->can('ppm.recall')?$db->table('recall_cases r')->select('r.*,l.code')->join('material_lots l','l.id=r.root_lot_id')->orderBy('r.created_at','DESC')->limit(1000)->get()->getResultArray():[];
        return $this->page($u,'distribution',['shipments'=>$shipments,'cases'=>$cases,'customers'=>$db->table('customers')->orderBy('name')->get()->getResultArray(),'lots'=>$this->lots($db),'locations'=>$db->table('storage_locations')->orderBy('name')->get()->getResultArray()]);
    });}
    public function dispatch(){return $this->run(function($u,$db){
        $data=$this->request->getPost();
        $data['items']=isset($data['items'])&&is_array($data['items'])?array_values($data['items']):[['lot_id'=>$data['lot_id']??'','location_id'=>$data['location_id']??0,'quantity'=>$data['quantity']??'']];
        (new DistributionService($db))->dispatch($u,$data);
        return redirect()->to(site_url('distribution'))->with('success','Shipment posted.');
    },true);}
    public function recall(){return $this->run(function($u,$db){
        $r=(new DistributionService($db))->recall($u,$this->request->getPost());
        return redirect()->to(site_url('distribution/recall/'.$r['id']))->with('success','Recall investigation snapshot created. Review affected stock and customers.');
    },true);}
    public function recallDetails($id){return $this->run(fn($u,$db)=>$this->page($u,'recall',(new DistributionService($db))->details($u,$id,(int)($this->request->getGet('shipment_page')??1))));}
    public function recallAction($id){return $this->run(function($u,$db)use($id){
        (new DistributionService($db))->followup($u,$id,$this->request->getPost());
        return redirect()->to(site_url('distribution/recall/'.$id))->with('success','Recall action recorded.');
    },true);}
    public function reviews(){return $this->run(function($u,$db){Access::require($u,'ppm.review');return $this->page($u,'reviews');});}
    public function reviewsGrid(){return $this->run(fn($u,$db)=>$this->response->setJSON((new QueryService($db))->reviews($u,$this->request->getGet())));}
    public function synchronization(){return $this->run(function($u,$db){
        $service=new \App\Modules\Synchronization\SyncService($db);
        return $this->page($u,'synchronization',['devices'=>$service->devices($u),'conflicts'=>$service->conflicts($u)]);
    });}
    public function revokeDevice($id){return $this->run(function($u,$db)use($id){
        (new \App\Modules\Synchronization\SyncService($db))->revoke($u,$id);
        return redirect()->to(site_url('synchronization'))->with('success','Device synchronization access revoked.');
    },true);}
    public function resolveConflict($id){return $this->run(function($u,$db)use($id){
        (new \App\Modules\Synchronization\SyncService($db))->resolve($u,(int)$id,$this->request->getPost());
        return redirect()->to(site_url('synchronization'))->with('success','Conflict resolution recorded.');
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
