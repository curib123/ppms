<?php
declare(strict_types=1);
namespace App\Modules\Inventory;
use App\Modules\Core\{Access,Values,Transaction,Conflict,Forbidden};
use DomainException;

/** All writes must take the plant row lock inside the same transaction. */
final class InventoryService
{
    public function __construct(private $db){}
    public function location(int $id): void
    {
        if($id<1||!$this->db->table('storage_locations')->where(['id'=>$id,'plant_id'=>1,'active'=>1])->countAllResults())throw new DomainException('Select an active storage location.');
    }
    public function lot(string $id): array
    {
        return $this->db->query('SELECT * FROM material_lots WHERE id=? AND plant_id=1 FOR UPDATE',[$id])->getRowArray()??throw new DomainException('Unknown lot.');
    }
    public function usable(array $lot,string $date): void
    {
        $today=(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d');
        if($lot['retired_at']!==null||$lot['quality_status']!=='released'||($lot['expires_on']!==null&&$lot['expires_on']<max($today,$date)))throw new Conflict('Lot is held, rejected, pending, or expired.');
        (new \App\Modules\Quality\QualityService($this->db))->assertReleaseAllowed($lot['id']);
    }
    public function available(string $lot,int $location): string
    {
        $this->location($location);
        $balance=$this->db->table('location_balances')->where(['lot_id'=>$lot,'location_id'=>$location])->get()->getRowArray()['quantity']??'0';
        $reserved=$this->db->table('stock_reservations')->selectSum('quantity','reserved')->where(['lot_id'=>$lot,'location_id'=>$location,'status'=>'active'])->get()->getRowArray()['reserved']??'0';
        return bcsub((string)$balance,(string)$reserved,6);
    }
    /** Post signed movement; never overwrite history. Plant lock held by caller. */
    public function move(string $lot,int $location,string $delta,string $type,int $actor,string $reason,?string $event=null,?string $operation=null): void
    {
        $this->location($location);$actual=$this->lot($lot);
        if($actual['retired_at']!==null)throw new Conflict('Retired lots cannot be moved or replenished.');
        if(bccomp($delta,'0',6)===0)throw new DomainException('Zero movement.');
        if(bccomp($delta,'0',6)<0&&bccomp($this->available($lot,$location),bcsub('0',$delta,6),6)<0)throw new Conflict('Insufficient unreserved stock at this location.');
        $row=$this->db->table('location_balances')->where(['lot_id'=>$lot,'location_id'=>$location])->get()->getRowArray();
        if(!$row)$this->db->table('location_balances')->insert(['lot_id'=>$lot,'location_id'=>$location,'quantity'=>'0']);
        $this->db->query('UPDATE location_balances SET quantity=quantity+? WHERE lot_id=? AND location_id=?',[$delta,$lot,$location]);
        // Global balance must always be the sum of location balances.
        if(!$this->db->table('inventory_balances')->where('lot_id',$lot)->countAllResults())$this->db->table('inventory_balances')->insert(['lot_id'=>$lot,'quantity'=>'0']);
        $this->db->query('UPDATE inventory_balances SET quantity=quantity+? WHERE lot_id=?',[$delta,$lot]);
        $this->db->table('stock_ledger')->insert(['lot_id'=>$lot,'location_id'=>$location,'event_id'=>$event,'operation_id'=>$operation,'movement_type'=>$type,'delta'=>$delta,'actor_id'=>$actor,'reason'=>$reason]);
    }
    public function operation(object $user,array $data): array
    {
        Access::require($user,'ppm.inventory');$id=Values::uuid((string)($data['operation_id']??''));
        $kind=$data['kind']??'';$lot=Values::uuid((string)($data['lot_id']??''));
        $location=(int)($data['location_id']??0);$reason=Values::text($data['reason']??null,500);
        if(!in_array($kind,['transfer','adjust_in','adjust_out','wastage','reserve','release_reservation'],true))throw new DomainException('Unknown stock operation.');
        return Transaction::run($this->db,function()use($user,$data,$id,$kind,$lot,$location,$reason){
            Transaction::graphLock($this->db);
            return $this->once($user,$id,$data,function()use($user,$data,$id,$kind,$lot,$location,$reason){
                $actual=$this->lot($lot);$this->location($location);$actor=(int)$user->id;
                if($actual['retired_at']!==null)throw new Conflict('Retired lot cannot be modified.');
                if($kind==='release_reservation'){
                    $rid=Values::uuid((string)($data['reservation_id']??''));
                    $r=$this->db->table('stock_reservations')->where(['id'=>$rid,'lot_id'=>$lot,'location_id'=>$location,'status'=>'active'])->get()->getRowArray();
                    if(!$r)throw new Conflict('Reservation is not active.');
                    $this->db->table('stock_reservations')->where('id',$rid)->update(['status'=>'released','released_at'=>gmdate('Y-m-d H:i:s')]);
                }else{
                    $qty=Values::quantity($data['quantity']??null);$minus=bcsub('0',$qty,6);
                    if($kind==='transfer'){
                        $target=(int)($data['target_location_id']??0);
                        if($location===$target)throw new DomainException('Transfer locations must differ.');
                        // Held stock may be relocated to quarantine, but not used or shipped.
                        $this->move($lot,$location,$minus,'transfer_out',$actor,$reason,null,$id);
                        $this->move($lot,$target,$qty,'transfer_in',$actor,$reason,null,$id);
                    }elseif($kind==='reserve'){
                        $this->usable($actual,gmdate('Y-m-d'));
                        if(bccomp($this->available($lot,$location),$qty,6)<0)throw new Conflict('Insufficient stock for reservation.');
                        $this->db->table('stock_reservations')->insert(['id'=>$id,'lot_id'=>$lot,'location_id'=>$location,'quantity'=>$qty,'reason'=>$reason,'created_by'=>$actor]);
                    }else{
                        Access::require($user,'ppm.adjust');
                        $this->move($lot,$location,$kind==='adjust_in'?$qty:$minus,$kind==='wastage'?'wastage':'adjustment',$actor,$reason,null,$id);
                    }
                }
                $this->db->query('UPDATE plants SET graph_revision=graph_revision+1 WHERE id=1');
                Transaction::audit($this->db,$actor,'stock.'.$kind,$lot,['operation_id'=>$id,'reason'=>$reason]);
                return ['operation_id'=>$id,'lot_id'=>$lot,'kind'=>$kind];
            });
        });
    }
    public function once(object $user,string $id,array $data,callable $work): array
    {
        $hash=Values::fingerprint($data);
        $prior=$this->db->table('stock_operations')->where('id',$id)->get()->getRowArray();
        if($prior){
            if((int)$prior['user_id']!==(int)$user->id)throw new Forbidden('Operation belongs to another user.');
            if(!hash_equals($prior['request_hash'],$hash))throw new Conflict('Operation ID was reused.');
            return Values::canonical(Values::decode($prior['response_json']));
        }
        $result=Values::canonical($work());
        $this->db->table('stock_operations')->insert(['id'=>$id,'user_id'=>$user->id,'request_hash'=>$hash,'response_json'=>Values::json($result)]);
        return $result;
    }
    public function createLocation(object $user,array $data): int
    {
        Access::require($user,'ppm.configure');
        $code=Values::text($data['code']??null,50);$name=Values::text($data['name']??null,180);
        return Transaction::run($this->db,function()use($user,$code,$name){
            Transaction::graphLock($this->db);
            if($this->db->table('storage_locations')->where(['plant_id'=>1,'code'=>$code])->countAllResults())throw new Conflict('Location code already exists.');
            $this->db->table('storage_locations')->insert(['plant_id'=>1,'code'=>$code,'name'=>$name]);$id=(int)$this->db->insertID();
            Transaction::audit($this->db,(int)$user->id,'location.create',(string)$id,['code'=>$code]);return $id;
        });
    }
    public function reconcile(object $user): array
    {
        Access::require($user,'ppm.configure');
        return Transaction::run($this->db,function(){
            Transaction::graphLock($this->db);
            $global=$this->db->query('SELECT b.lot_id,b.quantity,COALESCE(SUM(l.quantity),0) AS location_total FROM inventory_balances b LEFT JOIN location_balances l ON l.lot_id=b.lot_id GROUP BY b.lot_id,b.quantity HAVING b.quantity<>location_total')->getResultArray();
            $ledger=$this->db->query('SELECT b.lot_id,b.location_id,b.quantity,COALESCE(SUM(l.delta),0) AS ledger_total FROM location_balances b LEFT JOIN stock_ledger l ON l.lot_id=b.lot_id AND l.location_id=b.location_id GROUP BY b.lot_id,b.location_id,b.quantity HAVING b.quantity<>ledger_total')->getResultArray();
            return ['reconciled'=>!$global&&!$ledger,'balance_errors'=>$global,'ledger_errors'=>$ledger];
        });
    }
}
