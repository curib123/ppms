<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Modules\Forms\{Formula,PaperLayout,Schema,SheetLayout};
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
verify(count($catalog)===26,'Source catalog must contain the 26 production forms.');
foreach($catalog as $key=>$item){
    $definition=Schema::definition($item['schema']);
    verify(SheetLayout::forSchema($definition)!==null,'Source form is not drawn by its sheet: '.$key);
    verify($definition===Schema::definition($definition),'Publishing a source form must not change its definition: '.$key);
}
verify(array_column(array_filter($catalog,static fn($item)=>!empty($item['reserved'])),'document_number')===['PPM-005','PPM-006'],
    'PPM-005 and PPM-006 are reserved numbers and must not be seeded for use.');
$eggPreparation = array_column(Schema::tables(Schema::definition($catalog['egg_preparation']['schema'])), 'columns', 'key');
$eggWhiteFields = array_column($eggPreparation['eggwhites'], null, 'key');
$eggYolkFields = array_column($eggPreparation['eggyolks'], null, 'key');
verify($eggWhiteFields['production_code']['label'] === 'Pail production code'
    && $eggWhiteFields['pitcher_code']['label'] === 'Pitcher production code',
    'PPM-001 must capture the pail and pitcher production codes separately.');
verify(Schema::values($eggPreparation['eggwhites'], ['white_damaged'=>'0.25'], null)['white_damaged'] === '0.25'
    && Schema::values($eggPreparation['eggyolks'], ['yolk_damaged'=>'0.50'], null)['yolk_damaged'] === '0.50'
    && $eggWhiteFields['white_damaged']['unit'] === 'kg' && $eggYolkFields['yolk_damaged']['unit'] === 'kg',
    'PPM-001 waste weights must accept fractions of a kilogram.');

// A sheet is only used while it still draws every input and line of its form.
$sugar = Schema::definition($catalog['sugar']['schema']);
$added = $sugar;
$added['tables'][0]['columns'][] = ['key'=>'batch_note', 'label'=>'Batch note', 'type'=>'text'];
$removed = $sugar;
array_pop($removed['tables'][0]['columns']);
$longer = $sugar;
$longer['tables'][0]['max_rows']++;
verify(SheetLayout::forSchema($added) === null && SheetLayout::forSchema($removed) === null && SheetLayout::forSchema($longer) === null,
    'A revision with different inputs or lines must use the standard worksheet.');
reject(fn () => Schema::definition(array_replace($sugar, ['sheet'=>'../source-forms'])));
$tables = array_column(Schema::tables($sugar), null, 'key');
$entry = ['_table'=>'releases', 'qty'=>'12.5'];
$unused = ['_table'=>'releases', 'qty'=>' ', 'code'=>''];
verify(SheetLayout::trimRows($tables, [$unused, $entry, $unused, $unused]) === [$unused, $entry],
    'Unused lines before an entry hold its printed position; the unused tail is dropped.');
verify(SheetLayout::trimRows($tables, [$unused]) === [], 'An unused sheet stores no lines.');

// Checkmarks on the new Eggyolk sheet route quantities to the right totals.
$sheetYolk = Schema::definition($catalog['egg_yolk']['schema']);
$yolkTables = array_column(Schema::tables($sheetYolk), null, 'key');
$entries = [['_table'=>'ric', 'qty'=>'2.50', 'storage'=>'Chilled'], ['_table'=>'wic', 'wic_qty'=>'3.25', 'wic_storage'=>'Frozen']];
$checked = array_map(static fn ($row) => Schema::values($yolkTables[$row['_table']]['columns'], $row, null) + ['_table'=>$row['_table']], $entries);
verify(Schema::summarize($sheetYolk['summary'], $checked) === ['total_chilled'=>'2.500000', 'total_frozen'=>'3.250000'],
    'Egg yolk totals must follow the storage checkmarks.');

