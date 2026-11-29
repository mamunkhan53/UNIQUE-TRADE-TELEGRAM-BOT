# Testnet operations and external integrations

## Honest scope

This release implements **testnet control paths**, not an end-to-end production financial
platform. Application code never enables mainnet. Real-money database switches remain
false, and server-side policy rejects their activation even through direct SQL.
Testnet switches also default false and require an explicit audited setting change.
No user wallet custody, test token, RPC account, signer or Telegram bot has been presumed.

## Required dependencies

Configure environment secrets, never form fields or source:

- `TELEGRAM_BOT_TOKEN`, `TELEGRAM_WEBHOOK_SECRET`, `TELEGRAM_BOT_USERNAME`, `TELEGRAM_WEBHOOK_URL`
- `BSC_RPC_URL`, `BSC_RPC_VERIFY_URL` from independent HTTPS providers, `BSC_CHAIN_ID=97`
- `BSC_TEST_TOKEN_CONTRACT` identifying the 18-decimal test token verified on chain 97
- `BSC_PAYOUT_ADDRESS` and `BSC_RESERVE_ADDRESS` controlled by approved testnet custody
- `SIGNING_SERVICE_URL`, `SIGNING_SERVICE_TOKEN`, `SIGNING_SERVICE_PROTOCOL=novikov-v1`
- MySQL/MariaDB secrets, TLS CA and a secret `SESSION_SECRET` of at least 32 random characters

No secrets are currently configured for Telegram or BSC RPC/signing. Accordingly, live bot,
deposit monitor and payout processing cannot run. Never paste secret values in chat, issue
trackers or logs.

The second RPC must use a distinct host. Receipts are verified using both RPCs, their block
hashes and confirmation counts; they must agree on chain, token contract, transfer emitter,
sender, recipient, amount, transaction and log position. Do not use a front-end price API,
user-provided hash, screenshot or first-provider result as credit authorization.

## Custody and addresses

The platform does not generate or store customer private keys. Have a reviewed custodian
create a pool of unique BSC testnet addresses and non-secret custody references. Load only
verified addresses through:

`php novikov/bin/import-deposit-address.php 0xADDRESS custody-ref`

This command loads an unused deposit address, never a seed phrase/private key. The
`BSC_RESERVE_ADDRESS` must be distinct from the customer deposit pool. Reserve top-ups are
credited only by `php novikov/bin/verify-reserve-funding.php TX_HASH LOG_INDEX evidence`.
They require the configured two-provider verifier; no manual ledger adjustment is provided.

The signer must enforce durable idempotency by withdrawal request ID and chain, reject
contract/address/amount/chain mismatches, and protect nonce management. A timed-out signer
request is `uncertain`; inspect signer and chain records before any retry. The application
does not guess whether an uncertain external side effect happened.

## Telegram

Review `docs/telegram.md` and register the HTTPS webhook explicitly:

`php novikov/bin/telegram-webhook.php register`

`php novikov/bin/telegram-webhook.php status` reports only safe status details. Do not register
until the real URL routes `/webhooks/telegram` to this PHP application and the webhook
secret is configured. Telegram updates are durable/idempotent. A send timeout or worker
crash after sending marks the message `uncertain`, not silently resent. The administrator
Telegram commands additionally require explicit numeric operator IDs in `TELEGRAM_ADMIN_IDS`.

For customer notifications, schedule `php novikov/cron/process_notifications.php`. The worker
uses an outbox, rate-limit retry delays and operator review for ambiguous outcomes.
Broadcasts require a target and message preview confirmation.

## Policy before testnet transactions

1. Provision a confirmed BSC testnet token contract. Check its address and token decimals.
2. Configure two independent HTTPS RPC endpoints and a separately controlled payout/reserve
   test address. Test sending only valueless test tokens.
3. Review reserve funding and `required_confirmations`; it cannot be below 15.
4. The app ships with testnet transaction switches `false`, referral commissions `false`,
   and all sample package rows inactive.
5. Verify the chosen account has KYC `verified`, risk `clear`, approved two-letter country,
   and acknowledged risk terms. This application stores the review record; it does not
   perform KYC/AML, sanctions, business authorization or jurisdictional screening for you.
6. Configure package terms, a tested custody reserve, and a separately authorized operator.
   Hourly Return pays its configured percentage each hour; Daily Return pays each day;
   Fixed-Term Return pays once at maturity. Periodic returns and fixed-term earnings debit
   the funded reserve, and a shortfall leaves the payout due for retry. Accepted package
   terms are snapshotted; updating a package increments its version.
7. Use an explicitly reviewed, minimal testnet signing service. Do not enable live contracts.
8. Run cron tasks in a staging/test environment and check `/health` and reconciliation.

**Testnet transactions can still lose test assets or send to an incorrect address.** A
development switch is not authorization to accept customer funds or sell investments.
Mainnet is rejected by the RPC layer regardless of settings.

## Services and operations

`php novikov/bin/migrate.php` applies versioned SQL. Schedule the following through a
host scheduler, only once environment prerequisites are in place:

| Command | Cadence | Action |
| --- | --- | --- |
| `php novikov/cron/process_telegram.php` | every minute | Durable update processing |
| `php novikov/cron/verify_deposits.php` | every minute | BSC testnet deposits; two-RPC verification |
| `php novikov/cron/process_withdrawals.php` | every minute | Approved payouts and finality verification |
| `php novikov/cron/process_investments.php` | every minute | Matured, funded investment settlement |
| `php novikov/cron/process_referrals.php` | every minute | Eligible funded commissions |
| `php novikov/cron/process_automation.php` | every minute | Opted-in eligible automation |
| `php novikov/cron/process_notifications.php` | every minute | Durable notification outbox |
| `php novikov/cron/reconcile.php` | hourly | Discrepancy detection; no automatic repair |

Concurrent invocations of a job share a database advisory lock. Review the `health` table for
last successful job time and failures. Reconciliation creates a durable findings record and
never changes balances. Escalate any mismatch; do not delete journals or directly edit funds.

## Remaining production gates

- Independent legal/business authorization, approved custody and formal risk disclosures.
- Real identity, sanctions, AML, adverse media and geographic screening providers.
- Security-reviewed hardware-backed signer; nonce locking, transaction policy and incident
  recovery evidence for `novikov-v1`.
- An audited independent testnet token/RPC configuration and strict chain-event reorg monitor.
- Dedicated MariaDB 11.8.9 test server for persistent trigger, migration, concurrency and
  admin-auth suites; production database credentials cannot create random test schemas.
- External tamper-resistant audit log retention, session store for multiple app instances,
  trusted reverse-proxy rules, backups, disaster recovery and production alerting.
- Independent full-path tests for deposit confirmations/reorgs and signing ambiguous outcomes.

Do not deploy or advertise this project as production-ready or as guaranteeing returns.
