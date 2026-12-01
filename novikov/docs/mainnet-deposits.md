# Isolated BSC mainnet deposits and integration settings

## Current release boundary

This feature separates chain 56 BEP-20 USDT deposits from chain 97 test tokens.
It does **not** activate mainnet withdrawals, investments, custody or an external
signing service. Existing test balances and financial history are retained.
Configuration checks and local test fixtures are **not proof of a real deposit**.

The mainnet token allowlist is pinned to
`0x55d398326f99059ff775485246999027b3197955`, the Binance-Peg BSC token commonly
used as BEP-20 USDT. The explorer may label it Binance-Peg BSC-USD. This is a
Binance-pegged asset, not an assertion of native Tether issuance or redemption.
Confirm this exact asset is acceptable to your custody provider before activation:
https://bscscan.com/token/0x55d398326f99059ff775485246999027b3197955
Never substitute another similarly named token, chain or native BNB.

## Upgrade an existing installation

1. Back up the existing database using the database provider's approved procedure.
   Keep the current application version available for rollback.
2. Pause deposit workers and financial writes during the upgrade. Do not run
   `bin/migrate.php`, old migration SQL, seeds, or re-import `schema.sql`.
3. Confirm `BSC_TEST_TOKEN_CONTRACT` still identifies the historical test asset.
   The upgrade seals this binding permanently; changing network settings never
   retags old accounts, changes balances, or converts test tokens into real USDT.
4. Review `app/Integrations/SchemaUpgrade.php`, then explicitly run:

   ```sh
   php novikov/bin/network-upgrade.php
   php novikov/bin/network-upgrade.php --apply
   ```

   The first command prints instructions without connecting to the database.
   The second uses `MYSQL_SCHEMA_USER`/`MYSQL_SCHEMA_PASSWORD` if configured,
   otherwise the existing runtime connection. Credentials are never CLI arguments.
   Ensure the schema account has the needed DDL privileges.
5. The new upgrade adds two tables, network/token metadata to four existing
   tables, and scoped unique/lookup indexes. It does **not** rewrite immutable
   ledger accounts, journals or entries. It binds only non-ledger legacy deposit,
   address and notification metadata to chain 97. Existing test cursor/policy
   are copied once, never reset on a retry. Mainnet starts disabled with no cursor.
   The script is retryable after partial MySQL DDL commits using the same legacy
   binding. Do not change the historical token to work around an upgrade failure.
6. Ensure runtime grants cover `integration_overrides` (SELECT/INSERT/UPDATE/DELETE),
   `finance_assets` (SELECT/INSERT/UPDATE), and existing affected tables/indexes.
   Existing locking-read permissions for ledger accounts must be preserved.
   The upgrade does not broaden database user grants automatically.
7. Deploy the compatible PHP code only after the upgrade succeeds, then resume
   explicitly selected testnet jobs if needed. Mainnet stays disabled.

For a genuinely empty database, `database/schema.sql` is the standalone 31-table,
eight-trigger DDL definition. It contains no seeds or historical records. Apply it
only with explicit approval to that empty database, then initialize the reviewed
asset binding using the new upgrade command.

### Guarded reverse procedure

Before any new-asset activity, reset console overrides deliberately to their
environment fallbacks, select the historical testnet configuration and pause jobs.
`php novikov/bin/network-upgrade.php --rollback` refuses if encrypted overrides
or any new-asset account/address/deposit/notification exists. It never merges
mainnet balances into testnet or deletes new financial history. Once new-asset
activity exists, roll forward; do not force a schema downgrade. Preserve backups
and encryption keys according to your operational retention policy.

## Integration Settings

Only Super Admin can open `/integrations` or change its forms. Every dashboard
POST uses the existing authenticated session and CSRF checks.

- `INTEGRATION_ENCRYPTION_KEY` must be an independently generated 32-byte random
  value encoded as **64 hexadecimal characters**, stored in server Secrets.
  Do not reuse or derive it from `SESSION_SECRET`. The key cannot be entered in
  the dashboard.
- Settings are authenticated/encrypted with XChaCha20-Poly1305, random nonces,
  and setting-name-associated data. Database copies alone cannot decrypt them.
  Losing the independent key makes overrides unavailable; no plaintext fallback
  is silently substituted for an unreadable encrypted override.
- Sensitive inputs, including potentially key-bearing endpoint URLs, are always
  blank. Blank means unchanged. “Use environment” intentionally removes that
  override and restores its environment/default fallback.
- Secret values never belong in URLs of dashboard requests, screenshots, logs,
  exports or audit reasons. Audits contain only setting names and operation names.
- Database credentials, session secrets, encryption keys and unrelated environment
  variables are not dashboard settings.
- Telegram changes use the shared resolver in webhook handling, workers, menus
  and webhook registration. Token/secret changes need a deliberate webhook
  registration; registration does not establish successful message delivery.
- Signer settings are configurable, but mainnet signing/withdrawals remain
  disabled pending the separate withdrawal implementation.

Mainnet environment keys:
`BSC_MAINNET_RPC_URL`, `BSC_MAINNET_RPC_VERIFY_URL`,
`BSC_MAINNET_TOKEN_CONTRACT`, `ACTIVE_BSC_CHAIN` and `DEPOSIT_JOB_TOKEN`.
Do not put API keys into source-controlled public environment values.
Testnet RPC keys have separate names (`BSC_TEST_RPC_URL`,
`BSC_TEST_RPC_VERIFY_URL`) with the former `BSC_RPC_URL`/`BSC_RPC_VERIFY_URL`
as testnet-only fallbacks.

