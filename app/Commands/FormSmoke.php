<?php
namespace App\Commands;
use CodeIgniter\CLI\{BaseCommand,CLI};
use App\Modules\Core\{Values,Conflict};
use App\Modules\Forms\ConfigurationService;
use App\Modules\Production\{RecordService,CorrectionService};
use App\Modules\Inventory\InventoryService;
use App\Modules\Reporting\QueryService;

/** Verifies multi-table posting and formula-based stock with real MySQL transactions. */
final class FormSmoke extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:form-smoke';
    protected $description='Verify multi-table forms and calculated stock on a disposable MySQL database.';
    private function check(bool $ok,string $message):void{if(!$ok)throw new \RuntimeException($message);}
    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){CLI::error('Use a disposable ppms_test* database and PPMS_INTEGRATION_TEST=1.');return EXIT_ERROR;}
        $actor=new class {
            public int $id=1;public string $username='form-integration';
            public function can(string $p):bool{return true;}public function inGroup(string ...$g):bool{return true;}
            public function isActivated():bool{return true;}public function isBanned():bool{return false;}
        };
        try{
            $config=new ConfigurationService($db);$records=new RecordService($db);$prefix='forms_'.bin2hex(random_bytes(4));
            $dept=$config->master($actor,'departments',['code'=>$prefix,'name'=>'Form engine test']);
            $material=$config->master($actor,'materials',['code'=>$prefix,'name'=>'Calculated output','unit'=>'kg']);
            $schema=['header'=>[['key'=>'factor','label'=>'Factor','type'=>'decimal','default'=>'2']],
                'tables'=>[
                    ['key'=>'batches','label'=>'Batches','min_rows'=>1,'max_rows'=>5,'columns'=>[
                        ['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true,'group'=>'Measurement'],
                        ['key'=>'made','label'=>'Calculated weight','type'=>'decimal','formula'=>'qty * factor','required'=>true,'group'=>'Measurement'],
                        ['key'=>'damaged','label'=>'Damaged','type'=>'boolean'],
                        ['key'=>'reason','label'=>'Damage reason','type'=>'text','required'=>true,'visible_when'=>['field'=>'damaged','operator'=>'eq','value'=>'1']]
                    ]],
                    ['key'=>'notes','label'=>'Notes','columns'=>[['key'=>'note','label'=>'Operator note','type'=>'text']]]
                ],'summary'=>[['key'=>'total','label'=>'Total','formula'=>'SUM(batches.made)']]];
            $template=$config->publish($actor,['template_key'=>$prefix,'document_number'=>'FORM-TEST','title'=>'Calculated multi-table test','department_id'=>$dept,'schema'=>$schema,
                'process'=>['outputs'=>[['table'=>'batches','material_id'=>$material,'quantity_field'=>'made','quantity_factor'=>'1.25','code_rule'=>['prefix'=>strtoupper($prefix),'date_format'=>'Ymd','digits'=>4],'release_policy'=>'released']]]]);
            $payload=['id'=>Values::uuid(),'operation_id'=>Values::uuid(),'form_version_id'=>$template,'production_date'=>'2026-12-02','header'=>[],
                'tables'=>['batches'=>[['qty'=>'3.5','made'=>'999','damaged'=>'0','reason'=>'client hidden value'],['qty'=>'2','damaged'=>'0']],'notes'=>[['note'=>'Operator entry']]]];
            $draft=$records->saveDraft($actor,$payload);$this->check($records->saveDraft($actor,$payload)===$draft,'Multi-table draft retry changed result.');
            $this->check($draft['preview']['summary']['total']==='11.000000','Server calculation preview incorrect.');
            $posted=$records->submit($actor,$draft['id'],['version'=>$draft['version'],'operation_id'=>Values::uuid()]);
            $record=$records->get($actor,$draft['id']);
            $this->check($record['tables']['batches'][0]['made']==='7.000000'&&$record['tables']['batches'][0]['reason']===null,'Computed or hidden field trusted client data.');
            $this->check(count($record['tables']['notes'])===1&&$posted['summary']['total']==='11.000000','Table persistence or summary incorrect.');
            $events=$db->table('production_events')->where('record_id',$draft['id'])->get()->getResultArray();
            $this->check(count($events)===2&&$events[0]['table_key']==='batches','Monitoring notes generated a stock event.');
            $lots=$db->table('material_lots l')->select('l.code,b.quantity')->join('inventory_balances b','b.lot_id=l.id')->where('l.material_id',$material)->orderBy('l.code')->get()->getResultArray();
            $this->check(count($lots)===2&&str_ends_with($lots[0]['code'],'0001')&&str_ends_with($lots[1]['code'],'0002'),'Generated production codes not sequential.');
            $this->check($lots[0]['quantity']==='8.750000'&&$lots[1]['quantity']==='5.000000','Approved unit conversion not applied.');
            $correction=new CorrectionService($db);
            try{$correction->amend($actor,$draft['id'],['version'=>$posted['version'],'operation_id'=>Values::uuid(),'reason'=>'Invalid stock formula amendment','changes'=>[['scope'=>'header','key'=>'factor','value'=>'3']]]);throw new \RuntimeException('Formula ancestor amendment changed stock.');}catch(Conflict){}
            $corrected=$correction->amend($actor,$draft['id'],['version'=>$posted['version'],'operation_id'=>Values::uuid(),'reason'=>'Correct note','changes'=>[['scope'=>'row','row_index'=>3,'key'=>'note','value'=>'Corrected entry']]]);
            $this->check($records->get($actor,$draft['id'])['tables']['notes'][0]['note']==='Corrected entry','Table-specific amendment failed.');
            $bad=$records->saveDraft($actor,['form_version_id'=>$template,'production_date'=>'2026-12-02','header'=>[],'tables'=>['batches'=>[['qty'=>'1','damaged'=>'1']]]]);
            try{$records->submit($actor,$bad['id'],['version'=>$bad['version']]);throw new \RuntimeException('Conditional required field was bypassed.');}catch(\DomainException){}
            $this->check($records->get($actor,$bad['id'])['status']==='draft'&&$db->table('production_events')->where('record_id',$bad['id'])->countAllResults()===0,'Invalid form did not roll back.');
            $this->check((new InventoryService($db))->reconcile($actor)['reconciled'],'Calculated stock ledger did not reconcile.');

            // Emulate persisted data from a publication that raced with a department archive.
            $db->table('departments')->where('id', $dept)->update(['active' => 0]);
            $queries = new QueryService($db);
            $this->check(!in_array($template, array_map('intval', array_column($queries->templates($actor), 'id')), true),
                'A published form from an archived department appeared in the current catalog.');
            try {
                $records->saveDraft($actor, array_replace($payload, ['id' => Values::uuid(), 'operation_id' => Values::uuid()]));
                throw new \RuntimeException('An archived department accepted a new production draft.');
            } catch (Conflict) {}
            $this->check((int) $records->template($actor, $template)['id'] === $template
                && $records->get($actor, $draft['id'])['status'] === 'submitted', 'Archiving a department hid existing production history.');
            CLI::write('MySQL multi-table forms, server formulas, conditions, sequential codes, conversions and protected amendments passed.','green');return EXIT_SUCCESS;
        }catch(\Throwable $error){CLI::error($error->getMessage());CLI::error($error->getTraceAsString());return EXIT_ERROR;}
    }
}
