# ClientLoop Payments for WHMCS

A [WHMCS](https://www.whmcs.com/) payment gateway module that takes card and
ACH payments through ClientLoop and bills hosting renewals against a payment
method kept on file.

> **Status:** in development. The module is not yet ready for live merchants.

## How it works

The module is a remote input gateway with tokenised storage. WHMCS shows
ClientLoop's payment form in an iframe and stores only the ClientLoop payment
method id in place of the card or bank details, so no card data reaches the
WHMCS install. Renewal invoices are then billed against that stored method
without the customer present.

## Layout

```
modules/gateways/clientloop.php            gateway module
modules/gateways/callback/clientloop.php   payment notification callback
```

The module name `clientloop` is permanent: WHMCS records it against every
stored payment method and transaction, so renaming it would orphan them.

## Contributing

Pull requests are reviewed by the ClientLoop team (see
[`CODEOWNERS`](.github/CODEOWNERS)).

## License

Copyright 2026 ClientLoop, LLC. Licensed under the
[Apache License, Version 2.0](LICENSE).
