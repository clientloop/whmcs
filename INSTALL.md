# Install

How to install ClientLoop Payments on a self-hosted WHMCS and take a first
payment.

> **Status:** the module is in development and cannot take payments yet. These
> steps describe the install as designed. Each one is confirmed on a real WHMCS
> before the first release, and this file is corrected to match.

## Before you start

**Your WHMCS:**

- WHMCS 9, self-hosted.
- Served over **HTTPS** on a public address, so ClientLoop can deliver
  webhooks to it.
- Invoices in **USD**. Other currencies are refused.
- The WHMCS cron running, so renewals are charged automatically.

**Your ClientLoop account:**

- An **organization** with a **checkout configuration** that has cards and ACH
  enabled.
- Access to the ClientLoop portal for that organization.

Test on ClientLoop's stage environment first if you have a stage account. No
money moves there.

## 1. Copy the files

Copy the contents of the release's `modules` folder into the `modules` folder
of your WHMCS, keeping the folder structure:

```
<whmcs>/modules/gateways/clientloop.php
<whmcs>/modules/gateways/clientloop/
<whmcs>/modules/gateways/callback/clientloop.php
```

Do not rename `clientloop.php` or the `clientloop` folder. WHMCS records the
name against every stored payment method and transaction.

## 2. Allow your WHMCS address in ClientLoop

ClientLoop's payment form only loads on addresses you have allowed.

1. In the ClientLoop portal, open **Developers → Manage origins** for your
   organization.
2. Add the address of your WHMCS exactly as customers reach it: scheme, host
   and any port, for example `https://billing.example.com`.

## 3. Create an API key

1. In the ClientLoop portal, open your organization's **API credentials**.
2. Create an API key and copy it. Also note the **organization ID**.

Treat the key like a password. Anyone holding it can take and refund payments
for your organization.

## 4. Activate and configure the gateway

1. In the WHMCS admin area, go to **System Settings → Payment Gateways**.
2. Activate **ClientLoop Payments**.
3. Fill in the settings and save:

| Setting | What to enter |
|---|---|
| Environment | **Production** for live payments, **Stage** for testing. |
| Organization ID | The ClientLoop organization the payments belong to. |
| API key | The key from step 3. |
| Webhook signing secret | From step 5. |
| Previous webhook signing secret | Leave empty. Used only when you rotate the secret. |
| Checkout configuration ID | Optional. Leave empty to use your organization's default. |

The environment, organization ID and API key must all belong to the same
ClientLoop environment.

## 5. Create the webhook

The webhook tells WHMCS when a payment completes, including when a customer
closes the browser straight after paying. ACH payments are marked paid only by
the webhook.

1. In the ClientLoop portal, open your organization's **Webhooks** page and
   create a webhook:
   - **URL:** `https://<your-whmcs>/modules/gateways/callback/clientloop.php`
   - **Event:** `payment.status.changed.v1`
2. Copy the **signing secret**, which begins `whsec_`. It is shown only once.
3. Paste it into **Webhook signing secret** in the gateway settings and save.

## 6. Test

Run each of these and check the invoice in WHMCS. On stage, use the test cards
and bank accounts in the
[ClientLoop testing guide](https://docs.clientloop.com/).

1. **Pay an invoice with a new card.** The invoice becomes Paid and the card
   appears under the client's payment methods.
2. **Pay an invoice by ACH.** The invoice shows the payment as pending, then
   Paid once ClientLoop reports it complete.
3. **Charge a stored method.** On an unpaid invoice for the same client, use
   **Attempt Capture** in the admin area.
4. **Refund** part of a payment from the invoice, then the rest.
5. **Webhook.** In the portal's webhook delivery log, deliveries to your WHMCS
   return `200`.

## Going live

1. Your production WHMCS address is allowed in the production portal (step 2).
2. **Environment** is **Production**, with the production organization ID and
   API key.
3. The production webhook is created and its secret saved.
4. A small real payment goes through, the invoice becomes Paid, and refunding
   it succeeds.

## Rotating the webhook secret

When you rotate the secret in ClientLoop, put the new one in **Webhook signing
secret** and move the old one to **Previous webhook signing secret**.
Deliveries still being retried under the old secret are then accepted. Clear
the previous secret after a week.

## Updating

Copy the new release's files over the old ones. Your settings and stored
payment methods are kept.

## Uninstalling

Deactivate the gateway under **System Settings → Payment Gateways** before
removing the files. Stored payment methods remain at ClientLoop until they are
deleted there or from each client's payment methods in WHMCS.

## Troubleshooting

Module activity is recorded in the WHMCS gateway log (**Billing → Gateway
Log**).

| Symptom | Likely cause |
|---|---|
| The payment form does not load | Your WHMCS address is not allowed (step 2), or it differs from the address customers use. |
| "The payment options could not be loaded" | The environment, organization ID and API key do not belong together, or the organization has no checkout configuration. |
| An invoice stays unpaid after the customer paid | The webhook is missing or its deliveries are failing. Check the delivery log in the portal. |
| Webhook deliveries return `401` | The signing secret in the gateway settings does not match the webhook's. |
| Renewals are not charged | The WHMCS cron is not running, or the client has no stored payment method. |
