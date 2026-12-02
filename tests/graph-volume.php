<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Modules\Traceability\Graph;

$count=10000;$start=microtime(true);$nodes=[];$edges=[];
for($i=0;$i<$count;$i++){$nodes[]=(string)$i;if($i)$edges[]=[(string)($i-1),(string)$i];}
if(!Graph::reachable('0',(string)($count-1),static fn($v)=>(int)$v<$count-1?[(string)((int)$v+1)]:[]))throw new RuntimeException('Deep genealogy traversal failed.');
if(Graph::remaining($nodes,$edges)!==[])throw new RuntimeException('Deep valid genealogy failed cycle audit.');
$edges[]=[(string)($count-1),'0'];
if(count(Graph::remaining($nodes,$edges))!==$count)throw new RuntimeException('Deep cycle was not detected.');
echo '10,000-node chain traversal and cycle audit passed in '.number_format(microtime(true)-$start,3)." seconds.\n";
