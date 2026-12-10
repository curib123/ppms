<?php
namespace App\Commands;

use App\Modules\Core\{Forbidden,Values};
use App\Modules\Inventory\LotState;
use App\Modules\Reporting\QueryService;
use App\Modules\Synchronization\SyncService;
use CodeIgniter\CLI\{BaseCommand,CLI};

final class SystemSmoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:system-smoke';
    protected $description='Verify synchronization, review queues, dashboard queries, lot lookups and the hold state they report.';

    private function check(bool $ok,string $message):void{if(!$ok)throw new \RuntimeException($message);}
    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){CLI::error('Disposable test database required.');return EXIT_ERROR;}
        $actor=new class{public int $id=1;public string $username='system-test';public function can(string $p):bool{return true;}public function inGroup(string ...$g):bool{return true;}public function isActivated():bool{return true;}public function isBanned():bool{return false;}};
        try{
            $queries=new QueryService($db);$analytics=$queries->analytics($actor);
            $this->check(count($analytics['days'])===14&&isset($analytics['departments'],$analytics['recent']),'Dashboard analytics invalid.');
            $summary=$queries->dashboard($actor);
            $this->check(isset($summary['submitted'],$summary['drafts'],$summary['lots']),'Dashboard summary invalid.');
            $this->check(isset($queries->reviews($actor,[])['recordsFiltered']),'Review queue failed.');
            $this->check(isset($queries->lookup($actor,'lots',['q'=>'smoke','usable'=>1])['options'])&&isset($queries->lookup($actor,'records',[])['options']),'Lot or record lookup failed.');

            // Availability is what production honours: a held lot is not offered for use.
            $candidate=$db->query("SELECT l.id,l.code FROM material_lots l WHERE l.plant_id=1 AND l.retired_at IS NULL AND l.quality_status IN ('pending','released') AND (l.expires_on IS NULL OR l.expires_on>=?) AND EXISTS (SELECT 1 FROM inventory_balances b WHERE b.lot_id=l.id AND b.quantity>0) ORDER BY l.created_at DESC LIMIT 1",[LotState::today()])->getRowArray();
            if(!$candidate)throw new \RuntimeException('Run production smoke first.');
            $listed=fn(array $params)=>in_array($candidate['id'],array_column($queries->lookup($actor,'lots',$params+['q'=>$candidate['code']])['options'],'value'),true);
            $this->check($listed(['usable'=>1]),'An available lot was not offered as usable.');
            $db->table('material_lots')->where('id',$candidate['id'])->update(['quality_status'=>'held']);
            $this->check(!$listed(['usable'=>1])&&$listed([]),'A held lot stayed in the usable lookup.');
            $lot=$queries->lot($actor,$candidate['id']);
            $this->check($lot['availability']==='held','A held lot was reported wrongly.');
            $heldRows=$queries->grid($actor,'lots',['availability'=>'held','search'=>['value'=>$candidate['code']]]);
            $this->check($heldRows['recordsFiltered']===1,'The lot grid availability filter failed.');
            $db->table('material_lots')->where('id',$candidate['id'])->update(['quality_status'=>'released']);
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
            CLI::write('Dashboard, usable-lot lookups, availability filters, reviews, cursor/device isolation and conflict resolution passed.','green');return EXIT_SUCCESS;
        }catch(\Throwable $error){CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;}
    }


    // private function help() : void 
    // {
    //     CLI::write('Verifies that the system can synchronize ,review queues,dashboard queries,Lot Lookups and the hold state they report '}{
            
    //     Cli ::wite (this->descreiption` )
    // }
}
