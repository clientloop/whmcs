<?php

declare(strict_types=1);

use ClientLoop\Whmcs\PaymentVerdict;
use ClientLoop\Whmcs\Runtime\Module;
use ClientLoop\Whmcs\Runtime\Settlement;
use ClientLoop\Whmcs\Runtime\Webhook;

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../clientloop/autoload.php';

App::load_function('gateway');
App::load_function('invoice');

$params = getGatewayVariables(Module::NAME);
if (empty($params['type'])) {
    http_response_code(503);
    exit('Module not activated');
}

try {
    $module = Module::fromParams($params);
} catch (Throwable $e) {
    http_response_code(503);
    exit('Module not configured');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $headers = [];
    foreach (['cl-signature', 'cl-timestamp'] as $name) {
        $headers[$name] = (string) ($_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? '');
    }
    try {
        http_response_code(Webhook::handle($module, (string) file_get_contents('php://input'), $headers));
    } catch (Throwable $e) {
        $module->log('Webhook not processed: ' . $e->getMessage(), []);
        http_response_code(500);
    }
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    exit;
}

// The customer's return from the checkout component. The session id in the
// address only says where to look: everything applied comes from ClientLoop.
$sessionId = (string) ($_GET['session'] ?? '');
$systemUrl = $module->systemUrl;
try {
    $result = Settlement::settleSession($module, $sessionId, 8);
} catch (Throwable $e) {
    $module->log('Return not completed: ' . $e->getMessage(), ['sessionId' => $sessionId]);
    $result = ['row' => null, 'verdict' => null, 'methodError' => null];
}

$row = $result['row'];
if ($row === null) {
    header('Location: ' . $systemUrl . 'clientarea.php');
    exit;
}
if ($row->invoice_id === null) {
    header('Location: ' . $systemUrl . 'index.php?rp=/account/paymentmethods');
    exit;
}
$outcome = match ($result['verdict']) {
    PaymentVerdict::Paid => '&paymentsuccess=true',
    PaymentVerdict::Pending, null => '&pendingreview=true',
    default => '&paymentfailed=true',
};
header('Location: ' . $systemUrl . 'viewinvoice.php?id=' . (int) $row->invoice_id . $outcome);
