<?php

declare(strict_types=1);

namespace ClientLoop\Whmcs\Runtime;

use ClientLoop\Whmcs\Environment;
use ClientLoop\Whmcs\Money;
use RuntimeException;
use WHMCS\Database\Capsule;

/** Starts a payment session and renders ClientLoop's checkout component for it. */
final class Checkout
{
    /**
     * @param array<string, mixed> $params what WHMCS passes to `_remoteinput`
     * @throws RuntimeException with a message that is safe to show the customer
     */
    public static function html(Module $module, array $params): string
    {
        $clientId = (int) ($params['clientdetails']['id'] ?? 0);
        if ($clientId === 0) {
            throw new RuntimeException('Please log in to add a payment method.');
        }
        $invoiceId = (int) ($params['invoiceid'] ?? 0);
        $currency = (string) ($params['currency'] ?? 'USD');
        if ($invoiceId !== 0 && $currency !== 'USD') {
            throw new RuntimeException('ClientLoop Payments accepts invoices in USD only.');
        }
        $amount = $invoiceId !== 0 ? Money::format($params['amount']) : '0.00';

        $sessionId = self::openSession($module, $clientId, $invoiceId, $amount)
            ?? self::createSession($module, $params, $clientId, $invoiceId, $amount);

        return self::render($module, $sessionId);
    }

    /** A session the customer was already shown for the same thing, if it can still be paid. */
    private static function openSession(Module $module, int $clientId, int $invoiceId, string $amount): ?string
    {
        $row = Capsule::table(Schema::SESSIONS)
            ->where('environment', $module->environment->name)
            ->where('org_id', $module->orgId)
            ->where('client_id', $clientId)
            ->where('invoice_id', $invoiceId === 0 ? null : $invoiceId)
            ->where('amount', $amount)
            ->where('state', 'open')
            ->orderBy('id', 'desc')
            ->first();
        if ($row === null) {
            return null;
        }
        $session = $module->graph->paymentSession($row->session_id);
        if ($session !== null && ($session['status'] ?? null) === 'Active') {
            return $row->session_id;
        }
        return null;
    }

    /** @param array<string, mixed> $params */
    private static function createSession(Module $module, array $params, int $clientId, int $invoiceId, string $amount): string
    {
        $input = [
            'orgId' => $module->orgId,
            'contactId' => self::contactId($module, $params['clientdetails'], $clientId),
            'amount' => $amount,
            'currency' => 'USD',
            'storePaymentMethod' => 'Enabled',
            'recurringProcessingModel' => 'UnscheduledCardOnFile',
        ];
        if ($invoiceId !== 0) {
            $input['transactionRef'] = 'Invoice ' . $invoiceId;
        }
        if ($module->checkoutConfigurationId !== '') {
            $input['checkoutConfigurationId'] = $module->checkoutConfigurationId;
        }
        $session = $module->graph->createPaymentSession($input);

        $now = date('Y-m-d H:i:s');
        Capsule::table(Schema::SESSIONS)->insert([
            'environment' => $module->environment->name,
            'org_id' => $module->orgId,
            'session_id' => $session['id'],
            'client_id' => $clientId,
            'invoice_id' => $invoiceId === 0 ? null : $invoiceId,
            'amount' => $amount,
            'currency' => 'USD',
            'state' => 'open',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return $session['id'];
    }

    /** @param array<string, mixed> $client */
    private static function contactId(Module $module, array $client, int $clientId): string
    {
        $key = [
            'environment' => $module->environment->name,
            'org_id' => $module->orgId,
            'client_id' => $clientId,
        ];
        $row = Capsule::table(Schema::CONTACTS)->where($key)->first();
        if ($row !== null) {
            return $row->contact_id;
        }
        $name = trim((string) ($client['fullname'] ?? ''));
        if ($name === '') {
            $name = trim(($client['firstname'] ?? '') . ' ' . ($client['lastname'] ?? '')) ?: 'Client ' . $clientId;
        }
        $email = trim((string) ($client['email'] ?? ''));
        $contactId = $module->graph->createContact($module->orgId, $name, $email === '' ? null : $email);

        $now = date('Y-m-d H:i:s');
        Capsule::table(Schema::CONTACTS)->insert($key + [
            'contact_id' => $contactId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return $contactId;
    }

    private static function render(Module $module, string $sessionId): string
    {
        $session = htmlspecialchars($sessionId, ENT_QUOTES);
        $env = $module->environment->name === 'stage' ? ' env="stage"' : '';
        $return = json_encode(
            $module->callbackUrl() . '?session=' . rawurlencode($sessionId),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES,
        );
        $script = json_encode(Environment::CHECKOUT_SCRIPT_URL, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);

        // WHMCS prints this into its own page beside an empty frame meant for a
        // posted form. Nothing is posted, so the frame is hidden.
        return <<<HTML
<style>
#frmRemoteCardProcess iframe, .fieldgroup-remoteinput iframe { display: none; }
.clientloop-checkout { max-width: 560px; margin: 0 auto; text-align: left; }
</style>
<div class="clientloop-checkout">
    <checkout-session payment-session-id="{$session}"{$env}></checkout-session>
</div>
<script>
(function () {
    // Added from script because WHMCS inserts this markup with jQuery on some
    // pages, and jQuery does not load a module script it finds in markup.
    if (!customElements.get('checkout-session') && !document.querySelector('script[data-clientloop]')) {
        var script = document.createElement('script');
        script.type = 'module';
        script.src = {$script};
        script.setAttribute('data-clientloop', '');
        document.head.appendChild(script);
    }
    document.addEventListener('checkout-with-payment-success', function () {
        window.location.assign({$return});
    });
})();
</script>
HTML;
    }
}
