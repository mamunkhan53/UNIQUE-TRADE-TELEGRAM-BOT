# UNIQUE TRADE

## Current delivery status

The PHP testnet operating application now includes database-backed administration,
financial policy, investments, deposits, withdrawals, two-level referrals, Telegram
flows, automation, CSV reports, audit and reconciliation. This is **not a production-ready
real-money investment service**. Mainnet use and real-money operations are blocked in
application code.

## Requirements and installation

PHP 8.2+ with PDO MySQL, BCMath, cURL, GMP, mbstring, OpenSSL, sodium, and Argon2id support.
Use MySQL 8.0.16+ (for enforced CHECK constraints) or MariaDB 11.8.9+.
MariaDB is explicitly approved by the project owner. Do not substitute PostgreSQL or SQLite. Configure the values documented in
`.env.example` using environment variables; this application does not load dotenv files.
Use a TLS-enabled MySQL connection and a trusted CA for remote hosting.

1. Provision a separate, empty MySQL/MariaDB database and supply `MYSQL_DSN`,
   `MYSQL_USER`, `MYSQL_PASSWORD`, and where required `MYSQL_SSL_CA`.
2. Review `database/schema.sql`, then apply only that standalone DDL file to the
   empty database with a dedicated schema owner. It contains no inserts or records.
   Do **not** run `php novikov/bin/migrate.php` or files under `database/migrations/`
   for this fresh setup.
3. Supply `ADMIN_EMAIL` and `ADMIN_INITIAL_PASSWORD` through a secure secret store.
4. Run `php novikov/bin/create-admin.php`, then remove the initial password secret.
5. Run the pure-PHP and Telegram validation checks listed below. Do not run the
   legacy database integration suite against this schema.

The standalone schema has been validated against disposable MySQL 8.0.42 and
MariaDB **11.8.9-MariaDB** instances. The MariaDB run on 2026-11-29 used PHP 8.2.35
with PDO MySQL and passed **158 checks**, loading `database/schema.sql` unchanged:
29 InnoDB tables, eight triggers, and zero initial rows. No legacy migrations,
configured application records, or external blockchain/Telegram services were used.
Do not grant extra permissions to a production account to run disposable-database tests.

### Repeat the standalone MariaDB verification

Use a **separate disposable local server**, never the configured application
database. Start MariaDB 11.8.9+ with `--no-defaults`, a new private data directory,
an explicit absolute socket path, and `--skip-networking`. The test expects a local
`root` connection with no password on that isolated server; do not change an
existing server's authentication to satisfy it. Stop the server after testing.
The run above used MariaDB's official Linux systemd x86_64 11.8.9 binary distribution:

- Archive: `https://archive.mariadb.org/mariadb-11.8.9/bintar-linux-systemd-x86_64/mariadb-11.8.9-linux-systemd-x86_64.tar.gz`
- Published SHA-256: `32f8871a2aa38b36aa418b7f4abc6fc0c6ef1ba5a45798cacb2afa52c8a6113b`

After initializing the new data directory with `mariadb-install-db --no-defaults
--auth-root-authentication-method=normal --skip-test-db` (also supplying its
`--basedir` and `--datadir`), start that server and run:

```sh
php novikov/tests/schema-mariadb.php /absolute/path/to/disposable/server.sock
```

This dedicated check ignores the application's database credentials. It requires
MariaDB 11.8.9+ with networking disabled **before creating any fixtures**, creates a
random `novikov_test_*` database and disposable login/role, loads only the standalone
DDL, and removes its database/login/role in a `finally` block. It never falls back
to an existing schema. An interrupted process may leave `novikov_test_*`,
`ns_user_*`, or `ns_role_*` objects on the disposable server; discard that test
server's data directory once it is stopped. Keep binary downloads, data directories
and test logs under ignored `generated-artifacts/`, outside Git and deployment.

Coverage includes PHP connection/version gating and native prepared statements,
18-place decimal posting, idempotent replay, overdraft and callback rollback,
investment opening/maturity/hourly payouts, withdrawal reservation/approval/refund,
all administrator operation-page queries, Telegram inbox deduplication/Unicode JSON,
reconciliation, policy rejection of mainnet, CHECK/foreign-key/unique enforcement,
self-referral and all six append-only triggers, referential CASCADE/SET NULL actions,
and posting/locking/access denials through the generated restricted runtime role.
These are database-level smoke checks, not browser authentication/MFA, concurrent
worker, external-delivery, or production-readiness certification.

Observed MariaDB differences:

- `JSON` columns are reported as `LONGTEXT`, with enforced `JSON_VALID` checks,
  rather than MySQL's binary JSON storage. Invalid JSON was rejected and PHP
  settings, investment terms and multilingual Telegram payloads round-tripped.
- CHECK violations use driver error **4025**, versus MySQL's **3819**.
  Duplicate keys (1062), foreign keys (1451/1452), trigger signals (1644) and
  permission denials (1142) behaved as expected.
- Default-role activation uses `SET DEFAULT ROLE role FOR 'user'@'localhost'`
  instead of MySQL's `... TO ...`. The existing generated grants permitted
  ledger posting and locking, while triggers and grants blocked ledger mutation
  and schema changes. This does not certify that the current role covers every
  finance-worker or administrator mutation.

No MariaDB-specific schema or application query changes were needed for the
tested paths. Later MariaDB releases still need their own regression run.

There is no default password or public registration. Supply a random `SESSION_SECRET`
of at least 32 characters. Open the UNIQUE TRADE Admin preview to sign in after
provisioning an administrator with the CLI above. Existing accounts are never overwritten.
MySQL and MariaDB DDL auto-commit. Apply the standalone schema only to a verified,
empty database. The legacy migration runner remains in the repository but is not part
of this fresh-schema setup.

## Administrator console

Temporary PDO diagnostics are enabled by `AdminPdoDiagnostics::ENABLED`.
They log SQLSTATE, numeric driver code, an allowlisted/redacted message, the
connection operation, and source file/line on the server only. Raw exception
messages, trace arguments, SQL parameters, and credentials are never logged.
Set the constant to `false` after the current connection incident is resolved.

`GET /healthz` (also `HEAD`) is a public process-liveness endpoint for publishing
startup probes. It returns `{"status":"ok"}` without connecting to MySQL or
starting a session; it does not report database readiness. Other methods return
405. All existing login and protected-route checks remain in place.
Run `php novikov/tests/health.php` from the repository root to verify this boundary.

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

The existing persistent-schema database and administrator-authentication tests use
the repository's legacy migration files. They are not part of fresh setup and must
not be run for this schema-generation task. Update those tests to build disposable
fixtures from `database/schema.sql` before using them for integration verification.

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

Run the database-independent suites with:

```sh
php novikov/tests/run.php
php novikov/tests/telegram.php
```

These checks do not connect to MySQL and do not run database migrations or seed scripts.

The pre-existing Node starter packages are unrelated template scaffolding, not this
application's backend. No PHP routes currently depend on them.
