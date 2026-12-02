<?php
namespace Config;
class AuthGroups extends \CodeIgniter\Shield\Config\AuthGroups
{
    public string $defaultGroup = 'personnel';
    public array $groups = [
        'admin'=>['title'=>'Administrator','description'=>'Configuration and operational administration'],
        'personnel'=>['title'=>'Production personnel','description'=>'Assigned data entry'],
        'qa'=>['title'=>'Quality officer','description'=>'Quality release and optional review'],
        'supervisor'=>['title'=>'Supervisor','description'=>'Optional checks and reviews'],
        'junior_supervisor'=>['title'=>'Junior supervisor','description'=>'Optional checking'],
        'senior_supervisor'=>['title'=>'Senior supervisor','description'=>'Optional review and approval'],
        'warehouse'=>['title'=>'Warehouse personnel','description'=>'Stock operations and distribution'],
        'auditor'=>['title'=>'Auditor','description'=>'Read-only records and genealogy'],
    ];
    public array $permissions = [
        'ppm.read'=>'Read production records and lots','ppm.submit'=>'Submit production records',
        'ppm.configure'=>'Configure master data and templates','ppm.qa'=>'Apply material quality status',
        'ppm.review'=>'Record optional review actions','ppm.manage'=>'Administer accounts',
        'ppm.inventory'=>'Operate inventory','ppm.adjust'=>'Authorize stock adjustments and wastage','ppm.dispatch'=>'Dispatch configured finished products','ppm.recall'=>'Investigate affected lots and shipments','ppm.amend'=>'Record controlled amendments','ppm.audit'=>'View audit history',
    ];
    public array $matrix = [
        'admin'=>['ppm.*'],'personnel'=>['ppm.read','ppm.submit'],
        'qa'=>['ppm.read','ppm.qa','ppm.review','ppm.recall','ppm.amend'],'supervisor'=>['ppm.read','ppm.review'],
        'junior_supervisor'=>['ppm.read','ppm.review'],'senior_supervisor'=>['ppm.read','ppm.review'],
        'warehouse'=>['ppm.read','ppm.inventory','ppm.dispatch'],'auditor'=>['ppm.read','ppm.audit'],
    ];
}
