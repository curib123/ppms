<?php
namespace App\Commands;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;
use App\Modules\Core\Values;
use App\Modules\Forms\{ConfigurationService, PaperLayout};

final class BrowserFixture extends BaseCommand
{
    protected $group='PPMS';
    protected $name='ppm:browser-fixture';
    protected $description='Prepare browser test templates in a disposable ppms_test database.';
    public function run(array $params)
    {
        $db=db_connect();
        if(!str_starts_with((string)$db->getDatabase(),'ppms_test')||getenv('PPMS_INTEGRATION_TEST')!=='1'){CLI::error('Disposable test database required.');return EXIT_ERROR;}
        try{
            $actor=auth()->getProvider()->findByCredentials(['email'=>'admin@example.test']);
            if(!$actor||!$actor->can('ppm.configure'))throw new \RuntimeException('Test administrator missing.');
            $service=new ConfigurationService($db);
            $dept=(int)$db->table('departments')->where('code','egg')->get()->getRowArray()['id'];
            $other=(int)$db->table('departments')->where('code','peanut')->get()->getRowArray()['id'];
            $raw=$service->master($actor,'materials',['code'=>'BROWSER_RAW','name'=>'Browser raw material','unit'=>'kg']);
            $finished=$service->master($actor,'materials',['code'=>'BROWSER_FINISHED','name'=>'Browser finished product','unit'=>'kg']);
            // Quality assurance acceptance uses its own material so its specifications, inspections and holds
            // never touch the lots the production tests count.
            $qaMaterial=$service->master($actor,'materials',['code'=>'BROWSER_QA','name'=>'Browser QA material','unit'=>'kg']);
            $qaProduct=$service->master($actor,'materials',['code'=>'BROWSER_QA_PRODUCT','name'=>'Browser QA product','unit'=>'kg']);
            $qty=['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true];
            $code=['key'=>'code','label'=>'Output lot code','type'=>'text','required'=>true];
            $lot=['key'=>'source','label'=>'Source lot','type'=>'lot_reference','required'=>true];
            $header=[['key'=>'remarks','label'=>'Remarks','type'=>'text','required'=>false]];
            $summary=[['key'=>'total','label'=>'Total quantity','op'=>'SUM','column'=>'qty']];
            $service->publish($actor,['template_key'=>'browser_receipt','document_number'=>'TEST-BROWSER-1','title'=>'Browser receipt','department_id'=>$dept,'schema'=>['header'=>$header,'columns'=>[$qty,$code],'summary'=>$summary],'process'=>['outputs'=>[['material_id'=>$raw,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'released']]]]);
            $service->publish($actor,['template_key'=>'browser_transform','document_number'=>'TEST-BROWSER-2','title'=>'Browser transformation','department_id'=>$dept,'schema'=>['header'=>$header,'columns'=>[$lot,$qty,$code],'summary'=>$summary],'process'=>['inputs'=>[['material_id'=>$raw,'lot_field'=>'source','quantity_field'=>'qty']],'outputs'=>[['material_id'=>$finished,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'released']]],'review_enabled'=>true]);
            // Neither form asks for an inspection: a lot is available as soon as the record is submitted.
            $service->publish($actor,['template_key'=>'browser_qa_receipt','document_number'=>'TEST-BROWSER-QA-1','title'=>'Browser QA receipt','department_id'=>$dept,'schema'=>['header'=>$header,'columns'=>[$qty,$code],'summary'=>$summary],'process'=>['outputs'=>[['material_id'=>$qaMaterial,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'pending']]]]);
            $service->publish($actor,['template_key'=>'browser_qa_use','document_number'=>'TEST-BROWSER-QA-2','title'=>'Browser QA consumption','department_id'=>$dept,'schema'=>['header'=>$header,'columns'=>[$lot,$qty,$code],'summary'=>$summary],'process'=>['inputs'=>[['material_id'=>$qaMaterial,'lot_field'=>'source','quantity_field'=>'qty']],'outputs'=>[['material_id'=>$qaProduct,'quantity_field'=>'qty','code_field'=>'code','release_policy'=>'pending']]]]);
            $service->publish($actor,['template_key'=>'browser_restricted','document_number'=>'TEST-BROWSER-3','title'=>'Browser restricted department','department_id'=>$other,'schema'=>['columns'=>[$qty]]]);
            $catalog = Values::decode(file_get_contents(APPPATH . 'Database/Seeds/source-forms.json'));
            $legacy = Values::decode(file_get_contents(ROOTPATH . 'tests/fixtures/legacy-egg-yolk.json'))['schema'];
            $service->publish($actor, [
                'template_key' => 'browser_legacy_eggyolk',
                'document_number' => 'TEST-BROWSER-4',
                'title' => 'Browser legacy eggyolk',
                'department_id' => $dept,
                'schema' => $legacy,
            ]);
            $service->publish($actor, [
                'template_key' => 'browser_worksheet_eggyolk',
                'document_number' => 'TEST-BROWSER-5',
                'title' => 'Browser Egg Yolk worksheet',
                'department_id' => $dept,
                'schema' => PaperLayout::worksheetSchema($legacy, null),
            ]);
            foreach ($catalog as $key => $form) {
                if ($form['department'] !== 'egg') {
                    continue;
                }
                $service->publish($actor, [
                    'template_key' => $key,
                    'department_id' => $dept,
                ] + $form);
            }
            CLI::write('Browser fixtures created.','green');return EXIT_SUCCESS;
        }catch(\Throwable $e){CLI::error($e->getMessage());CLI::error($e->getTraceAsString());return EXIT_ERROR;}
    }
}
