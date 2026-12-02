<?php
namespace Config;
class Filters extends \CodeIgniter\Config\Filters
{
    public array $aliases = [
        'csrf'=>\CodeIgniter\Filters\CSRF::class,
        'secureheaders'=>\CodeIgniter\Filters\SecureHeaders::class,
        'invalidchars'=>\CodeIgniter\Filters\InvalidChars::class,
        'forcehttps'=>\CodeIgniter\Filters\ForceHTTPS::class,
        // Use an application-owned alias: Shield's registrar supplies "session".
        'ppm-session'=>\App\Filters\SessionAccess::class,
        'tokens'=>\CodeIgniter\Shield\Filters\TokenAuth::class,
    ];
    public array $required = ['before'=>['forcehttps'],'after'=>[]];
    public array $globals = [
        'before'=>['invalidchars','csrf'=>['except'=>['api/v1/*']]],
        'after'=>['secureheaders'],
    ];
    public array $methods = [];
    public array $filters = [];
}
