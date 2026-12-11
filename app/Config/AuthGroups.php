<?php

declare(strict_types=1);

namespace Config;

use CodeIgniter\Shield\Config\AuthGroups as ShieldAuthGroups;

class AuthGroups extends ShieldAuthGroups
{
    public const ADMIN_ROLE = 'admin';
    public const ALL_DEPARTMENTS = 'ppm.departments.all';
    public const MANAGE_REVIEW_WORKFLOWS = 'ppm.review.configure';
    public const PLANT_WIDE_PERMISSIONS = ['ppm.configure', 'ppm.audit'];

    public string $defaultGroup = 'personnel';

    // RoleSettings supplies both properties from the database.
    public array $groups = [];
    public array $matrix = [];

    public array $permissions = [
        'ppm.read' => 'Sign in and read production records and lots',
        'ppm.submit' => 'Submit production records',
        'ppm.configure' => 'Configure plant-wide master data and templates',
        'ppm.review' => 'Record optional review actions',
        self::MANAGE_REVIEW_WORKFLOWS => 'Manage document review workflows',
        'ppm.manage' => 'Administer accounts and roles',
        'ppm.evaluate' => 'Evaluate submitted records',
        'ppm.check' => 'Check submitted records',
        'ppm.approve' => 'Record optional approval of submitted records',
        'ppm.amend' => 'Record controlled amendments',
        'ppm.reverse' => 'Reverse a submitted record and retire the lots it made',
        'ppm.audit' => 'View plant-wide audit history',
        self::ALL_DEPARTMENTS => 'Access records across all departments',
    ];
}
