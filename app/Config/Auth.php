<?php
namespace Config;
class Auth extends \CodeIgniter\Shield\Config\Auth
{
    public bool $allowRegistration = false;
    public bool $allowMagicLinkLogins = false;
}
