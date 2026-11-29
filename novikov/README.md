# NOVIKOV TRADE

## Current delivery status

The PHP testnet operating application now includes database-backed administration,
financial policy, investments, deposits, withdrawals, two-level referrals, Telegram
flows, automation, CSV reports, audit and reconciliation. This is **not a production-ready
real-money investment service**. Mainnet use and real-money operations are blocked in
application code.

## Requirements and installation

PHP 8.2+ with PDO MySQL, BCMath, and Argon2 support. MySQL 8.0+ or MariaDB 11.8.9+ is required.
MariaDB is explicitly approved by the project owner. Do not substitute PostgreSQL or SQLite. Configure the values documented in
`.env.example` using environment variables; this application does not load dotenv files.
Use a TLS-enabled MySQL connection and a trusted CA for remote hosting.

1. Supply `MYSQL_DSN`, `MYSQL_USER`, `MYSQL_PASSWORD`, and where required `MYSQL_SSL_CA`.
2. Run `php novikov/bin/migrate.php` using an installation account with DDL privileges.
3. Supply `ADMIN_EMAIL` and `ADMIN_INITIAL_PASSWORD` through a secure secret store.
4. Run `php novikov/bin/create-admin.php`, then remove the initial password secret.
5. Run the pure-PHP, Telegram and isolated operations checks listed below.
6. Use `tests/database.php` only on a disposable database with CREATE/DROP DATABASE,
   trigger, DDL, and DML rights. It fails safely instead of writing test fixtures to
   the configured application database.

The same suite can be run against MySQL 8.0+ and MariaDB 11.8.9+ by configuring the
connection environment for each test server. A pass on one engine is not a claim
that the other engine has been exercised.

Verified on MySQL 8.0.42: 74 database checks and 16 arithmetic checks.
The configured remote account denied CREATE DATABASE (1044), so its MariaDB
integration run remains unverified; do not grant extra production permissions
just to run tests. Use a dedicated test server/account instead.

There is no default password or public registration. Supply a random `SESSION_SECRET`
of at least 32 characters. Open the NOVIKOV TRADE Admin preview to sign in after
provisioning an administrator with the CLI above. Existing accounts are never overwritten.
MySQL migrations auto-commit DDL; the runner uses an advisory lock and records checksums
only after each migration succeeds. Back up the database before future migrations.

## Administrator console

The artifact wrapper starts PHP, not React or the unrelated Node API starter.
For local development run `PORT=8080 BASE_PATH=/ php -S 0.0.0.0:8080 -t novikov/public novikov/router.php`.
Use HTTPS at the reverse proxy; session cookies are always Secure, HttpOnly and
SameSite=Strict. Direct non-localhost HTTP cannot support login. Serve only
`novikov/public` with PHP-FPM and a hardened web server for production; the bundled
PHP development server is for preview only. No production deployment is authorized.

- `/login`: GET form, POST credentials and CSRF token.
- `/`: live operations dashboard with actual database metrics, task status and configured integrations.
- `/{users,packages,investments,deposits,withdrawals,transactions,referrals,reports,settings,staff,health}`:
  permission-protected live operations pages with reviewed, audited forms and reports.
- `/audit`: latest 100 actual audit events; super administrators and administrators only.
- `/logout`: POST only, with CSRF token; destroys the session and clears its cookie.
- Mainnet and real-money operations are blocked. Testnet operations require separate
  disabled-by-default settings, verified user eligibility and appropriately configured services.

Sessions expire after 30 minutes idle or 8 hours absolute. IDs rotate on login and
every 15 minutes; login also rotates CSRF. Active state, role and password fingerprint
are reloaded on each protected request so disabled accounts and password changes
invalidate access. Session files live in a private 0700 directory under the host's
temporary directory. This foundation is single-instance only; configure a shared
session backend before horizontal scaling. Restart/ephemeral host loss may log users out.

Login attempts are limited to 5 per normalized email and 30 per source address in
15-minute fixed windows, including successful attempts. Reservations use database
row locks and persist across PHP restarts. Account and source bucket identifiers use
HMAC; attempted credentials and raw IP addresses are not recorded. Forwarded headers
are deliberately not trusted: behind a proxy, its connection address shares the source
limit across users. Add an explicitly trusted proxy policy before large-scale use.
The dashboard does not claim external services are connected merely because a secret exists.

Audit includes successful/failed/throttled login, logout, expiration/revocation,
CSRF failures, denied access and audit viewing. Runtime failures return a generic 503
without DSNs or credentials. Use a least-privilege runtime database account; migrations
and installation should use a separate operator account. MFA, tamper-resistant audit
retention, shared sessions and third-party identity verification remain production gates.

Run `php novikov/tests/admin-auth.php` against a disposable MySQL/MariaDB server
with CREATE/DROP DATABASE permissions. It creates and removes its own random test
schema; it never writes fixtures to the application schema. It covers sessions,
all role permissions, CSRF, rate limits and audit records. The suite was verified on
MySQL 8.0.42; the migration and login rendering were verified with configured MariaDB
11.8.9, but the full isolated suite still needs a dedicated MariaDB test server.

## Accounting rules

Money is a decimal string, never a PHP float. USDT units use 18 decimal places.
The withdrawal input means **net payout**; a 5 USDT request at 1% reserves 5.05 USDT.
Fee fractions below the smallest token unit are truncated.
The ledger derives balances from entries; it has no editable cached balance.
Journal posting requires equal debits and credits, locks affected accounts in ID order,
and rejects negative protected account balances.
An idempotency key may only be reused for the same payload.
The posting service owns its transaction. Future domain services must use
`Ledger::postEvent()` to commit business state and postings together; see the
[financial-event contract](docs/financial-events.md) for retry identity, callback
restrictions and isolated recovery tests. `post()` is accounting-only.

## Production gates

This platform is BSC testnet-only. Testnet dependencies are not configured and testnet
operations start disabled. See [operator runbooks](docs/operations.md) for the actual
activation checklist, cron schedule, RPC policy, signer contract and external blockers.
The checked-in defaults are not customer-facing investment terms. Configure risk disclosures
and approved custody, identity, sanctions, jurisdiction controls and a funded tested reserve.
The application deliberately exposes no UI for enabling real-money operations, and its
policy layer always rejects mainnet.

Run the local safe suites with:

```sh
php novikov/tests/run.php
php novikov/tests/telegram.php
php novikov/tests/telegram-database.php
php novikov/tests/operations.php
```

The persistent-schema database/auth suites require a separately provisioned disposable
test server with schema-creation privileges. The configured MariaDB app account lacks
those privileges; do not expand production permissions to accommodate tests.
Passing connection-local fixtures do not replace independent-server concurrency tests.

The pre-existing Node starter packages are unrelated template scaffolding, not this
application's backend. No PHP routes currently depend on them.
