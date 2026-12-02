<?php
use CodeIgniter\Router\RouteCollection;
/** @var RouteCollection $routes */
$routes->setAutoRoute(false);
$routes->get('login','AuthController::login',['as'=>'login']);
$routes->post('login','AuthController::attempt');
$routes->post('logout','AuthController::logout',['filter'=>'session']);
$routes->group('', ['filter'=>'session'], static function($routes){
    $routes->get('/','Web\Ppm::dashboard');
    $routes->get('production','Web\Ppm::production');
    $routes->get('production/new/(:num)','Web\Ppm::newRecord/$1');
    $routes->get('production/record/(:segment)','Web\Ppm::record/$1');
    $routes->post('production/save','Web\Ppm::save');
    $routes->post('production/submit/(:segment)','Web\Ppm::submit/$1');
    $routes->post('production/review/(:segment)','Web\Ppm::review/$1');
    $routes->get('inventory','Web\Ppm::inventory');
    $routes->post('inventory/quality/(:segment)','Web\Ppm::quality/$1');
    $routes->get('traceability','Web\Ppm::traceability');
    $routes->get('traceability/search','Web\Ppm::traceSearch');
    $routes->get('traceability/page/(:segment)/(:segment)','Web\Ppm::tracePage/$1/$2');
    $routes->get('configuration','Web\Ppm::configuration');
    $routes->get('configuration/template/(:num)','Web\Ppm::editTemplate/$1');
    $routes->post('configuration/master','Web\Ppm::master');
    $routes->post('configuration/template','Web\Ppm::publish');
    $routes->get('reports','Web\Ppm::reports');
    $routes->get('reports/export','Web\Ppm::export');
    $routes->get('grid/(:segment)','Web\Ppm::grid/$1');
    $routes->get('audit/graph','Web\Ppm::graphAudit');
});
$routes->group('api/v1',static function($routes){
    $routes->post('auth/login','AuthController::token');
    $routes->group('', ['filter'=>'tokens'],static function($routes){
        $routes->post('auth/logout','AuthController::revoke');
        $routes->get('auth/me','Api\V1\Ppm::me');
        $routes->get('master-data','Api\V1\Ppm::master');
        $routes->get('templates','Api\V1\Ppm::templates');
        $routes->get('templates/(:num)','Api\V1\Ppm::template/$1');
        $routes->get('records','Api\V1\Ppm::records');
        $routes->get('records/(:segment)','Api\V1\Ppm::record/$1');
        $routes->post('records','Api\V1\Ppm::save');
        $routes->patch('records/(:segment)','Api\V1\Ppm::patch/$1');
        $routes->post('records/(:segment)/submit','Api\V1\Ppm::submit/$1');
        $routes->get('lots','Api\V1\Ppm::lots');
        $routes->get('traceability/search','Api\V1\Ppm::search');
        $routes->get('traceability/(:segment)/(:segment)','Api\V1\Ppm::trace/$1/$2');
        $routes->post('quality/(:segment)','Api\V1\Ppm::quality/$1');
        $routes->post('reviews/(:segment)','Api\V1\Ppm::review/$1');
        $routes->get('reports','Api\V1\Ppm::report');
        $routes->post('sync/push','Api\V1\Ppm::push');
    });
});
