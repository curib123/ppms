<?php
declare(strict_types=1);
namespace App\Modules\Inventory;

use App\Modules\Core\Conflict;

/**
 * Whether production may use a lot. New lots are always available. A lot is held or rejected only
 * because a controlled reversal retired it, or because quality assurance marked it before that
 * module was retired; those marks stay enforced.
 */
final class LotState
{
    public const BLOCKED = ['held','rejected'];

    public static function today(): string
    {
        return (new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
    }

    /** Available (pending or released), held or rejected. */
    public static function availability(array $lot): string
    {
        return match($lot['quality_status']){'rejected'=>'rejected','held'=>'held',default=>'available'};
    }

    /** The one rule production applies before consuming a lot. */
    public static function assertUsable(array $lot,string $onDate): void
    {
        $code=(string)($lot['code']??'');
        if ($lot['retired_at']!==null) throw new Conflict('Lot '.$code.' was retired and cannot be used.');
        if ($lot['quality_status']==='rejected') throw new Conflict('Lot '.$code.' is rejected and cannot be used.');
        if ($lot['quality_status']==='held') throw new Conflict('Lot '.$code.' is on hold and cannot be used.');
        if ($lot['expires_on']!==null && $lot['expires_on']<max(self::today(),$onDate)) throw new Conflict('Lot '.$code.' is expired and cannot be used.');
    }
}
