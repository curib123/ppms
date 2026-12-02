<?php
namespace App\Commands;
use App\Modules\Core\Values;
use App\Modules\Forms\ConfigurationService;
use App\Modules\Production\RecordService;
use CodeIgniter\CLI\{BaseCommand,CLI};

final class ConcurrencySmoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:concurrency-smoke';
    protected $description='Race two real database connections against the same limited stock.';
    public function run(array $params)
    {
        $db=db_connect();if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1')return EXIT_ERROR;
        $actor=new class{public int $id=1;public string $username='concurrency';public function can(string $p):bool{return true;}public function inGroup(string ...$g):bool{return true;}public function isActivated():bool{return true;}public function isBanned():bool{return false;}};
        try{
            $configuration=new ConfigurationService($db);$records=new RecordService($db);$prefix='race_'.bin2hex(random_bytes(4));
            $department=$configuration->master($actor,'departments',['code'=>$prefix,'name'=>'Concurrency test']);
            $material=$configuration->master($actor,'materials',['code'=>$prefix,'name'=>'Concurrency material','unit'=>'kg']);
            $qty=['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true];
            $base=['document_number'=>'TEST-RACE','department_id'=>$department];
            $receipt=$configuration->publish($actor,$base+['template_key'=>$prefix.'_in','title'=>'Concurrency receipt','schema'=>['columns'=>[$qty]],'process'=>['outputs'=>[['material_id'=>$material,'quantity_field'=>'qty','release_policy'=>'released']]]]);
            $consume=$configuration->publish($actor,$base+['template_key'=>$prefix.'_out','title'=>'Concurrency consumption','schema'=>['columns'=>[$qty,['key'=>'source','label'=>'Source','type'=>'lot_reference','required'=>true]]],'process'=>['inputs'=>[['material_id'=>$material,'quantity_field'=>'qty','lot_field'=>'source']]]]);
            $draft=$records->saveDraft($actor,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$receipt,'production_date'=>gmdate('Y-m-d'),'header'=>[],'rows'=>[['qty'=>'10']]]);
            $records->submit($actor,$draft['id'],['operation_id'=>Values::uuid(),'version'=>$draft['version']]);
            $lot=$db->table('material_lots')->where('material_id',$material)->get()->getRowArray()['id'];
            $workers=[];
            for($i=0;$i<2;$i++){
                $pipes=[];$process=proc_open([PHP_BINARY,ROOTPATH.'spark','ppm:consume-worker',(string)$consume,$lot],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes,ROOTPATH);
                if(!is_resource($process))throw new \RuntimeException('Could not start concurrency worker.');fclose($pipes[0]);$workers[]=[$process,$pipes];
            }
            $outputs=[];
            foreach($workers as [$process,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);if($code!==0)throw new \RuntimeException('Concurrency worker failed: '.$err.$out);$outputs[]=$out;}
            $joined=implode("\n",$outputs);$balance=$db->table('inventory_balances')->where('lot_id',$lot)->get()->getRowArray()['quantity'];
            if(substr_count($joined,'CONSUMED')!==1||substr_count($joined,'REJECTED')!==1||bccomp($balance,'4',6)!==0)throw new \RuntimeException('Concurrent consumption over-allocated stock.');
            CLI::write('Concurrent MySQL connections: one consumption committed, one rejected; remaining stock 4.000000 kg.','green');return EXIT_SUCCESS;
        }catch(\Throwable $e){CLI::error($e->getMessage());CLI::error($e->getTraceAsString());return EXIT_ERROR;}
    }
}
