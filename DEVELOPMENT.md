# Development

How to work on the module. Merchants installing it should read
[`INSTALL.md`](INSTALL.md) instead. The order of work and the open questions are
in [`PLAN.md`](PLAN.md).

ClientLoop's API, checkout component and webhooks are documented at
<https://docs.clientloop.com>. The module uses only what is documented there.

## What you need

- **Docker.** Lint and tests run in containers, so no local PHP or Composer is
  needed.
- **A ClientLoop stage organization and API key**, for anything that talks to
  ClientLoop. Stage moves no money. See [Testing](https://docs.clientloop.com/)
  in the ClientLoop docs for test cards and bank accounts.
- **A WHMCS 9 development licence**, to run the module in a real WHMCS.

## Layout

```
modules/gateways/clientloop.php            gateway functions
modules/gateways/clientloop/autoload.php   class loader used inside WHMCS
modules/gateways/clientloop/lib/           classes, namespace ClientLoop\Whmcs
modules/gateways/clientloop/lib/Runtime/   classes that need WHMCS loaded
modules/gateways/callback/clientloop.php   return page and webhook
tests/                                     PHPUnit tests
dev/                                       development scripts
```

Everything under `modules/` is what a merchant installs. `tests/`, `dev/`,
`vendor/` and the Composer files are for development only and are not shipped.

The classes directly in `lib/` do not depend on WHMCS, so they are tested
without it. Code that calls WHMCS functions or its database belongs in
`lib/Runtime/` or the gateway and callback files, and is tried in the local
test store.

## Check a change

```sh
./dev/check.sh
```

This installs the development dependencies, then on each supported PHP version
lints every PHP file and runs the tests. A change is not done until it passes.

To run one version only:

```sh
PHP_VERSIONS=8.3 ./dev/check.sh
```

By default it runs on PHP 8.2 and 8.4, the oldest and newest versions WHMCS 9.1
supports.

## Dependencies

The module ships with no third-party libraries: it is copied into a merchant's
WHMCS, where a bundled library could collide with one WHMCS already loads.
PHPUnit is the only development dependency. Ask before adding another.

## Credentials

Put stage credentials in a `.env` file in the repository root. Git ignores it.

```sh
CLIENTLOOP_ENV=stage
CLIENTLOOP_API_KEY=
CLIENTLOOP_ORG_ID=
WHMCS_LICENSE_KEY=
```

Never commit a key, and never use production credentials for development.

## Local test store

`dev/store.sh` runs a real WHMCS in Docker with the module's files
mounted into it, so an edit shows on the next request. WHMCS is not in this
repository and cannot be redistributed. Download the release zip from
<https://download.whmcs.com/> with your own WHMCS account.

```sh
./dev/store.sh unpack path/to/whmcs.zip
./dev/store.sh up
./dev/store.sh install
```

The store is then at <https://localhost:8443/>, with the admin area under
`/admin/`. The admin user is `admin`, and `install` writes its password to
`.env` as `WHMCS_ADMIN_PASSWORD`. Set `STORE_PORT` to use another port.

- The certificate comes from `mkcert` when it is installed and is self-signed
  otherwise. Run `mkcert -install` once if the browser does not trust it.
- The store listens on your own machine only. Its database password is fixed,
  so do not expose it.
- `./dev/store.sh down` stops it and keeps the data. `reset` deletes the
  database and the WHMCS files.
- The store runs PHP 8.3 with the ionCube Loader.

## Not here yet

A webhook tunnel and the packaging script are part of `PLAN.md` and will be
documented here when they exist.
