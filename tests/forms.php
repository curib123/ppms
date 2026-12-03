<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Modules\Forms\{Formula,Schema};
function verify(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
function reject(callable $work):void{try{$work();throw new RuntimeException('Invalid form input accepted.');}catch(DomainException){}}
verify((new Formula('(1.25 + 2.75) * 3 / 2'))->calculate([])==='6.000000','Arithmetic precedence failed.');
verify((new Formula('0.1 + 0.2'))->calculate([])==='0.300000','Decimal arithmetic drifted.');
verify((new Formula('-3 + 2 * -4'))->calculate([])==='-11.000000','Unary arithmetic failed.');
reject(fn()=>new Formula('system(1)'));reject(fn()=>new Formula('1e3'));reject(fn()=>new Formula('1;2'));reject(fn()=>(new Formula('3 / 0'))->calculate([]));
$schema=Schema::definition([
    'header'=>[['key'=>'factor','label'=>'Factor','type'=>'decimal','default'=>'2']],
    'tables'=>[
        ['key'=>'received','label'=>'Received','min_rows'=>1,'columns'=>[
            ['key'=>'qty','label'=>'Quantity','type'=>'decimal','required'=>true,'group'=>'Measured'],
            ['key'=>'weight','label'=>'Weight','type'=>'decimal','formula'=>'qty * factor','group'=>'Measured'],
            ['key'=>'damaged','label'=>'Damaged','type'=>'boolean'],
            ['key'=>'reason','label'=>'Reason','type'=>'text','required'=>true,'visible_when'=>['field'=>'damaged','operator'=>'eq','value'=>'1']]
        ]],
        ['key'=>'released','label'=>'Released','columns'=>[['key'=>'used','label'=>'Used','type'=>'decimal']]]
    ],
    'summary'=>[
        ['key'=>'received_total','label'=>'Received','op'=>'SUM','column'=>'weight','table'=>'received'],
        ['key'=>'balance','label'=>'Balance','formula'=>'received_total - SUM(released.used)']
    ]
]);
$header=Schema::values($schema['header'],[],null);verify($header['factor']==='2','Default lost.');
$fields=$schema['tables'][0]['columns'];
$row=Schema::values($fields,['qty'=>'3.5','weight'=>'99999','damaged'=>'0','reason'=>'spoofed'],null,$header);
verify($row['weight']==='7.000000','Client calculated value trusted.');verify($row['reason']===null,'Hidden field was not cleared.');
reject(fn()=>Schema::values($fields,['qty'=>'3','damaged'=>'1'],null,$header));
$rows=[$row+['_table'=>'received'],['used'=>'1.25','_table'=>'released']];
$summary=Schema::summarize($schema['summary'],$rows,$header);
verify($summary['balance']==='5.750000','Scoped summary failed.');
$protected=Schema::protectedFields($schema,['weight']);verify(isset($protected['qty'],$protected['factor']),'Formula ancestors not protected.');
reject(fn()=>Schema::definition(['columns'=>[['key'=>'a','label'=>'A','type'=>'decimal','formula'=>'b'],['key'=>'b','label'=>'B','type'=>'decimal','formula'=>'a']]]));
reject(fn()=>Schema::definition(['columns'=>[['key'=>'a','label'=>'A','type'=>'decimal','formula'=>'unknown + 1']]]));
reject(fn()=>Schema::definition(['tables'=>[['key'=>'x','label'=>'X','min_rows'=>5,'max_rows'=>2,'columns'=>[['key'=>'a','label'=>'A','type'=>'text']]]]]));
reject(fn()=>Schema::definition(['tables'=>[['key'=>'x','label'=>'X','columns'=>[['key'=>'a','label'=>'A','type'=>'decimal']]],['key'=>'y','label'=>'Y','columns'=>[['key'=>'a','label'=>'A','type'=>'decimal']]]]]));
$catalog=json_decode(file_get_contents(dirname(__DIR__).'/app/Database/Seeds/source-forms.json'),true,512,JSON_THROW_ON_ERROR);
verify(count($catalog)===29,'Source catalog must contain 28 production forms and PI-001.');
foreach($catalog as $key=>$item){$definition=Schema::definition($item['schema']);verify(count(Schema::tables($definition))>0,'Missing source tables: '.$key);}
$eggYolk = Schema::definition($catalog['egg_yolk']['schema']);
$temperatureFields = array_column(Schema::columns($eggYolk), 'type', 'key');
verify(($temperatureFields['ric_temp'] ?? null) === 'decimal' && ($temperatureFields['wic_temp'] ?? null) === 'decimal', 'PPM-003 must capture both chilled storage temperatures.');
echo "Form schema, decimal formula, conditions, scoped summaries and amendment protections passed.\n";
