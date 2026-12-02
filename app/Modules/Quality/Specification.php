<?php
declare(strict_types=1);
namespace App\Modules\Quality;

use App\Modules\Core\Values;
use DomainException;

/** Restricted acceptance criteria. Values are compared, never executed. */
final class Specification
{
    public static function criteria(mixed $criteria): array
    {
        if (!is_array($criteria) || !array_is_list($criteria) || !$criteria || count($criteria)>100) throw new DomainException('Add between 1 and 100 quality checks.');
        $result=[]; $keys=[];
        foreach ($criteria as $item) {
            if (!is_array($item)) throw new DomainException('Invalid quality check.');
            $key=$item['key']??'';
            if (!is_string($key) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D',$key) || isset($keys[$key])) throw new DomainException('Quality check keys must be unique lowercase identifiers.');
            $keys[$key]=true;
            $check=['key'=>$key,'label'=>Values::text($item['label']??null,120),'type'=>$item['type']??'','unit'=>self::optionalText($item['unit']??'',30)];
            if ($check['type']==='decimal') {
                $check['min']=self::decimal($item['min']??null,true);
                $check['max']=self::decimal($item['max']??null,true);
                if ($check['min']===null && $check['max']===null) throw new DomainException('Numeric checks need a minimum or maximum.');
                if ($check['min']!==null && $check['max']!==null && bccomp($check['min'],$check['max'],6)>0) throw new DomainException('Minimum cannot exceed maximum.');
            } elseif ($check['type']==='select') {
                $options=$item['options']??[];
                if (!is_array($options) || !array_is_list($options) || !$options || count($options)>30) throw new DomainException('Choice checks need accepted values.');
                $check['options']=array_values(array_unique(array_map(static fn($v)=>Values::text($v,120),$options)));
            } else throw new DomainException('Quality checks must be numeric limits or accepted choices.');
            $result[]=$check;
        }
        return $result;
    }

    public static function evaluate(array $criteria, mixed $measurements): array
    {
        if (!is_array($measurements)) throw new DomainException('Enter all measurements.');
        $values=[]; $results=[]; $passed=true;
        foreach ($criteria as $check) {
            $key=$check['key']; $value=$measurements[$key]??null;
            if ($value===null || $value==='') throw new DomainException($check['label'].' is required.');
            if ($check['type']==='decimal') {
                $value=self::decimal($value);
                $ok=($check['min']===null || bccomp($value,$check['min'],6)>=0) && ($check['max']===null || bccomp($value,$check['max'],6)<=0);
            } else {
                $value=Values::text($value,120);
                $ok=in_array($value,$check['options'],true);
            }
            $values[$key]=$value;
            $results[]=['key'=>$key,'label'=>$check['label'],'value'=>$value,'passed'=>$ok];
            $passed=$passed && $ok;
        }
        return ['measurements'=>$values,'results'=>$results,'passed'=>$passed];
    }

    private static function decimal(mixed $value,bool $optional=false): ?string
    {
        if ($optional && ($value===null || $value==='')) return null;
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^-?(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D',(string)$value)) throw new DomainException('Use numbers with at most six decimal places.');
        return bcadd((string)$value,'0',6);
    }

    public static function optionalText(mixed $value,int $limit): string
    {
        return $value===null || $value==='' ? '' : Values::text($value,$limit);
    }
}
