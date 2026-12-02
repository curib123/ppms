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
        'document_controller'=>['title'=>'Document controller','description'=>'Controlled templates and reference data'],
        'plant_manager'=>['title'=>'Plant manager','description'=>'Plant-wide reporting, optional approvals and recalls'],
        'team_leader'=>['title'=>'Team leader','description'=>'Assigned-department production and optional review'],
    ];
    public array $permissions = [
        'ppm.read'=>'Read production records and lots','ppm.submit'=>'Submit production records',
        'ppm.configure'=>'Configure master data and templates','ppm.qa'=>'Inspect and release material quality',
        'ppm.specify'=>'Publish immutable quality specifications','ppm.corrective'=>'Update assigned corrective actions',
        'ppm.review'=>'Record optional review actions','ppm.manage'=>'Administer accounts',
        'ppm.evaluate'=>'Evaluate submitted records','ppm.check'=>'Check submitted records','ppm.approve'=>'Record optional approval of submitted records',
        'ppm.inventory'=>'Operate inventory','ppm.adjust'=>'Authorize stock adjustments and wastage','ppm.dispatch'=>'Dispatch configured finished products','ppm.recall'=>'Investigate affected lots and shipments','ppm.amend'=>'Record controlled amendments','ppm.audit'=>'View audit history',
    ];
    public array $matrix = [
        'admin'=>['ppm.*'],'personnel'=>['ppm.read','ppm.submit','ppm.corrective'],
        'qa'=>['ppm.read','ppm.qa','ppm.specify','ppm.corrective','ppm.review','ppm.evaluate','ppm.recall','ppm.amend'],'supervisor'=>['ppm.read','ppm.review','ppm.check','ppm.corrective'],
        'junior_supervisor'=>['ppm.read','ppm.review','ppm.check','ppm.corrective'],'senior_supervisor'=>['ppm.read','ppm.review','ppm.approve','ppm.corrective'],
        'warehouse'=>['ppm.read','ppm.inventory','ppm.dispatch','ppm.corrective'],'auditor'=>['ppm.read','ppm.audit'],
        'document_controller'=>['ppm.read','ppm.configure'],
        'plant_manager'=>['ppm.read','ppm.review','ppm.approve','ppm.recall','ppm.corrective'],
        'team_leader'=>['ppm.read','ppm.submit','ppm.review','ppm.corrective'],
    ];
}
