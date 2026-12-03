<?php
declare(strict_types=1);
namespace App\Commands;

use App\Modules\Core\{Conflict,Values};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Inventory\InventoryService;
use App\Modules\Production\{CorrectionService,FollowupService,RecordService};
use App\Modules\Reporting\QueryService;
use CodeIgniter\CLI\{BaseCommand,CLI};

final class AmendmentRegression extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:amendment-regression';
    protected $description='Verify complete amendment history, normalized no-ops and protected stock on disposable MySQL.';

    private function check(bool $ok,string $message): void
    {
        if(!$ok)throw new \RuntimeException($message);
    }

    private function rejects(callable $work,string $type,string $message): void
    {
        try{$work();}
        catch(\Throwable $error){if($error instanceof $type)return;throw $error;}
        throw new \RuntimeException($message);
    }

    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){
            CLI::error('Use a disposable ppms_test* database and PPMS_INTEGRATION_TEST=1.');
            return EXIT_ERROR;
        }
        $actor=new class {
            public int $id=1;public string $username='amendment-regression';
            public function can(string $permission):bool{return true;}
            public function inGroup(string ...$groups):bool{return true;}
            public function isActivated():bool{return true;}
            public function isBanned():bool{return false;}
        };
        try{
            $config=new ConfigurationService($db);$records=new RecordService($db);
            $corrections=new CorrectionService($db);$followup=new FollowupService($db);$queries=new QueryService($db);
            $prefix='amend_'.bin2hex(random_bytes(4));
            $department=$config->master($actor,'departments',['code'=>$prefix,'name'=>'Amendment regression']);
            $material=$config->master($actor,'materials',['code'=>$prefix,'name'=>'Protected amendment output','unit'=>'kg']);
            $condition=['field'=>'show_note','operator'=>'eq','value'=>'1'];
            $schema=[
                'header'=>[
                    ['key'=>'show_note','label'=>'Show observations','type'=>'boolean'],
                    ['key'=>'header_note','label'=>'Header observation','type'=>'text','visible_when'=>$condition],
                    ['key'=>'remarks','label'=>'Ordinary note','type'=>'text'],
                    ['key'=>'base_value','label'=>'Base measurement','type'=>'decimal','required'=>true],
                    ['key'=>'multiplier','label'=>'Monitoring multiplier','type'=>'decimal','required'=>true],
                    ['key'=>'header_total','label'=>'Calculated header value','type'=>'decimal','formula'=>'base_value * multiplier'],
                    ['key'=>'stock_factor','label'=>'Approved stock factor','type'=>'decimal','required'=>true],
                ],
                'tables'=>[
                    ['key'=>'observations','label'=>'Monitoring observations','min_rows'=>1,'max_rows'=>5,'columns'=>[
                        ['key'=>'observed','label'=>'Observed quantity','type'=>'decimal','required'=>true],
                        ['key'=>'adjusted','label'=>'Calculated observation','type'=>'decimal','formula'=>'observed * multiplier'],
                        ['key'=>'row_note','label'=>'Row observation','type'=>'text','visible_when'=>$condition],
                    ]],
                    ['key'=>'stock','label'=>'Protected production','min_rows'=>1,'max_rows'=>1,'columns'=>[
                        ['key'=>'stock_qty','label'=>'Production quantity','type'=>'decimal','required'=>true],
                        ['key'=>'stock_made','label'=>'Calculated production','type'=>'decimal','formula'=>'stock_qty * stock_factor'],
                        ['key'=>'lot_code','label'=>'Output code','type'=>'text','required'=>true],
                    ]],
                ],
                'summary'=>[
                    // Declaration order deliberately differs from MySQL's JSON key order.
                    ['key'=>'total_produced','label'=>'Production total','formula'=>'SUM(stock.stock_made)'],
                    ['key'=>'total_adjusted','label'=>'Monitoring total','formula'=>'SUM(observations.adjusted)'],
                ],
            ];
            $template=$config->publish($actor,['template_key'=>$prefix,'document_number'=>$prefix,'title'=>'Amendment regression form',
                'department_id'=>$department,'review_enabled'=>true,'schema'=>$schema,
                'process'=>['outputs'=>[['table'=>'stock','material_id'=>$material,'quantity_field'=>'stock_made','code_field'=>'lot_code','release_policy'=>'pending']]]]);
            $draft=$records->saveDraft($actor,['form_version_id'=>$template,
                'production_date'=>(new \DateTimeImmutable('now',new \DateTimeZone('Asia/Manila')))->format('Y-m-d'),
                'header'=>['show_note'=>true,'header_note'=>'Original header observation','remarks'=>'Ordinary note','base_value'=>'3','multiplier'=>'2','stock_factor'=>'2'],
                'tables'=>['observations'=>[['observed'=>'4','row_note'=>'Original first observation'],['observed'=>'5','row_note'=>'Original second observation']],
                    'stock'=>[['stock_qty'=>'2','lot_code'=>$prefix.'_lot']]]]);
            $posted=$records->submit($actor,$draft['id'],['version'=>$draft['version'],'operation_id'=>Values::uuid()]);
            $id=$posted['id'];$version=(int)$posted['version'];
            $lot=$db->table('material_lots')->where('code',$prefix.'_lot')->get()->getRowArray();
            $stockState=fn()=>[
                'lot'=>$db->table('material_lots')->where('id',$lot['id'])->get()->getRowArray(),
                'balance'=>$db->table('inventory_balances')->where('lot_id',$lot['id'])->get()->getRowArray(),
                'ledger'=>$db->table('stock_ledger')->where('lot_id',$lot['id'])->orderBy('id')->get()->getResultArray(),
            ];
            $originalStock=Values::fingerprint($stockState());
            $followup->review($actor,$id,['version'=>$version,'action'=>'approved','position'=>'Regression reviewer','remarks'=>'Review before controlled amendments.']);
            $pending=fn()=>in_array($id,array_column($queries->reviews($actor,['status'=>'pending','search'=>['value'=>$prefix],'length'=>100])['data'],'id'),true);
            $this->check(!$pending(),'Initial reviewed version unexpectedly awaits review.');

            $readAudit=function(string $operation)use($db,$id):array{
                $stored=$db->table('record_amendments')->where(['id'=>$operation,'record_id'=>$id])->get()->getRowArray();
                $this->check($stored!==null,'Committed amendment has no retained history.');
                return Values::decode($stored['changes_json']);
            };
            $auditFields=function(array $audit):array{
                $fields=[];
                foreach($audit['fields'] as $field){
                    $key=$field['scope'].':'.$field['row_index'].':'.$field['key'];
                    $this->check(!isset($fields[$key]),'A persisted field change appears twice in the amendment audit.');
                    $fields[$key]=['before'=>$field['before'],'after'=>$field['after']];
                }
                return $fields;
            };
            $historyCount=fn()=>$db->table('record_amendments')->where('record_id',$id)->countAllResults();
            $auditCount=fn()=>$db->table('audit_logs')->where(['target'=>$id,'action'=>'record.amend'])->countAllResults();

            $hide=['version'=>$version,'operation_id'=>Values::uuid(),'reason'=>'Remove visibility after correction',
                'changes'=>[['scope'=>'header','key'=>'show_note','value'=>false]]];
            $hidden=$corrections->amend($actor,$id,$hide);$version=(int)$hidden['version'];
            $record=$records->get($actor,$id);$audit=$readAudit($hide['operation_id']);
            $expected=[
                'header:0:show_note'=>['before'=>true,'after'=>false],
                'header:0:header_note'=>['before'=>'Original header observation','after'=>null],
                'row:1:row_note'=>['before'=>'Original first observation','after'=>null],
                'row:2:row_note'=>['before'=>'Original second observation','after'=>null],
            ];
            $this->check(Values::fingerprint($auditFields($audit))===Values::fingerprint($expected),'Conditional normalization lost original header or row values from amendment history.');
            $this->check($record['header']['header_note']===null&&$record['rows'][0]['row_note']===null&&$record['rows'][1]['row_note']===null,'Conditional amendment did not persist normalized fields.');
            $globalAudit=$db->table('audit_logs')->where(['target'=>$id,'action'=>'record.amend'])->orderBy('id','DESC')->get(1)->getRowArray();
            $this->check(Values::fingerprint(Values::decode($globalAudit['payload'])['fields'])===Values::fingerprint($audit['fields']),'Global audit differs from retained amendment history.');
            $this->check($pending(),'Amendment did not return the new record version to optional review.');
            $this->check($corrections->amend($actor,$id,$hide)===$hidden&&$historyCount()===1&&$auditCount()===1,'Identical amendment replay duplicated changes or history.');

            $noop=['version'=>$version,'operation_id'=>Values::uuid(),'reason'=>'Attempt to change hidden content',
                'changes'=>[['scope'=>'header','key'=>'header_note','value'=>'Not persisted'],['scope'=>'row','row_index'=>1,'key'=>'row_note','value'=>'Also not persisted']]];
            $before=Values::fingerprint($records->get($actor,$id));$histories=$historyCount();$audits=$auditCount();
            $this->rejects(fn()=>$corrections->amend($actor,$id,$noop),\DomainException::class,'A normalization no-op was accepted as a controlled amendment.');
            $this->check(Values::fingerprint($records->get($actor,$id))===$before&&$historyCount()===$histories&&$auditCount()===$audits,'A rejected no-op changed the record version or audit history.');
            $this->check(!$db->table('stock_operations')->where('id',$noop['operation_id'])->countAllResults(),'A rejected no-op retained a successful operation receipt.');

            $ordinary=['version'=>$version,'operation_id'=>Values::uuid(),'reason'=>'Correct ordinary note',
                'changes'=>[['scope'=>'header','key'=>'remarks','value'=>'Corrected ordinary note']]];
            $changed=$corrections->amend($actor,$id,$ordinary);$version=(int)$changed['version'];
            $this->check($auditFields($readAudit($ordinary['operation_id']))===['header:0:remarks'=>['before'=>'Ordinary note','after'=>'Corrected ordinary note']],'Ordinary field amendment history changed unexpectedly.');

            $formula=['version'=>$version,'operation_id'=>Values::uuid(),'reason'=>'Correct monitoring multiplier',
                'changes'=>[['scope'=>'header','key'=>'multiplier','value'=>'3']]];
            $calculated=$corrections->amend($actor,$id,$formula);$version=(int)$calculated['version'];
            $audit=$readAudit($formula['operation_id']);$record=$records->get($actor,$id);
            $expected=[
                'header:0:multiplier'=>['before'=>'2','after'=>'3'],
                'header:0:header_total'=>['before'=>'6.000000','after'=>'9.000000'],
                'row:1:adjusted'=>['before'=>'8.000000','after'=>'12.000000'],
                'row:2:adjusted'=>['before'=>'10.000000','after'=>'15.000000'],
            ];
            $this->check(Values::fingerprint($auditFields($audit))===Values::fingerprint($expected),'Calculated header or row changes are missing from amendment history.');
            $this->check($audit['summary_before']['total_adjusted']==='18.000000'&&$audit['summary_after']['total_adjusted']==='27.000000'&&Values::fingerprint($record['summary'])===Values::fingerprint($audit['summary_after']),'Calculated summaries do not match the retained before/after audit.');
            $this->check($record['header']['header_total']==='9.000000'&&$record['rows'][0]['adjusted']==='12.000000'&&$record['rows'][1]['adjusted']==='15.000000','Audited formula changes differ from persisted values.');

            $before=Values::fingerprint($records->get($actor,$id));$histories=$historyCount();$audits=$auditCount();
            foreach([
                ['scope'=>'header','key'=>'stock_factor','value'=>'3'],
                ['scope'=>'row','row_index'=>3,'key'=>'stock_qty','value'=>'4'],
                ['scope'=>'row','row_index'=>3,'key'=>'lot_code','value'=>$prefix.'_replacement'],
                ['scope'=>'row','row_index'=>1,'key'=>'adjusted','value'=>'99'],
            ] as $protected){
                $payload=['version'=>$version,'operation_id'=>Values::uuid(),'reason'=>'Protected amendment rejection',
                    'changes'=>[['scope'=>'header','key'=>'remarks','value'=>'Must roll back'],$protected]];
                $this->rejects(fn()=>$corrections->amend($actor,$id,$payload),Conflict::class,'Stock/genealogy or directly calculated field accepted an amendment.');
            }
            $this->rejects(fn()=>$corrections->amend($actor,$id,['version'=>$posted['version'],'operation_id'=>Values::uuid(),'reason'=>'Stale request',
                'changes'=>[['scope'=>'header','key'=>'remarks','value'=>'Stale note']]]),Conflict::class,'A stale record version accepted an amendment.');
            $this->check(Values::fingerprint($records->get($actor,$id))===$before&&$historyCount()===$histories&&$auditCount()===$audits,'Rejected protected/stale changes partially modified the record or history.');
            $this->check(Values::fingerprint($stockState())===$originalStock&&(new InventoryService($db))->reconcile($actor)['reconciled'],'Monitoring amendments changed posted stock or its ledger.');
            $this->check($record['status']==='submitted'&&$pending(),'Controlled amendment changed official posting or skipped current-version review.');

            CLI::write('Complete amendment history passed: conditional removals, normalized no-ops, formula cascades, idempotent replay, review versions and protected stock.','green');
            return EXIT_SUCCESS;
        }catch(\Throwable $error){
            CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;
        }
    }
}
