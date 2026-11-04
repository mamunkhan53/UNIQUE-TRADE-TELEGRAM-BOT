# NOVIKOV TRADE

## Current delivery status

This is an initial PHP foundation, **not a completed platform or a production-ready financial service**.
Implemented: PHP autoloading, MySQL/MariaDB PDO connection, version validation, initial migration runner,
ledger posting with decimal arithmetic and account locking, fee calculation, secure CLI admin creation,
and arithmetic tests.

Not yet implemented: web login and admin dashboard, Telegram handlers, deposit scanning,
withdrawal signing, investment products and settlement, referrals, automation, KYC/AML integrations,
full immutable-ledger database protections.
No operational financial endpoints are exposed.

## Requirements and installation

PHP 8.2+ with PDO MySQL, BCMath, and Argon2 support. MySQL 8.0+ or MariaDB 11.8.9+ is required.
MariaDB is explicitly approved by the project owner. Do not substitute PostgreSQL or SQLite. Configure the values documented in
`.env.example` using environment variables; this application does not load dotenv files.
Use a TLS-enabled MySQL connection and a trusted CA for remote hosting.

1. Supply `MYSQL_DSN`, `MYSQL_USER`, `MYSQL_PASSWORD`, and where required `MYSQL_SSL_CA`.
2. Run `php novikov/bin/migrate.php` using an installation account with DDL privileges.
3. Supply `ADMIN_EMAIL` and `ADMIN_INITIAL_PASSWORD` through a secure secret store.
4. Run `php novikov/bin/create-admin.php`, then remove the initial password secret.
5. Run `php novikov/tests/run.php`.
6. Run `php novikov/tests/database.php` for persistent-schema ledger, concurrency, recovery, foreign-key, trigger, and migration checks. Use a test database server/account with CREATE/DROP DATABASE, table DDL, TRIGGER, and DML permissions. The suite creates a random `novikov_test_<hex>` schema, switches every fixture connection to it, and drops it in `finally`, including after failures. It never inserts fixtures into the configured application schema and fails rather than falling back when privileges are missing. PHP `proc_open` is required for independent concurrent connections. Errors suppress connection details; the last PASS line identifies progress. If the whole test runner is forcibly killed, an administrator must remove the leftover `novikov_test_<hex>` schema.

The same suite can be run against MySQL 8.0+ and MariaDB 11.8.9+ by configuring the
connection environment for each test server. A pass on one engine is not a claim
that the other engine has been exercised.

Verified on MySQL 8.0.42: 74 database checks and 16 arithmetic checks.
The configured remote account denied CREATE DATABASE (1044), so its MariaDB
integration run remains unverified; do not grant extra production permissions
just to run tests. Use a dedicated test server/account instead.

The administrator has no web login yet. There is no default password.
MySQL migrations auto-commit DDL; the runner uses an advisory lock and records checksums
only after each migration succeeds. Back up the database before future migrations.

## Accounting rules

Money is a decimal string, never a PHP float. USDT units use 18 decimal places.
The withdrawal input means **net payout**; a 5 USDT request at 1% reserves 5.05 USDT.
Fee fractions below the smallest token unit are truncated.
The ledger derives balances from entries; it has no editable cached balance.
Journal posting requires equal debits and credits, locks affected accounts in ID order,
and rejects negative protected account balances.
An idempotency key may only be reused for the same payload.
The posting service owns its transaction; domain services must be designed to compose
their business state changes atomically before financial operations are enabled.

## Production gates

This foundation must not accept funds. Complete the remaining modules and tests first.
Add append-only database grants/triggers, financial event orchestration, audit protections,
administrator MFA and sessions, rate limits, reconciliation, and end-to-end financial event recovery tests.
Use BSC testnet chain 97 with an explicitly configured test token; it is not mainnet USDT.
Use an external isolated signing service, never private keys in the dashboard or database.
Independent legal/compliance approval, custody arrangements and security review are required
before real-money switches may be enabled. They currently default to false.

The pre-existing Node starter packages are unrelated template scaffolding, not this
application's backend. No PHP routes currently depend on them.