// Records made on the earlier artwork layout of PPM-003 remain supported.
$legacy = json_decode(file_get_contents(__DIR__.'/fixtures/legacy-egg-yolk.json'),true,512,JSON_THROW_ON_ERROR);
$eggYolk = Schema::definition($legacy['schema']);
$temperatureFields = array_column(Schema::columns($eggYolk), 'type', 'key');
verify(($temperatureFields['ric_temp'] ?? null) === 'decimal' && ($temperatureFields['wic_temp'] ?? null) === 'decimal', 'PPM-003 must capture both chilled storage temperatures.');
$paper = PaperLayout::load($eggYolk['paper_layout']);
$tables = array_column(Schema::tables($eggYolk), null, 'key');
$ric = ['_table'=>'ric', 'ric_line'=>'18', 'qty'=>'2.50', 'storage'=>'Chilled'];
$wic = ['_table'=>'wic', 'wic_line'=>'26', 'wic_qty'=>'3.25', 'wic_storage'=>'Frozen'];
$positioned = PaperLayout::placeRows($paper, $tables, [$ric, ['_table'=>'ric', 'ric_line'=>'3', 'qty'=>''], $wic]);
verify($positioned === [$ric, $wic], 'Blank paper lines must be skipped without moving recorded lines.');
$unpositioned = $ric;
unset($unpositioned['ric_line']);
verify(PaperLayout::placeRows($paper, $tables, [$ric, $unpositioned])[0]['ric_line'] === '1', 'Assign the first free line to an unpositioned entry.');
reject(fn () => PaperLayout::placeRows($paper, $tables, [$ric, $ric]));
reject(fn () => PaperLayout::placeRows($paper, $tables, [array_replace($wic, ['wic_line'=>'27'])]));
$checkedRows = array_map(static fn ($row) => Schema::values($tables[$row['_table']]['columns'], $row, null) + ['_table'=>$row['_table']], $positioned);
$eggYolkTotals = Schema::summarize($eggYolk['summary'], $checkedRows);
verify($eggYolkTotals === ['total_chilled'=>'2.500000', 'total_frozen'=>'3.250000'], 'Paper checkmarks must route the quantities to the right totals.');
$customEggYolk = $eggYolk;
$customEggYolk['tables'][0]['columns'][] = ['key'=>'batch_note', 'label'=>'Batch note', 'type'=>'text'];
$customEggYolk['paper_columns'] = ['ric'=>['batch_note', 'qty', 'time']];
$customEggYolk = Schema::definition($customEggYolk);
$customPaper = PaperLayout::resolve($paper, $customEggYolk);
verify(array_slice(array_column($customPaper['pages'][0]['columns'], 'field'), 0, 3) === ['batch_note', 'qty', 'time'], 'New columns must appear in the selected paper order.');
verify(array_slice(array_column($customEggYolk['tables'][0]['columns'], 'key'), 0, 4) === ['ric_line', 'batch_note', 'qty', 'time'], 'PPMS must use the same underlying field order.');
verify($customPaper['pages'][0]['draw_grid'] && !$customPaper['pages'][1]['draw_grid'], 'Only the edited sheet should redraw its grid.');
verify(PaperLayout::placeRows($customPaper, array_column($customEggYolk['tables'], null, 'key'), [['_table'=>'ric','ric_line'=>'5','batch_note'=>'Measured']])[0]['batch_note'] === 'Measured', 'An added field must participate in personnel entry.');
$worksheet = PaperLayout::worksheetSchema($customEggYolk, null);
verify(!isset($worksheet['paper_layout'], $worksheet['paper_columns']) && $worksheet['summary'] === $eggYolk['summary'],
    'The worksheet revision must discard paper settings and retain the calculations.');
verify(array_slice(array_column($worksheet['tables'][0]['columns'], 'key'), 0, 3) === ['batch_note', 'qty', 'time']
    && !in_array('wic_line', array_column($worksheet['tables'][1]['columns'], 'key'), true),
    'The worksheet revision must retain field order and omit unused legacy line fields.');
$mappedWorksheet = PaperLayout::worksheetSchema($eggYolk, ['outputs'=>[['table'=>'ric', 'quantity_field'=>'ric_line']]]);
verify($mappedWorksheet['tables'][0]['columns'][0]['key'] === 'ric_line',
    'A legacy line used by material tracking must remain available to the mapping.');
$withLineSummary = $eggYolk;
$withLineSummary['summary'][] = ['key'=>'last_line', 'label'=>'Last line', 'op'=>'MAX', 'table'=>'ric', 'column'=>'ric_line'];
$withLineSummary = PaperLayout::worksheetSchema($withLineSummary, null);
verify($withLineSummary['tables'][0]['columns'][0]['key'] === 'ric_line' && !isset($withLineSummary['paper_layout']),
    'A legacy line used in a calculation must survive the worksheet conversion.');
reject(fn () => Schema::definition(array_replace($customEggYolk, ['paper_columns'=>['ric'=>['qty','qty']]])));
reject(fn () => Schema::definition(array_replace($eggYolk, ['paper_layout'=>'../source-forms'])));
echo "Form schema, source sheets, decimal formula, conditions, scoped summaries and amendment protections passed.\n";
