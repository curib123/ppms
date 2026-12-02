<?php
declare(strict_types=1);
namespace App\Modules\Core;

use RuntimeException;
use Throwable;

final class Transaction
{
    private static array $active=[];
    public static function run($db,callable $work): mixed
    {
        $key=spl_object_id($db);
        if(isset(self::$active[$key])){
            try{return $work();}
            catch(Throwable $e){self::$active[$key]=false;throw $e;}
        }
        $db->transException(true);
        // A previous rejected transaction must not poison the next independent transaction.
        if (method_exists($db, 'resetTransStatus')) $db->resetTransStatus();
        if (!$db->transBegin()) throw new RuntimeException('Could not start transaction.');
        self::$active[$key]=true;
        try {
            $result=$work();
            if (!self::$active[$key] || !$db->transStatus() || !$db->transCommit()) throw new RuntimeException('Database commit failed.');
            return $result;
        } catch (Throwable $e) {
            $db->transRollback();
            throw $e;
        }finally{unset(self::$active[$key]);}
    }
    public static function graphLock($db): array
    {
        return $db->query('SELECT id,graph_revision FROM plants WHERE id=1 FOR UPDATE')->getRowArray() ?? throw new RuntimeException('Plant missing.');
    }
    public static function audit($db,int $actor,string $action,string $target,array $payload=[]): void
    {
        $db->table('audit_logs')->insert(['user_id'=>$actor,'action'=>$action,'target'=>$target,'payload'=>Values::json($payload)]);
    }
}
