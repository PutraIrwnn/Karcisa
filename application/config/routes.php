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

// Service 1: Core internal & webhook routes
$route['api/webhooks/syncpay'] = 'core_internal/webhook_syncpay';
$route['api/internal/events'] = 'core_internal/events';
$route['api/internal/summary'] = 'core_internal/summary';

// Service 3: Gate, Ticket & Notification Hub
$route['gate/api/v1/issue'] = 'gate/api_issue';
$route['gate/api/v1/orders/(:any)/tickets'] = 'gate/api_order_tickets/$1';
$route['gate/api/v1/summary'] = 'gate/api_summary';
$route['gate/api/v1/tickets/(:any)/void'] = 'gate/api_void_ticket/$1';
$route['gate/api/v1/checkin'] = 'gate/api_checkin';
$route['gate/outbox/dispatch'] = 'gate/outbox_dispatch';
$route['gate/scanner'] = 'gate/scanner';

$route['404_override'] = '';
$route['translate_uri_dashes'] = FALSE;
