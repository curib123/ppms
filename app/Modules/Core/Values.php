<?php
declare(strict_types=1);
namespace App\Modules\Core;

use DomainException;

final class Values
{
    public static function uuid(?string $value=null): string
    {
        if ($value !== null) {
            if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD',$value)) throw new DomainException('Invalid UUID.');
            return strtolower($value);
        }
        $bytes=random_bytes(16);
        $bytes[6]=chr((ord($bytes[6])&15)|64);
        $bytes[8]=chr((ord($bytes[8])&63)|128);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($bytes),4));
    }
    public static function quantity(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) throw new DomainException('Quantities must be decimal strings.');
        $v=(string)$value;
        if (!preg_match('/^(?:0|[1-9][0-9]{0,11})(?:\.[0-9]{1,6})?$/D',$v) || bccomp($v,'0',6)<=0) throw new DomainException('Quantity must be positive with up to six decimals.');
        return bcadd($v,'0',6);
    }
    public static function date(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$value,$m) || !checkdate((int)$m[2],(int)$m[3],(int)$m[1])) throw new DomainException('Invalid date.');
        return $value;
    }
    /** JSON object member ordering is not semantic. Arrays retain positional order. */
    public static function canonical(mixed $value): mixed
    {
        if(!is_array($value))return $value;
        foreach($value as $key=>$item)$value[$key]=self::canonical($item);
        if(!array_is_list($value))ksort($value,SORT_STRING);
        return $value;
    }
    public static function fingerprint(array $value): string
    {
        return hash('sha256',self::json(self::canonical($value)));
    }
    public static function json(mixed $value): string { return json_encode($value,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE); }
    public static function decode(string $value): array {
        $decoded=json_decode($value,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($decoded))throw new DomainException('Expected a JSON object or array.');
        return $decoded;
    }
    public static function text(mixed $value,int $limit=180): string
    {
        if (!is_string($value) || trim($value)==='' || mb_strlen($value)>$limit) throw new DomainException('Invalid or missing text.');
        return trim($value);
    }
}
