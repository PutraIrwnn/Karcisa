<?php
defined('BASEPATH') OR exit('No direct script access allowed');

$route['default_controller'] = 'catalog';
$route['event/(:any)'] = 'catalog/event/$1';
$route['checkout'] = 'catalog/checkout';
$route['order/(:any)/status'] = 'orders/status/$1';
$route['order/(:any)/reconcile'] = 'orders/reconcile/$1';
$route['order/(:any)'] = 'orders/show/$1';

// Service 2: SyncPay Gateway (specific routes before general ones)
$route['syncpay/api/v1/charges/(:any)'] = 'syncpay/api_get_charge/$1';
$route['syncpay/api/v1/charges'] = 'syncpay/api_create_charge';
$route['syncpay/pay/(:any)/confirm'] = 'syncpay/confirm/$1';
$route['syncpay/pay/(:any)'] = 'syncpay/pay/$1';
$route['syncpay/console/resend/(:any)'] = 'syncpay/console_resend/$1';
$route['syncpay/console/tamper/(:any)'] = 'syncpay/console_tamper/$1';
$route['syncpay/console'] = 'syncpay/console';

$route['404_override'] = '';
$route['translate_uri_dashes'] = FALSE;
