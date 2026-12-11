<?php
declare(strict_types=1);
namespace App\Modules\Synchronization;

use App\Modules\Core\{Access,Conflict,Forbidden,Transaction,Values};
use App\Modules\Production\RecordService;
use App\Modules\Reporting\QueryService;
use Config\AuthGroups;
use DomainException;

/** A durable, permission-bound invalidation feed. Clients fetch changed resources
 * through the same authorized read endpoints; no unfiltered audit payload leaks. */
final class SyncService
{
    private const FEED_VERSION = 2;

    public function __construct(private $db){}

    public function register(object $user,array $data): array
    {
        Access::require($user, AuthGroups::SYNCHRONIZATION);$id=Values::uuid((string)($data['id']??''));$name=Values::text($data['name']??null,120);
        return Transaction::run($this->db,function()use($user,$id,$name){
            Transaction::graphLock($this->db);
            $old=$this->db->table('registered_devices')->where('id',$id)->get()->getRowArray();
            if($old&&((int)$old['user_id']!==(int)$user->id||$old['status']!=='active'))throw new Forbidden('This device identifier is unavailable. Register a new device.');
            if($old)$this->db->table('registered_devices')->where('id',$id)->update(['name'=>$name,'last_seen_at'=>gmdate('Y-m-d H:i:s')]);
            else $this->db->table('registered_devices')->insert(['id'=>$id,'user_id'=>$user->id,'name'=>$name,'last_seen_at'=>gmdate('Y-m-d H:i:s')]);
            Transaction::audit($this->db,(int)$user->id,'device.register',$id);
            return ['id'=>$id,'name'=>$name,'status'=>'active'];
        });
    }
    public function devices(object $user): array
    {
        Access::require($user, AuthGroups::SYNCHRONIZATION);$q=$this->db->table('registered_devices');
        if(!$user->can('ppm.manage'))$q->where('user_id',$user->id);
        return $q->orderBy('created_at','DESC')->limit(500)->get()->getResultArray();
    }
    public function revoke(object $user,string $id): void
    {
        Access::require($user, AuthGroups::SYNCHRONIZATION);$id=Values::uuid($id);
        Transaction::run($this->db,function()use($user,$id){
            Transaction::graphLock($this->db);
            $device=$this->db->table('registered_devices')->where('id',$id)->get()->getRowArray();
            if(!$device||((int)$device['user_id']!==(int)$user->id&&!$user->can('ppm.manage')))throw new Forbidden('Device access denied.');
            $this->db->table('registered_devices')->where('id',$id)->update(['status'=>'revoked','revoked_at'=>gmdate('Y-m-d H:i:s')]);
            $this->db->table('sync_cursors')->where('device_id',$id)->delete();
            Transaction::audit($this->db,(int)$user->id,'device.revoke',$id);
        });
    }
    private function device(object $user,string $id): void
    {
        $id=Values::uuid($id);
        if(!$this->db->table('registered_devices')->where(['id'=>$id,'user_id'=>$user->id,'status'=>'active'])->countAllResults())throw new Forbidden('Register an active device before synchronization.');
    }
    private function scope(object $user): string
    {
        $departments=$this->db->table('department_members')->select('department_id')->where('user_id',$user->id)->orderBy('department_id')->get()->getResultArray();
        $permissions=[];
        foreach(array_keys(config('AuthGroups')->permissions) as $p){
            $permissions[$p]=$user->can($p)?(Access::allDepartments($user,$p)?'all':'assigned'):null;
        }
        return Values::fingerprint(['feed_version'=>self::FEED_VERSION,'departments'=>$departments,'permissions'=>$permissions]);
    }
    private function cursor(object $user,string $device,int $after,string $scope): string
    {
        $token=bin2hex(random_bytes(32));
        $this->db->table('sync_cursors')->insert(['token_hash'=>hash('sha256',$token),'user_id'=>$user->id,'device_id'=>$device,'after_id'=>$after,'scope_hash'=>$scope,'expires_at'=>gmdate('Y-m-d H:i:s',time()+7*86400)]);
        return $token;
    }
    public function pull(object $user,array $params): array
    {
        Access::require($user, AuthGroups::SYNCHRONIZATION);$device=Values::uuid((string)($params['device_id']??''));$limit=min(100,max(1,(int)($params['limit']??50)));
        return Transaction::run($this->db,function()use($user,$device,$params,$limit){
            Transaction::graphLock($this->db);$this->device($user,$device);$scope=$this->scope($user);$after=0;
            $token=$params['cursor']??null;
            if($token!==null&&$token!==''){
                if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token))throw new Conflict('Invalid synchronization cursor.');
                $saved=$this->db->table('sync_cursors')->where('token_hash',hash('sha256',$token))->get()->getRowArray();
                if(!$saved||(int)$saved['user_id']!==(int)$user->id||$saved['device_id']!==$device||$saved['expires_at']<gmdate('Y-m-d H:i:s')||!hash_equals($saved['scope_hash'],$scope))throw new Conflict('Synchronization scope changed or cursor expired. Clear cached data and synchronize again.');
                $after=(int)$saved['after_id'];
            }
            // All audited writers acquire the plant lock, so committed IDs cannot be skipped.
            $events=$this->db->table('audit_logs')->where('id >',$after)->orderBy('id')->limit($limit+1)->get()->getResultArray();
            $hasMore=count($events)>$limit;$changes=[];
            $canTrace = Access::allowsInScope($user, false, AuthGroups::TRACEABILITY);
            foreach(array_slice($events,0,$limit) as $event){
                $after=(int)$event['id'];$resource=$this->resource($user,$event);
                if($resource!==null && ($resource[0] !== 'lots' || $canTrace)){
                    $changes[]=['sequence'=>$after,'resource'=>$resource[0],'id'=>$resource[1],'action'=>$resource[2]??$event['action'],'changed_at'=>$event['created_at']];
                }
                // Traceability readers can refetch plant lots even when the source record is
                // outside that reader's scope. Invalidate lots independently without exposing the source
                // details. Dispatch, recall and quality events from earlier releases stay in the audit log,
                // so they still invalidate lots for devices that have not synchronized since.
                $refreshLots=in_array($event['action'],['record.submit','record.reverse'],true)||in_array(explode('.',$event['action'])[0],['shipment','recall'],true);
                // A cascading hold also changed lots other than the one the event names.
                if(!$refreshLots&&str_starts_with($event['action'],'quality.')&&$event['payload']!==null&&!empty(Values::decode($event['payload'])['cascaded']))$refreshLots=true;
                if($canTrace && $refreshLots)$changes[]=['sequence'=>$after,'resource'=>'lots','id'=>'*','action'=>'refresh','changed_at'=>$event['created_at']];
                // Personnel are part of shared reference data. Account payloads,
                // identities and reasons remain private to account administration.
                if(in_array($event['action'],['account.create','account.update','account.provision'],true))$changes[]=['sequence'=>$after,'resource'=>'master-data','id'=>'*','action'=>'refresh','changed_at'=>$event['created_at']];
            }
            $this->db->table('registered_devices')->where('id',$device)->update(['last_seen_at'=>gmdate('Y-m-d H:i:s')]);
            $bootstrap = ['master_data'=>'/api/v1/master-data','templates'=>'/api/v1/templates','records'=>'/api/v1/records'];
            if ($canTrace) $bootstrap['lots'] = '/api/v1/lots';
            return ['changes'=>$changes,'next_cursor'=>$this->cursor($user,$device,$after,$scope),'has_more'=>$hasMore,'server_time'=>gmdate('c'),'mode'=>'invalidate_and_refetch','bootstrap'=>$token?null:$bootstrap];
        });
    }
    private function resource(object $user,array $event): ?array
    {
        [$prefix]=explode('.',$event['action']);$target=$event['target'];
        if ($event['action'] === 'review.workflow.save') {
            try {
                // A form-level change can affect any unstarted review on this revision.
                (new RecordService($this->db))->template($user, (int) $target);
                return ['records', '*', 'refresh'];
            } catch (Forbidden|DomainException) {
                return null;
            }
        }
        if($prefix==='record'||$prefix==='review'){
            try{(new RecordService($this->db))->get($user,$target);return ['records',$target];}catch(Forbidden|DomainException){return null;}
        }
        if($prefix==='template'){
            try{$t=(new RecordService($this->db))->template($user,(int)$target);return ['templates',(string)$t['id']];}catch(Forbidden|DomainException){return null;}
        }
        // Quality assurance was retired. Its earlier events still point a device at the lot they changed.
        if($prefix==='quality'){
            $payload=Values::decode($event['payload']);
            if(isset($payload['lot_id']))return ['lots',(string)$payload['lot_id']];
            return preg_match('/^[a-f0-9-]{36}$/i',$target)?['lots',$target]:null;
        }
        if($prefix==='corrective_action'){
            $action=$this->db->table('corrective_actions')->select('lot_id')->where('id',$target)->get()->getRowArray();
            return ($action['lot_id']??null)!==null?['lots',$action['lot_id']]:null;
        }
        // Manual stock operations were retired; their earlier events still point at a lot.
        if($prefix==='stock')return ['lots',$target];
        if(in_array($prefix,['master','location'],true))return ['master-data',$target];
        if($prefix==='report' && $user->can(AuthGroups::REPORTS))return ['reports',$target];
        return null;
    }
    public function push(object $user,array $data): array
    {
        Access::require($user, AuthGroups::SYNCHRONIZATION);
        Access::require($user,'ppm.submit');$device=Values::uuid((string)($data['device_id']??''));
        $this->device($user,$device);
        $batch=$data['operations']??null;
        if(!is_array($batch)||!array_is_list($batch)||count($batch)>50)throw new DomainException('Provide at most 50 operations.');
        $out=[];$records=new RecordService($this->db);
        foreach($batch as $op){
            $operation=null;
            try{
                if(!is_array($op)||!is_array($op['payload']??null))throw new DomainException('Invalid operation.');
                $operation=Values::uuid((string)($op['operation_id']??''));$payload=['operation_id'=>$operation]+$op['payload'];
                $result=Transaction::run($this->db,function()use($user,$device,$records,$op,$payload){
                    Transaction::graphLock($this->db);$this->device($user,$device);
                    return match($op['type']??''){'save_draft'=>$records->saveDraft($user,$payload),'submit'=>$records->submit($user,(string)($payload['id']??''),$payload),default=>throw new DomainException('Unsupported operation.')};
                });
                $out[]=['operation_id'=>$operation,'status'=>'committed','data'=>$result];
            }catch(Forbidden|Conflict|DomainException $e){
                if($operation)$this->db->table('sync_conflicts')->insert(['user_id'=>$user->id,'device_id'=>$device,'operation_id'=>$operation,'record_id'=>is_array($op['payload']??null)&&preg_match('/^[a-f0-9-]{36}$/i',(string)($op['payload']['id']??''))?$op['payload']['id']:null,'message'=>mb_substr($e->getMessage(),0,1000)]);
                $out[]=['operation_id'=>$operation,'status'=>'rejected','message'=>$e->getMessage()];break;
            }
        }
        return $out;
    }
    public function conflicts(object $user): array
    {
        Access::require($user, AuthGroups::SYNCHRONIZATION);$q=$this->db->table('sync_conflicts');if(!$user->can('ppm.manage'))$q->where('user_id',$user->id);
        return $q->orderBy('id','DESC')->limit(200)->get()->getResultArray();
    }
    public function resolve(object $user,int $id,array $data): void
    {
        Access::require($user, AuthGroups::SYNCHRONIZATION);$reason=Values::text($data['resolution']??null,1000);
        Transaction::run($this->db,function()use($user,$id,$reason){
            Transaction::graphLock($this->db);$row=$this->db->table('sync_conflicts')->where('id',$id)->get()->getRowArray();
            if(!$row||((int)$row['user_id']!==(int)$user->id&&!$user->can('ppm.manage')))throw new Forbidden('Conflict access denied.');
            if($row['status']==='resolved')throw new Conflict('This conflict has already been resolved.');
            $this->db->table('sync_conflicts')->where('id',$id)->update(['status'=>'resolved','resolution'=>$reason,'resolved_at'=>gmdate('Y-m-d H:i:s')]);
            Transaction::audit($this->db,(int)$user->id,'sync.resolve',(string)$id,['resolution'=>$reason]);
        });
    }
}
