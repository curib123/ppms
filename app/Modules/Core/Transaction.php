<?php
declare(strict_types=1);
namespace App\Modules\Core;

use RuntimeException;
use Throwable;

final class Transaction
{
    public static function run($db,callable $work): mixed
    {
        $db->transException(true);
        if (!$db->transBegin()) throw new RuntimeException('Could not start transaction.');
        try {
            $result=$work();
            if (!$db->transStatus() || !$db->transCommit()) throw new RuntimeException('Database commit failed.');
            return $result;
        } catch (Throwable $e) {
            $db->transRollback();
            throw $e;
        }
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
