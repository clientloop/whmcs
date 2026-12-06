<?php

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/clientloop/autoload.php';

use ClientLoop\Whmcs\GraphException;
use ClientLoop\Whmcs\Redactor;
use ClientLoop\Whmcs\Runtime\Charges;
use ClientLoop\Whmcs\Runtime\Checkout;
use ClientLoop\Whmcs\Runtime\Module;

function clientloop_MetaData(): array
{
    return [
        'DisplayName' => 'ClientLoop Payments',
        'APIVersion' => '1.1',
    ];
}

function clientloop_config(): array
{
    return [
        'FriendlyName' => ['Type' => 'System', 'Value' => 'ClientLoop Payments'],
        'environment' => [
            'FriendlyName' => 'Environment',
            'Type' => 'dropdown',
            'Options' => ['prod' => 'Production', 'stage' => 'Stage (testing)'],
            'Default' => 'prod',
        ],
        'orgId' => [
            'FriendlyName' => 'Organization ID',
            'Type' => 'text',
            'Size' => '40',
        ],
        'apiKey' => [
            'FriendlyName' => 'API key',
            'Type' => 'password',
            'Size' => '60',
        ],
        'webhookSecret' => [
            'FriendlyName' => 'Webhook signing secret',
            'Type' => 'password',
            'Size' => '60',
        ],
        'previousWebhookSecret' => [
            'FriendlyName' => 'Previous webhook signing secret',
            'Type' => 'password',
            'Size' => '60',
            'Description' => 'Only while rotating the signing secret.',
        ],
        'checkoutConfigurationId' => [
            'FriendlyName' => 'Checkout configuration ID',
            'Type' => 'text',
            'Size' => '40',
            'Description' => 'Optional.',
        ],
    ];
}

function clientloop_nolocalcc(): void
{
}

function clientloop_remoteinput(array $params): string
{
    try {
        $module = Module::fromParams($params);
    } catch (RuntimeException $e) {
        return clientloop_notice($e->getMessage());
    }
    try {
        return Checkout::html($module, $params);
    } catch (GraphException $e) {
        $module->log('Checkout not started', ['error' => $e->getMessage(), 'code' => $e->errorCode]);
        return clientloop_notice('The payment form could not be loaded. Please try again shortly.');
    } catch (RuntimeException $e) {
        return clientloop_notice($e->getMessage());
    }
}

function clientloop_notice(string $message): string
{
    return '<style>#frmRemoteCardProcess iframe, .fieldgroup-remoteinput iframe { display: none; }</style>'
        . '<div class="alert alert-danger">' . htmlspecialchars($message) . '</div>';
}

/**
 * WHMCS writes `rawdata` to the gateway log and shows `declinereason` to admins.
 *
 * @param array<string, mixed> $result
 * @return array<string, mixed>
 */
function clientloop_result(array $result, ?Module $module): array
{
    foreach (['rawdata', 'declinereason'] as $key) {
        if (isset($result[$key])) {
            $result[$key] = $module !== null ? $module->clean($result[$key]) : Redactor::clean($result[$key]);
        }
    }
    return $result;
}

function clientloop_remoteupdate(array $params): string
{
    return '<p>To change your payment method, add a new one and remove this one.</p>';
}

function clientloop_storeremote(array $params): array
{
    $methodId = (string) ($params['gatewayid'] ?? '');
    if (($params['action'] ?? '') !== 'delete' || $methodId === '') {
        return ['status' => 'success', 'gatewayid' => $methodId];
    }
    $module = null;
    try {
        $module = Module::fromParams($params);
        $module->graph->deletePaymentMethod($module->orgId, $methodId);
    } catch (GraphException $e) {
        // Already gone at ClientLoop is the result that was asked for.
        if ($e->errorCode !== 'NOT_FOUND') {
            return clientloop_result(['status' => 'error', 'rawdata' => ['error' => $e->getMessage(), 'code' => $e->errorCode]], $module);
        }
    } catch (RuntimeException $e) {
        return clientloop_result(['status' => 'error', 'rawdata' => $e->getMessage()], $module);
    }
    return ['status' => 'success', 'gatewayid' => $methodId];
}

function clientloop_capture(array $params): array
{
    $module = null;
    try {
        $module = Module::fromParams($params);
        return clientloop_result(Charges::capture($module, $params), $module);
    } catch (GraphException $e) {
        return clientloop_result(['status' => 'declined', 'rawdata' => ['error' => $e->getMessage(), 'code' => $e->errorCode]], $module);
    } catch (RuntimeException $e) {
        return clientloop_result(['status' => 'declined', 'rawdata' => $e->getMessage()], $module);
    }
}

function clientloop_refund(array $params): array
{
    $module = null;
    try {
        $module = Module::fromParams($params);
        return clientloop_result(Charges::refund($module, $params), $module);
    } catch (RuntimeException $e) {
        return clientloop_result(['status' => 'error', 'rawdata' => $e->getMessage()], $module);
    }
}
