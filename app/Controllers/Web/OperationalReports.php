<?php
namespace App\Controllers\Web;

use App\Controllers\BaseController;
use App\Modules\Core\{Access,Forbidden};
use App\Modules\Reporting\{NativeExport,OperationalReportService};
use Config\AuthGroups;
use DomainException;
use Throwable;

final class OperationalReports extends BaseController
{
    private function run(callable $work)
    {
        helper(['url','form']);$this->response->setHeader('Cache-Control','no-store');
        try {
            $user=auth('session')->user();if(!$user)throw new Forbidden('Login required.');
            Access::require($user,'ppm.read');
            Access::require($user, AuthGroups::REPORTS);
            return $work($user,db_connect());
        } catch(Forbidden|DomainException $error) {
            return $this->response->setStatusCode($error instanceof Forbidden?403:422)->setBody(view('ppm/error',['message'=>$error->getMessage()]));
        } catch(Throwable $error) {
            log_message('error','Operational report failed: {error}',['error'=>$error->getMessage()]);
            return $this->response->setStatusCode(500)->setBody(view('ppm/error',['message'=>'This report could not be generated.']));
        }
    }
    private function params(string $defaultMode):array
    {
        $today=new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila'));
        return [(string)($this->request->getGet('mode')??$defaultMode),
            (string)($this->request->getGet('from')??$today->format('Y-m-01')),
            (string)($this->request->getGet('to')??$today->format('Y-m-d'))];
    }
    public function index()
    {
        return $this->run(function($user,$db){
            $service = new OperationalReportService($db);
            $modes = $service->available($user);
            [$mode,$from,$to]=$this->params(array_key_first($modes));
            return view('ppm/layout',['page'=>'operational_reports','user'=>$user,'modes'=>$modes,
                'report'=>$service->generate($user,$mode,$from,$to)]);
        });
    }
    public function export()
    {
        return $this->run(function($user,$db){
            $format=(string)$this->request->getGet('format');
            if(!in_array($format,['xlsx','pdf'],true))throw new DomainException('Choose Excel or PDF.');
            $service = new OperationalReportService($db);
            [$mode,$from,$to]=$this->params(array_key_first($service->available($user)));
            $report=$service->generate($user,$mode,$from,$to);
            $keys=array_keys($report['columns']);
            $rows=array_map(static fn($row)=>array_map(static fn($key)=>$row[$key]??null,$keys),$report['rows']);
            $metadata=$report['metadata'];foreach($report['notes'] as $index=>$note)$metadata['Report basis '.($index+1)]=$note;
            $bytes=NativeExport::bytes($format,$report['title'],$metadata,array_values($report['columns']),$rows);
            return $this->response->download('ppms-'.$mode.'-'.$from.'-'.$to.'.'.$format,$bytes)
                ->setContentType($format==='pdf'?'application/pdf':'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        });
    }
}
