<?php
namespace App\Controllers\Web;
use App\Controllers\BaseController;
use App\Modules\Core\{Access,Values,Conflict,Forbidden};
use App\Modules\Reporting\{SummaryReportService,NativeExport,QueryService};
use Config\AuthGroups;
use DomainException;
use Throwable;

final class Reporting extends BaseController
{
    private function run(callable $work,bool $post=false)
    {
        helper(['url','form']);$this->response->setHeader('Cache-Control','no-store');
        try{$u=auth('session')->user();if(!$u)throw new Forbidden('Login required.');Access::require($u,'ppm.read');Access::require($u, AuthGroups::REPORTS);return $work($u,db_connect());}
        catch(Forbidden|Conflict|DomainException|\JsonException $e){if($post && !($e instanceof Forbidden))return redirect()->back()->withInput()->with('error',$e->getMessage());return $this->response->setStatusCode($e instanceof Forbidden?403:422)->setBody(view('ppm/error',['message'=>$e->getMessage()]));}
        catch(Throwable $e){log_message('error','Report failure: {error}',['error'=>$e->getMessage()]);return $this->response->setStatusCode(500)->setBody(view('ppm/error',['message'=>'Report could not be generated.']));}
    }
    private function params():array{return [(string)($this->request->getGet('key')??'egg'),(string)($this->request->getGet('month')??(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m'))];}
    public function monthly(){return $this->run(function($u,$db){
        [$key,$month]=$this->params();$s=new SummaryReportService($db);$report=$s->monthly($u,$key,$month);
        return view('ppm/layout',['page'=>'monthly','user'=>$u,'report'=>$report,'catalog'=>SummaryReportService::CATALOG,'templates'=>$u->can('ppm.configure')?(new QueryService($db))->templates($u,true):[]]);
    });}
    public function publish(){return $this->run(function($u,$db){
        $key=(string)$this->request->getPost('key');$mapping=Values::decode((string)$this->request->getPost('mapping_json'));
        (new SummaryReportService($db))->publish($u,$key,$mapping);
        return redirect()->to(site_url('reports/monthly').'?'.http_build_query(['key'=>$key,'month'=>$this->request->getPost('month')]))->with('success','Controlled report mapping published.');
    },true);}
    private function download(string $format,string $name,string $title,array $metadata,array $headings,array $rows){
        $bytes=NativeExport::bytes($format,$title,$metadata,$headings,$rows);
        return $this->response->download($name.'.'.$format,$bytes)->setContentType($format==='pdf'?'application/pdf':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }
    public function native(){return $this->run(function($u,$db){
        $format=(string)$this->request->getGet('format');$from=(string)$this->request->getGet('from');$to=(string)$this->request->getGet('to');
        $records=(new QueryService($db))->reports($u,$from,$to);
        if(count($records)>10000)throw new Conflict('Narrow the date range.');
        $rows=array_map(static fn($r)=>[$r['document_number'],$r['title'],$r['production_date'],$r['revision'],$r['status'],$r['id']],$records);
        return $this->download($format,'production-'.$from.'-'.$to,'Submitted production records',['Period'=>$from.' to '.$to,'Scope'=>'Active submitted records; optional review does not gate inclusion'],['Document','Process','Date','Revision','Status','Record ID'],$rows);
    });}
    public function monthlyExport(){return $this->run(function($u,$db){
        [$key,$month]=$this->params();$r=(new SummaryReportService($db))->monthly($u,$key,$month);
        $c=$r['catalog'];$headings=['Date'];foreach($c['metrics'] as [$label,$unit])$headings[]=$label.($unit!==''?' ('.$unit.')':'');
        $rows=array_map(static fn($line)=>array_values($line),array_merge($r['days'],[$r['totals']]));
        $metadata=['Document'=>'PR-003 · Rev '.$c['revision'].' · '.$c['series'],'Effectivity date'=>'01-Apr-2021','Area'=>$c['area'],'Month'=>$month,'Source documents'=>$c['source'],'Mapping version'=>$r['version']??'DRAFT / UNCONFIGURED','Unmapped metrics'=>implode(', ',$r['unmapped']),'Blank cells'=>'No verified mapping or no observed data; not zero'];
        return $this->download((string)$this->request->getGet('format'),'pr003-'.$key.'-'.$month,$c['title'],$metadata,$headings,$rows);
    });}
}
