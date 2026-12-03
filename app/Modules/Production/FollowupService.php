<?php
declare(strict_types=1);
namespace App\Modules\Production;

use App\Modules\Core\{Access,Transaction,Values,Conflict};
use DomainException;

final class FollowupService
{
    public function __construct(private $db){}
    public function review(object $user,string $id,array $data): void
    {
        Access::require($user,'ppm.review');
        $action=$data['action']??'';
        if(!in_array($action,['evaluated','checked','reviewed','approved','note','correction_requested'],true))throw new DomainException('Unknown review action.');
        Access::require($user,match($action){'evaluated'=>'ppm.evaluate','checked'=>'ppm.check','approved'=>'ppm.approve',default=>'ppm.review'});
        $version=filter_var($data['version']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if($version===false)throw new DomainException('The record version is required for review.');
        $position=Values::text($data['position']??null,180);
        $remarks=Values::text($data['remarks']??null,2000);
        Transaction::run($this->db,function()use($user,$id,$action,$version,$position,$remarks){
            Transaction::graphLock($this->db);
            $r=(new RecordService($this->db))->get($user,$id);
            if($r['status']!=='submitted'||$r['reversed_at']!==null||!(bool)$r['review_enabled'])throw new DomainException('Optional review is not enabled for this submitted record.');
            if((int)$r['version']!==$version)throw new Conflict('Record changed. Reload its current version before recording a review.');
            $this->db->table('review_actions')->insert(['record_id'=>$id,'record_version'=>$version,'user_id'=>$user->id,'reviewer_name'=>$user->username??(string)$user->id,'reviewer_position'=>$position,'action'=>$action,'remarks'=>$remarks]);
            Transaction::audit($this->db,(int)$user->id,'review.'.$action,$id,['record_version'=>$version]);
        });
    }
    public function quality(object $user,string $lot,array $data): void
    {
        Access::require($user,'ppm.qa');$lot=Values::uuid($lot);
        $status=$data['status']??'';$reason=Values::text($data['reason']??null,2000);
        if(!in_array($status,['released','held','rejected','pending'],true))throw new DomainException('Invalid quality status.');
        Transaction::run($this->db,function()use($user,$lot,$status,$reason){
            Transaction::graphLock($this->db);
            $old=$this->db->query('SELECT quality_status,expires_on,retired_at FROM material_lots WHERE id=? AND plant_id=1 FOR UPDATE',[$lot])->getRowArray();
            if(!$old)throw new DomainException('Lot not found.');
            if($old['retired_at']!==null)throw new DomainException('Retired lots cannot be released or reclassified.');
            if($status==='released'&&$old['expires_on']!==null&&$old['expires_on']<(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d'))throw new DomainException('Expired material cannot be released.');
            if($status==='released')(new \App\Modules\Quality\QualityService($this->db))->assertReleaseAllowed($lot);
            $this->db->table('material_lots')->where('id',$lot)->update(['quality_status'=>$status]);
            $this->db->table('quality_checks')->insert(['lot_id'=>$lot,'user_id'=>$user->id,'previous_status'=>$old['quality_status'],'new_status'=>$status,'reason'=>$reason]);
            $this->db->query('UPDATE plants SET graph_revision=graph_revision+1 WHERE id=1');
            Transaction::audit($this->db,(int)$user->id,'quality.'.$status,$lot,['reason'=>$reason]);
        });
    }
}