Choose independently operated HTTPS RPC providers. Both must support chain ID,
canonical blocks, transaction receipts, contract code, `eth_call` at the receipt
block, and `eth_getLogs` over the required catch-up period. A successful chain ID
request is insufficient. In read-only checks, the public BNB dataseed answered
chain/block/code/decimals but rejected log retrieval; it is not a verified primary
for this monitor. PublicNode answered those methods at a recent mainnet anchor,
but still needs a working independent counterpart and a fresh agreement check.

Use “Validate configuration” after saving endpoints/token settings. Changing
network credentials invalidates that network's validation and disables intake.
Validation checks both providers' chain, token code/18 decimals and common block
hash; it does not enable intake or prove custody. New profiles need an audited
starting block. An operator can rewind a saved cursor, never jump it forward
past unscanned blocks.

## Custody and mainnet enablement

Mainnet addresses must be independently provisioned/reviewed outside this app.
Never supply a wallet private key here. No existing testnet assignment is
automatically reused.

```sh
php novikov/bin/import-deposit-address.php PUBLIC_RECEIVING_ADDRESS CUSTODIAN_REFERENCE --chain=56 --approved-mainnet-custody
```

Supply real public values, not the placeholder words above. The import rejects
existing testnet pool addresses and configured treasury/payout addresses. The
custody reference records operator approval; it is not cryptographic proof of
control. Complete your provider's independent control/segregation review first.

Select chain 56, validate its pinned token/providers, initialize its cursor to
an audited block at or before the first intended deposit, import reviewed custody,
then configure and observe the scheduler below. Only then enable deposit intake.
Changing the active network never changes legacy obligations or account identity.

## Explicit deployment-compatible monitor

The published app currently uses Autoscale. Do not assume an idle shell daemon
or Telegram message processing keeps the deposit monitor running.
Use an external scheduler that securely sends:

```http
POST /jobs/deposits
Authorization: Bearer <dedicated DEPOSIT_JOB_TOKEN>
```

Resolve the full public URL from the current deployment's published URL. Configure
this request every minute, with a timeout greater than 25 seconds and retries on
503. Store the token only in the scheduler's secret store, not its URL. Production
must be reachable by that scheduler; a private deployment additionally needs the
platform's supported external-access authorization configuration.

This is an implemented scheduler endpoint, **not a claim that an external schedule
has already been registered**. A successful authenticated request records the
selected asset's heartbeat even while intake is disabled, returning `disabled`
without crediting balances. That lets you establish monitoring before enabling
mainnet. A heartbeat older than ten minutes blocks new mainnet assignment/credit.

Each request is bounded to two passes/about twenty seconds, at most 500 finalized
blocks and 25 new matching events per window. Oversized matching windows retain
their cursor and resume after already credited events on the next run. A failed
partial window never skips unverified events. Results include chain/token,
inspected block range, head, saved cursor, matching/credited/duplicate counts and
remaining finalized backlog. Job state and advisory locks are asset-specific.

For an independently scheduled CLI deployment instead:

```sh
php novikov/cron/verify_deposits.php --chain=56 --passes=2 --seconds=20 --scheduler
```

The `--scheduler` flag is an explicit operator assertion that this command is the
scheduled worker, not an automatic detached background process. The CLI default
does not create scheduler heartbeats. Keep one PDO per invocation.
Replit Scheduled Deployments run scheduled commands rather than serving web pages:
https://docs.replit.com/features/publishing/deployment-types

## Operator real-deposit acceptance procedure

Do not perform this until every custody/security/readiness prerequisite is met.

1. Confirm the selected screen says **chain 56**, exact pinned token contract and
   a separately reviewed, assigned mainnet receiving address.
2. Use an externally controlled wallet to send the smallest practical amount of
   that exact token on BSC mainnet. The operator, not this application agent,
   approves and broadcasts the real transfer and pays network gas.
3. Record the public transaction hash and transfer log index. Wait for at least
   the configured confirmations on both providers and for monitor backlog to
   reach the transfer block.
4. Verify successful receipt, canonical block hash, exact emitter/sender/recipient/
   amount/log index on both providers. The application rejects BNB, wrong assets,
   reverted receipts, removed/noncanonical logs and provider disagreement.
5. Confirm one mainnet deposit, one balanced journal and one financial notification,
   credited to the assigned user. Replay the monitor and verify the balance and
   journal count do not increase. Confirm the historical test balance is unchanged.
6. Record this operator-supplied evidence separately. Only then mark real-deposit
   acceptance as passed. Do not enable withdrawals/investment products as part of
   this test. Never describe RPC checks or test fixtures as a real-money test.

## Isolated regression checks

Use a newly initialized local MySQL server with `--skip-networking` and its socket
under `/tmp/ut-network-tests.*/mysql.sock`. Do not point tests at the application
database or grant the runtime account disposable-schema privileges.

```sh
php novikov/tests/run.php
php novikov/tests/network-isolation.php /tmp/ut-network-tests.EXAMPLE/mysql.sock --keep-for-browser
php novikov/tests/network-http.php /tmp/ut-network-tests.EXAMPLE/mysql.sock
pnpm --filter @workspace/unique-trade-admin run typecheck
```

The isolation suite loads only the standalone fresh DDL, tests a safe downgrade
to the old table shape, creates local fixtures, and applies only the new additive
upgrade. HTTP tests launch a short-lived loopback process with explicit fixture
configuration and stop it in `finally`. They do not alter the published app.
