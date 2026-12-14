<?php
declare(strict_types=1);
namespace App\Modules\Inventory;
use App\Modules\Core\{Access,Values,Transaction,Conflict,Forbidden};
use DomainException;

/**
 * Record-driven material balances. Production records are the only source of movements: a
 * submitted record consumes input lots and creates output lots, and a controlled reversal posts
 * compensating entries. There is no manual stock entry. All writes must take the plant row lock
 * inside the same transaction.
 */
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
    public function available(string $lot,int $location): string
    {
        $this->location($location);
        $balance=$this->db->table('location_balances')->where(['lot_id'=>$lot,'location_id'=>$location])->get()->getRowArray()['quantity']??'0';
        // Reservations made before manual stock operations were retired still hold their quantity back.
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
    /** Idempotent receipts for controlled corrections (amend and reverse). */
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
    /** Integrity check: lot balances must equal their location balances, and those must equal the ledger. */
    public function reconcile(object $user): array
    {
        Access::require($user,'ppm.configure');
        return Transaction::run($this->db,function(){
            Transaction::graphLock($this->db);
            return $this->reconciliation();
        });
    }
    /** Read-only comparison used by reconcile() and the traceability audit, which already holds the lock. */
    public function reconciliation(): array
    {
        $global=$this->db->query('SELECT b.lot_id,b.quantity,COALESCE(SUM(l.quantity),0) AS location_total FROM inventory_balances b LEFT JOIN location_balances l ON l.lot_id=b.lot_id GROUP BY b.lot_id,b.quantity HAVING b.quantity<>location_total')->getResultArray();
        $ledger=$this->db->query('SELECT b.lot_id,b.location_id,b.quantity,COALESCE(SUM(l.delta),0) AS ledger_total FROM location_balances b LEFT JOIN stock_ledger l ON l.lot_id=b.lot_id AND l.location_id=b.location_id GROUP BY b.lot_id,b.location_id,b.quantity HAVING b.quantity<>ledger_total')->getResultArray();
        return ['reconciled'=>!$global&&!$ledger,'balance_errors'=>$global,'ledger_errors'=>$ledger];
    }

    //traceability audit: returns all location balances for a lot that do not match the ledger, including the lot's total quantity.
    public function traceability(string  $lot) {

         $lotdata = $this->db->query('SELECT b.lot_id,b.quantity,COALESCE(SUM(l.delta),0) AS ledger_total FROM location_balances b LEFT JOIN stock_ledger l ON l.lot_id=b.lot_id AND l.location_id=b.location_id WHERE b.lot_id = ? GROUP BY b.lot_id,b.location_id,b.quantity HAVING b.quantity<>ledger_total', [$lot])->getResultArray();
         return $lotdata;
    }


    // Returns the lot balance for a given lot ID.
    public function getLotBalance(string $Lot){

      $lotBalance = $this->db->query('SELECT b.lot_id,b.quantity FROM inventory_balances b WHERE b.lot_id = ?', [$Lot])->getResultArray();
      return $lotBalance;
    }
}
