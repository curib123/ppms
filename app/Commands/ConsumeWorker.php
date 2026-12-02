<?php
namespace App\Commands;
use App\Modules\Core\{Conflict,Values};
use App\Modules\Production\RecordService;
use CodeIgniter\CLI\{BaseCommand,CLI};

final class ConsumeWorker extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:consume-worker';
    protected $description='Internal disposable concurrency-test worker.';
    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1')return EXIT_ERROR;
        $actor=new class{public int $id=1;public string $username='concurrency';public function can(string $p):bool{return true;}public function inGroup(string ...$g):bool{return true;}public function isActivated():bool{return true;}public function isBanned():bool{return false;}};
        try{
            $records=new RecordService($db);
            $draft=$records->saveDraft($actor,['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>(int)($params[0]??0),'production_date'=>gmdate('Y-m-d'),'header'=>[],'rows'=>[['source'=>$params[1]??'','qty'=>'6']]]);
            $records->submit($actor,$draft['id'],['operation_id'=>Values::uuid(),'version'=>$draft['version']]);
            CLI::write('CONSUMED');return EXIT_SUCCESS;
        }catch(Conflict){CLI::write('REJECTED');return EXIT_SUCCESS;}
        catch(\Throwable $e){CLI::error($e->getMessage());return EXIT_ERROR;}
    }
}
