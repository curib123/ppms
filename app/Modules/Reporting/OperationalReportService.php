<?php
declare(strict_types=1);
namespace App\Modules\Reporting;

use App\Modules\Core\{Access,Transaction,Values};
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

/** Operational reports read the same posted facts: production records, their lots, and optional QA activity. */
final class OperationalReportService
{
    private const LIMIT=10000;
    public const MODES=[
        'inventory'=>'Material balances & movements',
        'yield'=>'Material flows & production yield',
        'quality'=>'Quality inspections, holds & corrective actions',
        'reviews'=>'Document review activity',
    ];
    public function __construct(private $db) {}

    public function available(object $user):array
    {
        Access::require($user,'ppm.read');$modes=self::MODES;
        if(!$user->can('ppm.qa'))unset($modes['quality']);
        if(!$user->can('ppm.review'))unset($modes['reviews']);
        return $modes;
    }

    /** Ledger timestamps are UTC; production dates are plant-local calendar dates. */
    public static function dateRange(string $from,string $to):array
    {
        $from=Values::date($from);$to=Values::date($to);
        if($from>$to)throw new DomainException('The end date must be on or after the start date.');
        $plant=new DateTimeZone('Asia/Manila');$utc=new DateTimeZone('UTC');
        return ['from'=>$from,'to'=>$to,
            'start_utc'=>(new DateTimeImmutable($from.' 00:00:00',$plant))->setTimezone($utc)->format('Y-m-d H:i:s'),
            'end_utc'=>(new DateTimeImmutable($to.' 00:00:00',$plant))->modify('+1 day')->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    public function generate(object $user,string $mode,string $from,string $to):array
    {
        Access::require($user,'ppm.read');
        if(!isset(self::MODES[$mode]))throw new DomainException('Choose a supported operational report.');
        if($mode==='quality')Access::require($user,'ppm.qa');
        if($mode==='reviews')Access::require($user,'ppm.review');
        $range=self::dateRange($from,$to);
        return Transaction::run($this->db,function()use($user,$mode,$range){
            Transaction::graphLock($this->db);
            $report=match($mode){
                'inventory'=>$this->inventory($range),
                'yield'=>$this->productionYield($user,$range),
                'quality'=>$this->quality($range),
                'reviews'=>$this->reviews($user,$range),
            };
            $this->bounded($report['rows']);
            return ['mode'=>$mode,'title'=>self::MODES[$mode],'range'=>$range,
                'metadata'=>['Period'=>$range['from'].' to '.$range['to'],'Plant time zone'=>'Asia/Manila (UTC+08:00)',
                    'Generated'=>(new DateTimeImmutable('now',new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s')],...$report];
        });
    }

    private function bounded(array $rows):void
    {
        if(count($rows)>self::LIMIT)throw new DomainException('This report exceeds 10,000 rows. Narrow the date range.');
    }
    private function scope($query,object $user):void
    {
        if(!Access::allDepartments($user))$query->whereIn('t.department_id',$this->db->table('department_members')->select('department_id')->where('user_id',$user->id));
    }
    private static function localTime(string $timestamp):string
    {
        return (new DateTimeImmutable($timestamp,new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i:s');
    }
    private static function decimal(mixed $value):string{return bcadd((string)($value??'0'),'0',6);}

    private function inventory(array $range):array
    {
        $parameters=[$range['start_utc']];
        $select=["l.id AS _lot_id,l.code AS lot_code,m.name AS material,m.unit,s.code AS location",
            'COALESCE(SUM(CASE WHEN x.created_at < ? THEN x.delta ELSE 0 END),0) AS opening'];
        $categories=[
            'receipts'=>['production'],'consumption'=>['consumption'],
            'transfers'=>['transfer_in','transfer_out'],'adjustments'=>['adjustment','opening'],
            'wastage'=>['wastage'],'dispatch'=>['dispatch'],'reversals'=>['reversal'],
        ];
        foreach($categories as $name=>$types){
            $quoted="'".implode("','",$types)."'";
            $select[]="COALESCE(SUM(CASE WHEN x.created_at >= ? AND x.created_at < ? AND x.movement_type IN ($quoted) THEN x.delta ELSE 0 END),0) AS $name";
            array_push($parameters,$range['start_utc'],$range['end_utc']);
        }
        $select[]='COALESCE(SUM(CASE WHEN x.created_at < ? THEN x.delta ELSE 0 END),0) AS closing';$parameters[]=$range['end_utc'];
        $select[]='COALESCE(b.quantity,0) AS current_balance';
        $select[]='COALESCE(b.quantity,0)-COALESCE(SUM(x.delta),0) AS current_difference';
        array_push($parameters,$range['end_utc'],$range['end_utc']);
        $sql='SELECT '.implode(',',$select).' FROM '
            .'(SELECT lot_id,location_id FROM location_balances UNION SELECT lot_id,location_id FROM stock_ledger) pairs '
            .'JOIN material_lots l ON l.id=pairs.lot_id JOIN materials m ON m.id=l.material_id '
            .'JOIN storage_locations s ON s.id=pairs.location_id '
            .'LEFT JOIN stock_ledger x ON x.lot_id=pairs.lot_id AND x.location_id=pairs.location_id '
            .'LEFT JOIN location_balances b ON b.lot_id=pairs.lot_id AND b.location_id=pairs.location_id '
            .'WHERE l.plant_id=1 AND s.plant_id=1 '
            .'GROUP BY l.id,l.code,m.id,m.name,m.unit,s.id,s.code,b.quantity,l.created_at '
            .'HAVING MIN(x.created_at) < ? OR (COUNT(x.id)=0 AND l.created_at < ?) '
            .'ORDER BY m.name,l.code,s.code LIMIT 10001';
        $rows=$this->db->query($sql,$parameters)->getResultArray();$this->bounded($rows);
        $numeric=['opening',...array_keys($categories),'closing','current_balance','current_difference'];
        foreach($rows as &$row)foreach($numeric as $key)$row[$key]=self::decimal($row[$key]);unset($row);
        return ['columns'=>[
            'lot_code'=>'Lot','material'=>'Material','unit'=>'Base unit','location'=>'Location',
            'opening'=>'Opening balance','receipts'=>'Produced / received','consumption'=>'Consumption',
            'transfers'=>'Transfers (net)','adjustments'=>'Adjustments / baseline','wastage'=>'Wastage',
            'dispatch'=>'Dispatch','reversals'=>'Reversals (net)','closing'=>'Closing balance',
            'current_balance'=>'Current balance','current_difference'=>'Current ledger difference',
        ],'rows'=>$rows,'notes'=>[
            'Each row is one lot, storage location, and material base unit. Quantities from different materials or units are never added together.',
            'Movement columns retain their sign: additions are positive and removals are negative. Closing balance equals opening balance plus all movements within the selected plant-local dates.',
            'Produced / received and Consumption come from submitted production records, and Reversals from controlled record reversals. Transfers, Adjustments / baseline, Wastage and Dispatch show entries made before manual stock operations and dispatch were retired; they are kept so that earlier balances still reconcile.',
            'Current ledger difference compares the current location balance with all ledger movements at report generation. Zero means they match; this is separate from the historical closing balance.',
        ]];
    }

    private function productionYield(object $user,array $range):array
    {
        $grouped=[];
        foreach(['inputs'=>'consumed','outputs'=>'produced'] as $side=>$quantity){
            $query=$this->db->table('production_event_'.$side.' x')
                ->select('e.id AS event_id,r.id AS record_id,r.production_date,t.document_number,t.title,d.name AS department,e.row_index,m.id AS material_id,m.name AS material,m.unit,SUM(x.quantity) AS quantity',false)
                ->join('production_events e','e.id=x.event_id')->join('form_records r','r.id=e.record_id')
                ->join('form_versions v','v.id=r.form_version_id')->join('form_templates t','t.id=v.template_id')
                ->join('departments d','d.id=t.department_id')->join('material_lots l','l.id=x.lot_id')->join('materials m','m.id=l.material_id')
                ->where(['r.status'=>'submitted','r.reversed_at'=>null,'r.production_date >='=>$range['from'],'r.production_date <='=>$range['to']]);
            $this->scope($query,$user);
            $rows=$query->groupBy('e.id,r.id,r.production_date,t.document_number,t.title,d.name,e.row_index,m.id,m.name,m.unit')
                ->orderBy('r.production_date')->orderBy('e.id')->orderBy('m.id')->limit(self::LIMIT+1)->get()->getResultArray();
            $this->bounded($rows);
            foreach($rows as $row){
                $key=$row['event_id'].':'.$row['material_id'];
                $grouped[$key]??=['production_date'=>$row['production_date'],'document_number'=>$row['document_number'],
                    'process'=>$row['title'],'department'=>$row['department'],'record_id'=>$row['record_id'],'row_index'=>(int)$row['row_index'],
                    'material'=>$row['material'],'unit'=>$row['unit'],'consumed'=>'0.000000','produced'=>'0.000000','yield_percent'=>null];
                $grouped[$key][$quantity]=self::decimal($row['quantity']);
            }
            $this->bounded($grouped);
        }
        foreach($grouped as &$row){
            if(bccomp($row['consumed'],'0',6)>0 && bccomp($row['produced'],'0',6)>0)
                $row['yield_percent']=bcdiv(bcmul($row['produced'],'100',12),$row['consumed'],6);
        }unset($row);
        $rows=array_values($grouped);
        usort($rows,static fn($a,$b)=>[$a['production_date'],$a['record_id'],$a['row_index'],$a['material']]<=>[$b['production_date'],$b['record_id'],$b['row_index'],$b['material']]);
        return ['columns'=>['production_date'=>'Production date','document_number'=>'Document','process'=>'Process','department'=>'Department',
            'record_id'=>'Production record','row_index'=>'Row','material'=>'Material','unit'=>'Base unit','consumed'=>'Input quantity',
            'produced'=>'Output quantity','yield_percent'=>'Same-material output / input (%)'],
            'rows'=>$rows,'notes'=>[
                'Only active official production records are included. Reversed records remain in history but are excluded from production totals.',
                'Input and output quantities are grouped by event, material identity, and base unit. A percentage is shown only when the same event consumes and produces the same material in the same base unit.',
                'A blank percentage means no comparable input/output pair. Transformations between different materials need an approved recipe or conversion-based yield definition; this report does not invent one.',
                'Labour productivity requires a configured quantity and duration calculation in the production form. Record counts and elapsed calendar time are not substitutes for labour hours.',
            ]];
    }

    private function quality(array $range):array
    {
        $rows=[];
        $state=static fn(string $status):string=>['held'=>'on hold','rejected'=>'rejected','released'=>'released by QA'][$status]??'available';
        $inspections=$this->db->table('quality_inspections q')
            ->select('q.id,q.created_at,q.results_json,q.result,q.disposition,q.notes,q.findings,q.inspected_by,l.id AS lot_id,l.code AS lot_code,m.name AS material,s.document_number,s.document_revision,s.revision,s.criteria_json,u.username')
            ->join('material_lots l','l.id=q.lot_id')->join('materials m','m.id=l.material_id')
            ->join('quality_specifications s','s.id=q.specification_id','left')->join('users u','u.id=q.inspected_by','left')
            ->where('l.plant_id',1)->where('q.created_at >=',$range['start_utc'])->where('q.created_at <',$range['end_utc'])
            ->orderBy('q.created_at')->orderBy('q.id')->limit(self::LIMIT+1)->get()->getResultArray();
        $this->bounded($inspections);
        foreach($inspections as $inspection){
            $criteria=$inspection['criteria_json']!==null?array_column(Values::decode($inspection['criteria_json']),null,'key'):[];
            $specification=$inspection['document_number']!==null?$inspection['document_number'].' / '.$inspection['document_revision'].' (version '.$inspection['revision'].')':'No specification';
            $remarks=trim(($inspection['findings']!==null?$inspection['findings'].'. ':'').$inspection['notes']);
            $base=['recorded_at'=>self::localTime($inspection['created_at']),'activity'=>'Inspection','reference'=>$inspection['id'],
                'material'=>$inspection['material'],'lot_code'=>$inspection['lot_code'],'_lot_id'=>$inspection['lot_id'],'specification'=>$specification,
                'actor'=>$inspection['username']??('User '.$inspection['inspected_by'])];
            $results=Values::decode($inspection['results_json']);
            // An inspection without measurements (pending, or recorded without a specification) is one row.
            if(!$results){
                $rows[]=$base+['outcome'=>ucfirst($inspection['result']).' · lot '.$state($inspection['disposition']),'details'=>$remarks!==''?$remarks:'No measurements recorded.'];
                $this->bounded($rows);
                continue;
            }
            foreach($results as $result){
                $criterion=$criteria[$result['key']]??[];
                $limit=($criterion['type']??'')==='decimal'
                    ? 'Allowed '.($criterion['min']??'no lower limit').' to '.($criterion['max']??'no upper limit').' '.($criterion['unit']??'')
                    : 'Accepted: '.implode(', ',$criterion['options']??[]);
                $rows[]=$base+['outcome'=>($result['passed']?'Passed':'Failed').' · lot '.$state($inspection['disposition']),
                    'details'=>$result['label'].': '.$result['value'].' '.($criterion['unit']??'').'. '.$limit.'. '.$remarks];
                $this->bounded($rows);
            }
        }
        $checks=$this->db->table('quality_checks q')->select('q.id,q.created_at,q.previous_status,q.new_status,q.reason,q.user_id,l.id AS lot_id,l.code AS lot_code,m.name AS material,u.username')
            ->join('material_lots l','l.id=q.lot_id')->join('materials m','m.id=l.material_id')->join('users u','u.id=q.user_id','left')
            ->where('l.plant_id',1)->where('q.created_at >=',$range['start_utc'])->where('q.created_at <',$range['end_utc'])
            ->orderBy('q.created_at')->orderBy('q.id')->limit(self::LIMIT+1)->get()->getResultArray();
        $this->bounded($checks);
        foreach($checks as $check){
            $rows[]=['recorded_at'=>self::localTime($check['created_at']),'activity'=>'Hold / release','reference'=>'Quality check '.$check['id'],
                'material'=>$check['material'],'lot_code'=>$check['lot_code'],'_lot_id'=>$check['lot_id'],'specification'=>'',
                'outcome'=>$state($check['previous_status']).' → '.$state($check['new_status']),'details'=>$check['reason'],'actor'=>$check['username']??('User '.$check['user_id'])];
        }
        $this->bounded($rows);
        $history=$this->db->table('corrective_action_history h')->select('h.id,h.created_at,h.action_id,h.previous_status,h.new_status,h.remarks,h.actor_id,h.snapshot_json,c.title,c.due_on,l.id AS lot_id,l.code AS lot_code,m.name AS material,t.document_number AS record_document,u.username')
            ->join('corrective_actions c','c.id=h.action_id')->join('material_lots l','l.id=c.lot_id','left')->join('materials m','m.id=l.material_id','left')
            ->join('form_records r','r.id=c.record_id','left')->join('form_versions v','v.id=r.form_version_id','left')->join('form_templates t','t.id=v.template_id','left')->join('users u','u.id=h.actor_id','left')
            ->where('h.created_at >=',$range['start_utc'])->where('h.created_at <',$range['end_utc'])
            ->orderBy('h.created_at')->orderBy('h.id')->limit(self::LIMIT+1)->get()->getResultArray();
        $this->bounded($history);
        foreach($history as $item){
            $snapshot=Values::decode($item['snapshot_json']);
            $rows[]=['recorded_at'=>self::localTime($item['created_at']),'activity'=>'Corrective action','reference'=>$item['action_id'],
                'material'=>$item['material']??'','lot_code'=>$item['lot_code']??'','_lot_id'=>$item['lot_id'],'specification'=>'',
                'outcome'=>($item['previous_status']?$item['previous_status'].' → ':'').$item['new_status'],
                'details'=>($snapshot['title']??$item['title']).($item['record_document']?' (record '.$item['record_document'].')':'').'. Due '.($snapshot['due_on']??$item['due_on']).'. '.$item['remarks'],
                'actor'=>$item['username']??('User '.$item['actor_id'])];
        }
        $this->bounded($rows);usort($rows,static fn($a,$b)=>[$a['recorded_at'],$a['activity'],$a['reference']]<=>[$b['recorded_at'],$b['activity'],$b['reference']]);
        return ['columns'=>['recorded_at'=>'Recorded (Manila)','activity'=>'Activity','reference'=>'Reference','material'=>'Material','lot_code'=>'Lot',
            'specification'=>'Specification revision','outcome'=>'Result / status','details'=>'Evidence / remarks','actor'=>'Recorded by'],
            'rows'=>$rows,'notes'=>[
                'Inspection measurements are compared with the exact specification revision used at inspection time. Each criterion is one report row.',
                'Inspections, holds and releases, and corrective-action transitions are retained as separate activities. A later passing inspection does not erase an earlier deviation. An inspection without a specification or measurements is one row.',
                'Inspection is optional: a lot with no inspection in this report was not inspected, which is different from passing. Activity timestamps are converted from UTC to Asia/Manila. This is a history report; a lot’s current hold status may have changed after the selected period.',
            ]];
    }

    private function reviews(object $user,array $range):array
    {
        $query=$this->db->table('review_actions a')->select("a.id,a.created_at,r.id AS record_id,r.production_date,t.document_number,t.title,d.name AS department,CASE WHEN r.reversed_at IS NOT NULL THEN 'reversed' ELSE r.status END AS record_status,a.action,a.reviewer_name,a.reviewer_position,a.remarks",false)
            ->join('form_records r','r.id=a.record_id')->join('form_versions v','v.id=r.form_version_id')
            ->join('form_templates t','t.id=v.template_id')->join('departments d','d.id=t.department_id')
            ->where('a.created_at >=',$range['start_utc'])->where('a.created_at <',$range['end_utc']);
        $this->scope($query,$user);
        $source=$query->orderBy('a.created_at')->orderBy('a.id')->limit(self::LIMIT+1)->get()->getResultArray();$this->bounded($source);
        $rows=array_map(static fn($row)=>['recorded_at'=>self::localTime($row['created_at']),'production_date'=>$row['production_date'],
            'document_number'=>$row['document_number'],'process'=>$row['title'],'department'=>$row['department'],
            'record_id'=>$row['record_id'],'record_status'=>$row['record_status'],'action'=>$row['action'],
            'reviewer'=>$row['reviewer_name'],'position'=>$row['reviewer_position'],'remarks'=>$row['remarks']],$source);
        return ['columns'=>['recorded_at'=>'Reviewed (Manila)','production_date'=>'Production date','document_number'=>'Document','process'=>'Process',
            'department'=>'Department','record_id'=>'Production record','record_status'=>'Current record status','action'=>'Review action',
            'reviewer'=>'Reviewer','position'=>'Position','remarks'=>'Remarks'],
            'rows'=>$rows,'notes'=>[
                'The date filter applies to review activity time, not the production date. Access follows each user’s permitted departments.',
                'Reviews are optional follow-up records. They never delay official posting, material movement, or reporting.',
                'Review history remains visible when a production record is subsequently reversed; its current status is shown explicitly.',
            ]];
    }
}
