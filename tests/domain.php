<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Modules\Traceability\Graph;
use App\Modules\Forms\Schema;
use App\Modules\Core\Values;
function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
$adj=['a'=>['b','c'],'b'=>['d'],'c'=>['d'],'d'=>[]];
check(Graph::reachable('a','d',fn($v)=>$adj[$v]??[]),'BFS misses merged descendant');
check(!Graph::reachable('d','a',fn($v)=>$adj[$v]??[]),'BFS false reachability');
check(Graph::reachable('a','a',fn($v)=>$adj[$v]??[]),'Self link must be rejected');
check(Graph::remaining(['a','b','c','d'],[['a','b'],['a','c'],['b','d'],['c','d']])===[],'Valid DAG rejected');
check(count(Graph::remaining(['a','b','c'],[['a','b'],['b','c'],['c','a']]))===3,'Cycle not detected');
$uuid=Values::uuid();check(Values::uuid($uuid)===$uuid,'UUID round trip failed');
check(Values::quantity('123.456')==='123.456000','Fixed-point quantity normalization failed');
foreach(['0','-1','1.1234567','1e2','9999999999999'] as $v){try{Values::quantity($v);throw new RuntimeException('Accepted bad quantity: '.$v);}catch(DomainException){}}
$s=Schema::definition(['header'=>[],'columns'=>[['key'=>'qty','label'=>'Quantity','type'=>'decimal']],'summary'=>[['key'=>'total','label'=>'Total','op'=>'SUM','column'=>'qty'],['key'=>'avg','label'=>'Average','op'=>'AVERAGE','column'=>'qty']]]);
$r=Schema::summarize($s['summary'],[['qty'=>'1.25'],['qty'=>'2.50']]);
check($r['total']==='3.750000'&&$r['avg']==='1.875000','Aggregate calculation incorrect');
try{Schema::definition(['columns'=>[['key'=>'qty','label'=>'Quantity','type'=>'decimal']],'summary'=>[['key'=>'x','label'=>'Bad','op'=>'eval','column'=>'qty']]]);throw new RuntimeException('Accepted arbitrary formula.');}catch(DomainException){}
check(Values::fingerprint(['b'=>2,'a'=>['x'=>1,'w'=>2]])===Values::fingerprint(['a'=>['w'=>2,'x'=>1],'b'=>2]),'Object key order changed fingerprint.');
check(Values::fingerprint(['rows'=>[1,2]])!==Values::fingerprint(['rows'=>[2,1]]),'Ordered rows lost their order.');
echo "Domain tests passed.\n";
