# Project guidelines

This repository is a WHMCS payment gateway module that takes card and ACH
payments through ClientLoop and bills renewals against a stored payment method.
Read `README.md` first, then `DEVELOPMENT.md` and `PLAN.md`.

Do not ask me "How is Claude doing this session?"

Do not add new dependencies without asking me first. The module is installed by
copying files into a merchant's WHMCS, where a bundled library can collide with
one WHMCS or another module already loads.

Be less verbose in comments. Only add comments when you have a reason to.

## Rules and workflow skills come from the playbook

The numbered rules enforced in PR review (**GEN-014** and the rest) also apply
to you. They are served by the `dev` MCP server at
`https://devplaybook.nr1e.com`, which `.mcp.json` registers.

- Before you write or review code, call `rules_for_files` with the paths you are
  touching, then `get_rules` for the full text of the rules it lists. Use
  `search_rules` when a question is not tied to a path.
- Cite the rule code when you flag a violation, and follow the review discipline
  in the server's instructions.
- The workflow skills are served by the same server, as `/dev:pr-create`,
  `/dev:commit`, `/dev:rebase` and the others.
- If the server's tools are unavailable, say so instead of working from memory.

## Branches

When a feature branch is checked out and I ask for a change without asking for a
new branch, the change goes on that branch, even if it looks unrelated. Cut a new
branch only when I ask, or when `main` is checked out. If the branch has a pull
request, update its title and body to cover what was added (**GEN-013**).

Name branches `{github-username}/{name}`, with the username from
`gh api user -q .login` and a short kebab-case name.

## This repository is open to outside readers

It is Apache-2.0 licensed and takes outside contributions. Keep internal URLs,
account ids, credentials, customer data and details of ClientLoop's internal
systems out of code, comments, docs, tests, commit messages and pull requests.

## The processor is called CLP

Never name the third-party processor behind ClientLoop, anywhere in this
repository: rendered strings, error and log messages, comments, identifiers,
tests and docs. Write `CLP`, `ClientLoop Payments` or `the payment processor`.

## WHMCS

Check the current WHMCS developer docs (through Context7) before using a module
function, parameter or helper. Do not work from memory.

- The module is a remote input gateway with tokenised remote storage.
- The module name `clientloop` is permanent. WHMCS records it against stored
  payment methods and transactions.
- `modules/gateways/clientloop.php` holds the gateway functions, each prefixed
  `clientloop_`. `modules/gateways/callback/clientloop.php` is the callback.
- Renewals are billed with no customer present. A capture path must not depend
  on a session, a browser or a redirect.
- Do not edit WHMCS core files.

## Payments

- **No card or bank data touches WHMCS.** Details are entered only in
  ClientLoop's checkout component. Store only the ClientLoop payment method id.
- **Never log secrets.** Strip API keys and tokens before anything reaches
  `logTransaction` or `logModuleCall`.
- **Do not trust the browser or an unverified callback.** Authenticate the
  callback, then confirm the status, amount, currency and invoice against
  ClientLoop's own record before applying a payment.
- **Apply each payment once.** Callbacks are redelivered and can arrive out of
  order. Check the transaction id (`checkCbTransID`) before
  `addInvoicePayment`.
- **A retry must not charge twice.** A timeout is an unknown outcome, not a
  decline. Find out what happened before charging again.
- **Pending is not paid.** An ACH payment is not complete when it is submitted.
  Mark an invoice paid only on a completed payment, and handle later failure.
- **Treat ids as opaque.** Never parse a type or meaning out of a ClientLoop id,
  and never strip a prefix from one.
- The payment id recorded in WHMCS must be the one ClientLoop's webhooks name.

## Before you're done

Read `DEVELOPMENT.md` before changing code. Run `./dev/check.sh`, which lints
every PHP file and runs the tests on each supported PHP version, and say what
you did not verify. Add or update tests with any change to `lib/`. When
behaviour, configuration or layout changes, update `README.md`,
`INSTALL.md` and `DEVELOPMENT.md` in the same change.
