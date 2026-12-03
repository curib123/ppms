<?php
namespace App\Commands;

use App\Modules\Core\{Conflict,Forbidden,Values};
use App\Modules\Distribution\DistributionService;
use App\Modules\Reporting\QueryService;
use App\Modules\Synchronization\SyncService;
use CodeIgniter\CLI\{BaseCommand,CLI};

final class SystemSmoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:system-smoke';
    protected $description='Verify synchronization, review queues, dashboard queries and recall follow-up.';

    private function check(bool $ok,string $message):void{if(!$ok)throw new \RuntimeException($message);}
    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){CLI::error('Disposable test database required.');return EXIT_ERROR;}
        $actor=new class{public int $id=1;public string $username='system-test';public function can(string $p):bool{return true;}public function inGroup(string ...$g):bool{return true;}public function isActivated():bool{return true;}public function isBanned():bool{return false;}};
        try{
            $queries=new QueryService($db);$analytics=$queries->analytics($actor);
            $this->check(count($analytics['days'])===14&&isset($analytics['quality'],$analytics['departments']),'Dashboard analytics invalid.');
            $this->check(isset($queries->reviews($actor,[])['recordsFiltered']),'Review queue failed.');
            $this->check(isset($queries->lookup($actor,'lots',['q'=>'smoke','usable'=>1])['options']),'Lot lookup failed.');
            $reportPage=$queries->reportPage($actor,['from'=>'2000-01-01','to'=>'2099-12-31','page'=>1,'limit'=>1]);
            $this->check(count($reportPage['items'])<=1&&$reportPage['has_more']===($reportPage['total']>1),'Report pagination is inconsistent.');
            $templatePage=$queries->templatePage($actor,['page'=>1,'limit'=>1]);
            $this->check(count($templatePage['items'])<=1&&$templatePage['has_more']===($templatePage['total']>1),'Template pagination is inconsistent.');
            $references=$queries->referencePage($actor,['collection'=>'materials','page'=>1,'limit'=>1]);
            $this->check(count($references['items'])<=1&&$references['has_more']===($references['total']>1),'Reference pagination is inconsistent.');
            $grid=$queries->grid($actor,'reports',['from'=>'2000-01-01','to'=>'2099-12-31','length'=>1]);
            $this->check(count($grid['data'])<=1&&$grid['recordsTotal']===$reportPage['total'],'Report grid scope differs from report API.');
            $sync=new SyncService($db);$device=Values::uuid();$sync->register($actor,['id'=>$device,'name'=>'Integration terminal']);
            $cursor=null;$count=0;$sequences=[];
            do{$page=$sync->pull($actor,['device_id'=>$device,'cursor'=>$cursor,'limit'=>25]);
                foreach($page['changes'] as $change){$key=$change['sequence'].':'.$change['resource'].':'.$change['id'];$this->check(!isset($sequences[$key]),'Duplicate sync change.');$sequences[$key]=true;}
                $cursor=$page['next_cursor'];$this->check(++$count<100,'Sync feed did not terminate.');
            }while($page['has_more']);
            $this->check(count($sequences)>0,'Sync omitted committed production changes.');
            $empty=$sync->pull($actor,['device_id'=>$device,'cursor'=>$cursor]);$this->check($empty['changes']===[],'Unchanged sync was not empty.');
            $other=clone $actor;$other->id=987654;
            try{$sync->pull($other,['device_id'=>$device,'cursor'=>$cursor]);throw new \RuntimeException('Cross-user device access accepted.');}catch(Forbidden){}
            $bad=$sync->push($actor,['device_id'=>$device,'operations'=>[['operation_id'=>Values::uuid(),'type'=>'submit','payload'=>['id'=>Values::uuid(),'version'=>1]]]]);
            $this->check($bad[0]['status']==='rejected'&&count($sync->conflicts($actor))>0,'Conflict was not retained.');
            $conflict=$sync->conflicts($actor)[0];$sync->resolve($actor,(int)$conflict['id'],['resolution'=>'Invalid test record discarded.']);
            $sync->revoke($actor,$device);
            try{$sync->pull($actor,['device_id'=>$device]);throw new \RuntimeException('Revoked device synchronized.');}catch(Forbidden){}
            $case=$db->table('recall_cases')->orderBy('created_at')->get(1)->getRowArray();
            if(!$case)throw new \RuntimeException('Run production smoke first.');
            $distribution=new DistributionService($db);
            try{$distribution->followup($actor,$case['id'],['version'=>1,'action'=>'closed','notes'=>'Premature closure']);throw new \RuntimeException('Uncontained recall closed.');}catch(Conflict){}
            $held=$distribution->followup($actor,$case['id'],['version'=>1,'action'=>'hold_stock','notes'=>'Mock containment hold.']);
            $contained=$distribution->followup($actor,$case['id'],['version'=>$held['version'],'action'=>'contained','shipments_verified'=>true,'notes'=>'Customer and warehouse quantities reconciled.']);
            $closed=$distribution->followup($actor,$case['id'],['version'=>$contained['version'],'action'=>'closed','notes'=>'Mock recall investigation completed.']);
            $this->check($closed['status']==='closed'&&count($distribution->details($actor,$case['id'])['actions'])===3,'Recall lifecycle failed.');
            CLI::write('Dashboard, filtered references, reviews, cursor/device isolation, conflict resolution and recall follow-up passed.','green');return EXIT_SUCCESS;
        }catch(\Throwable $error){CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;}
    }
}
