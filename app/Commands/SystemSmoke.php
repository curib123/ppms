<?php
namespace App\Commands;

use App\Modules\Core\{Forbidden,Values};
use App\Modules\Quality\QualityService;
use App\Modules\Reporting\QueryService;
use App\Modules\Synchronization\SyncService;
use CodeIgniter\CLI\{BaseCommand,CLI};

final class SystemSmoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:system-smoke';
    protected $description='Verify synchronization, review queues, dashboard queries, lot lookups and the quality hold state they report.';

    private function check(bool $ok,string $message):void{if(!$ok)throw new \RuntimeException($message);}
    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){CLI::error('Disposable test database required.');return EXIT_ERROR;}
        $actor=new class{public int $id=1;public string $username='system-test';public function can(string $p):bool{return true;}public function inGroup(string ...$g):bool{return true;}public function isActivated():bool{return true;}public function isBanned():bool{return false;}};
        try{
            $queries=new QueryService($db);$analytics=$queries->analytics($actor);
            $this->check(count($analytics['days'])===14&&isset($analytics['quality'],$analytics['departments']),'Dashboard analytics invalid.');
            foreach($analytics['quality'] as $row)$this->check(in_array($row['status'],['not_inspected','pending','passed','failed'],true),'The dashboard reported a lot state that is not an inspection result.');
            $summary=$queries->dashboard($actor);
            $this->check(isset($summary['submitted'],$summary['drafts'],$summary['lots'],$summary['on_hold'])&&!isset($summary['quality_pending']),'Dashboard summary invalid.');
            $this->check(isset($queries->reviews($actor,[])['recordsFiltered']),'Review queue failed.');
            $this->check(isset($queries->lookup($actor,'lots',['q'=>'smoke','usable'=>1])['options'])&&isset($queries->lookup($actor,'records',[])['options']),'Lot or record lookup failed.');

            // Availability is what production honours: a lot nobody inspected is usable, a held lot is not.
            $quality=new QualityService($db);
            $candidate=$db->query("SELECT l.id,l.code FROM material_lots l WHERE l.plant_id=1 AND l.retired_at IS NULL AND l.quality_status IN ('pending','released') AND (l.expires_on IS NULL OR l.expires_on>=?) AND NOT EXISTS (SELECT 1 FROM corrective_actions a WHERE a.lot_id=l.id) AND NOT EXISTS (SELECT 1 FROM quality_inspections i WHERE i.lot_id=l.id) AND EXISTS (SELECT 1 FROM inventory_balances b WHERE b.lot_id=l.id AND b.quantity>0) ORDER BY l.created_at DESC LIMIT 1",[QualityService::today()])->getRowArray();
            if(!$candidate)throw new \RuntimeException('Run production smoke first.');
            $listed=fn(array $params)=>in_array($candidate['id'],array_column($queries->lookup($actor,'lots',$params+['q'=>$candidate['code']])['options'],'value'),true);
            $this->check($listed(['usable'=>1]),'An uninspected lot was not offered as usable.');
            $quality->setStatus($actor,$candidate['id'],['status'=>'held','reason'=>'System smoke hold.']);
            $this->check(!$listed(['usable'=>1])&&$listed([]),'A held lot stayed in the usable lookup.');
            $lot=$queries->lot($actor,$candidate['id']);
            $this->check($lot['availability']==='held'&&$lot['inspection_status']==='not_inspected','A held, uninspected lot was reported wrongly.');
            $heldRows=$queries->grid($actor,'lots',['availability'=>'held','search'=>['value'=>$candidate['code']]]);
            $this->check($heldRows['recordsFiltered']===1,'The lot grid availability filter failed.');
            $quality->setStatus($actor,$candidate['id'],['status'=>'released','reason'=>'System smoke release.']);
            $this->check($listed(['usable'=>1]),'A released lot was not usable again.');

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
            CLI::write('Dashboard, honest inspection reporting, usable-lot lookups, availability filters, reviews, cursor/device isolation and conflict resolution passed.','green');return EXIT_SUCCESS;
        }catch(\Throwable $error){CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;}
    }
}
