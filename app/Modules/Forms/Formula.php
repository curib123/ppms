<?php
declare(strict_types=1);
namespace App\Modules\Forms;

use DomainException;

/** Small decimal expression parser. No PHP, JavaScript or SQL evaluation. */
final class Formula
{
    private array $tokens=[];
    private int $position=0;
    private array $tree;

    public function __construct(string $expression)
    {
        if($expression===''||strlen($expression)>512)throw new DomainException('Formula must contain 1–512 characters.');
        $offset=0;
        while($offset<strlen($expression)){
            if(!preg_match('/\G\s*(\d+(?:\.\d+)?|[a-zA-Z][a-zA-Z0-9_]*(?:\.[a-z][a-z0-9_]*)?|[()+*\/-])\s*/A',$expression,$match,0,$offset))throw new DomainException('Formula contains an unsupported token.');
            $this->tokens[]=$match[1];$offset+=strlen($match[0]);
            if(count($this->tokens)>128)throw new DomainException('Formula is too complex.');
        }
        $this->tree=$this->expression(0);
        if($this->position!==count($this->tokens))throw new DomainException('Invalid formula syntax.');
    }

    public function references(): array
    {
        $out=[];$walk=function(array $node,bool $aggregate=false)use(&$walk,&$out):void{
            if($node[0]==='ref'){$out[$node[1]]=$aggregate?'aggregate':($out[$node[1]]??'value');return;}
            foreach(array_slice($node,1) as $child)if(is_array($child))$walk($child,$aggregate||$node[0]==='fn');
        };
        $walk($this->tree);return $out;
    }

    public function calculate(array $values,array $collections=[]): ?string
    {
        $value=$this->evaluate($this->tree,$values,$collections);
        return $value===null?null:bcadd($value,'0',6);
    }

    private function expression(int $depth): array
    {
        $left=$this->term($depth+1);
        while(in_array($this->peek(),['+','-'],true)){$op=$this->tokens[$this->position++];$left=[$op,$left,$this->term($depth+1)];}
        return $left;
    }
    private function term(int $depth): array
    {
        $left=$this->primary($depth+1);
        while(in_array($this->peek(),['*','/'],true)){$op=$this->tokens[$this->position++];$left=[$op,$left,$this->primary($depth+1)];}
        return $left;
    }
    private function primary(int $depth): array
    {
        if($depth>32)throw new DomainException('Formula nesting is too deep.');
        $token=$this->tokens[$this->position++]??null;
        if($token===null)throw new DomainException('Formula is incomplete.');
        if(in_array($token,['+','-'],true))return [$token==='-'?'neg':'pos',$this->primary($depth+1)];
        if($token==='('){$node=$this->expression($depth+1);$this->consume(')');return $node;}
        if(preg_match('/^\d+(?:\.\d+)?$/D',$token)){self::decimal($token);return ['number',$token];}
        if(preg_match('/^[a-zA-Z][a-zA-Z0-9_]*(?:\.[a-z][a-z0-9_]*)?$/D',$token)){
            if($this->peek()==='('){
                if(!in_array($token,['SUM','AVERAGE','COUNT','MIN','MAX'],true))throw new DomainException('Unsupported formula function.');
                $this->position++;$arg=$this->tokens[$this->position++]??'';
                if(!preg_match('/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)?$/D',$arg))throw new DomainException('Aggregate requires a field reference.');
                $this->consume(')');return ['fn',$token,['ref',$arg]];
            }
            return ['ref',$token];
        }
        throw new DomainException('Invalid formula operand.');
    }
    private function peek(): ?string{return $this->tokens[$this->position]??null;}
    private function consume(string $token):void{if(($this->tokens[$this->position++]??null)!==$token)throw new DomainException('Formula parentheses do not match.');}
    private static function decimal(mixed $v): string
    {
        if((!is_int($v)&&!is_string($v))||!preg_match('/^-?\d{1,24}(?:\.\d{1,12})?$/D',(string)$v))throw new DomainException('Formula requires a finite decimal value.');
        return (string)$v;
    }
    private function evaluate(array $n,array $values,array $collections): ?string
    {
        if($n[0]==='number')return $n[1];
        if($n[0]==='ref'){$v=$values[$n[1]]??null;return $v===null||$v===''?null:self::decimal($v);}
        if($n[0]==='fn'){
            $items=array_values(array_filter($collections[$n[2][1]]??[],static fn($v)=>$v!==null&&$v!==''));
            if($n[1]==='COUNT')return (string)count($items);
            if(!$items)return $n[1]==='SUM'?'0':null;
            $sum='0';$min=$max=self::decimal($items[0]);
            foreach($items as $v){$v=self::decimal($v);$sum=bcadd($sum,$v,12);if(bccomp($v,$min,12)<0)$min=$v;if(bccomp($v,$max,12)>0)$max=$v;}
            return match($n[1]){'SUM'=>$sum,'AVERAGE'=>bcdiv($sum,(string)count($items),12),'MIN'=>$min,'MAX'=>$max};
        }
        $left=$this->evaluate($n[1],$values,$collections);
        if($left===null)return null;
        if($n[0]==='neg')return bcsub('0',$left,12);
        if($n[0]==='pos')return $left;
        $right=$this->evaluate($n[2],$values,$collections);
        if($right===null)return null;
        if($n[0]==='/'&&bccomp($right,'0',12)===0)throw new DomainException('Formula divides by zero.');
        $result=match($n[0]){'+'=>bcadd($left,$right,12),'-'=>bcsub($left,$right,12),'*'=>bcmul($left,$right,12),'/'=>bcdiv($left,$right,12)};
        return self::decimal($result);
    }
}
