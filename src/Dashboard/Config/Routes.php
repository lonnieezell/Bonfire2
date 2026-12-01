<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
// Bonfire Admin routes
$routes->group(ADMIN_AREA, ['namespace' => '\Bonfire\Dashboard\Controllers'], static function ($routes) {
    $routes->get('/', 'DashboardController::index');
    $routes->post('dashboard/layout', 'DashboardController::saveLayout', ['as' => 'dashboard-layout']);
    $routes->post('dashboard/layout/default', 'DashboardController::saveSiteLayout', ['as' => 'dashboard-site-layout']);
    $routes->post('dashboard/layout/default/reset', 'DashboardController::resetSiteLayout', ['as' => 'dashboard-site-layout-reset']);
});
