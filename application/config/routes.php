<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$route['default_controller'] = 'catalog';
$route['event/(:any)'] = 'catalog/event/$1';
$route['checkout'] = 'catalog/checkout';
$route['order/(:any)/status'] = 'orders/status/$1';
$route['order/(:any)/reconcile'] = 'orders/reconcile/$1';
$route['order/(:any)'] = 'orders/show/$1';
$route['404_override'] = '';
$route['translate_uri_dashes'] = FALSE;
