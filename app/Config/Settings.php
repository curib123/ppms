<?php

declare(strict_types=1);

namespace Config;

use App\Modules\Administration\RoleSettings;
use CodeIgniter\Settings\Config\Settings as BaseSettings;

class Settings extends BaseSettings
{
    public $handlers = ['roles', 'database'];

    public $roles = [
        'class' => RoleSettings::class,
        'writeable' => false,
    ];
}
