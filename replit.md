# UNIQUE TRADE

PHP administration application for UNIQUE TRADE with isolated BSC testnet and mainnet deposit profiles.

## Run and verify

- Preview: `artifacts/novikov-admin: web` (PHP development server).
- PHP syntax: `pnpm --filter @workspace/unique-trade-admin run typecheck`.
- Workspace typecheck: `pnpm run typecheck`.
- Install Node workspace dependencies: `pnpm install --frozen-lockfile`.
- Local PHP server: `PORT=8080 php -S 0.0.0.0:8080 -t novikov/public novikov/router.php`.

## Runtime requirements

- PHP 8.2 or newer with PDO MySQL, BCMath, cURL, GMP, mbstring, OpenSSL, sodium, and Argon2id.
- MySQL 8.0.16+ or MariaDB 11.8.9+ for the application database.
- Node.js 20+ and pnpm for workspace tooling and the unrelated API/mockup starter packages.
- Runtime configuration is provided through Replit Secrets, not `.env` files.

## Database safety

- Do not connect to, overwrite, or modify an existing or previous-project database.
- Do not execute repository migration or seed scripts during imported-project setup.
- `novikov/database/schema.sql` is a new standalone DDL definition generated from the
  current PHP application source. It contains no seed data and does not use legacy migrations.
- The configured fresh database was verified empty before the user-approved application
   of the original 29-table, 8-trigger standalone schema. That database later gained
   operator-approved application records; do not assume it is still empty.
- Initial database provisioning used only the approved standalone schema, with no seeds
  or imported records. A later automatic post-merge migration attempt failed; its
  database effects have not been verified. Do not rerun it.
- Post-merge setup must install dependencies only: never execute migrations, seeds,
  or the standalone schema automatically. For other environments, apply only
  `novikov/database/schema.sql` to a verified empty database with explicit approval.
- Never run `novikov/bin/migrate.php` or SQL under `novikov/database/migrations/` for this setup.
- The current standalone DDL has 31 tables and 8 triggers. Existing installations
  use only the explicitly reviewed `novikov/bin/network-upgrade.php --apply` after
  backup and pausing jobs; never re-import standalone DDL over financial history.
  Do not apply this upgrade automatically during build, startup or post-merge.
- Required runtime secrets include `MYSQL_DSN`, `MYSQL_USER`, `MYSQL_PASSWORD`, and a
  `SESSION_SECRET` of at least 32 characters. Keep secret values out of source and logs.

## Project layout

- `novikov/`: PHP application, admin routes, workers, tests, and database-related code.
- `artifacts/novikov-admin/`: Replit preview wrapper for the PHP admin application.
- `artifacts/api-server/`, `artifacts/mockup-sandbox/`, `lib/`, and `scripts/`: imported
  pnpm workspace starter packages; they are separate from the PHP application runtime.
- `novikov/README.md`: application operation and security documentation.

## Operating boundary

Mainnet deposits require their own validated chain-56 asset profile, approved
custody and authenticated scheduled monitoring. Testnet history/balances must never
be converted or relabeled as mainnet USDT. Mainnet withdrawals and investments
remain disabled pending their separately secured implementation.
Never broadcast a real transfer or claim real-money acceptance from test fixtures.
See `novikov/docs/mainnet-deposits.md` for the guarded upgrade and activation procedure.
