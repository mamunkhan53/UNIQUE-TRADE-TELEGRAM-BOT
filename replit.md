# UNIQUE TRADE

PHP administration application for the UNIQUE TRADE testnet operations platform.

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
  of the standalone schema. It now has 29 tables and 8 triggers, with zero data rows.
- Initial database provisioning used only the approved standalone schema, with no seeds
  or imported records. A later automatic post-merge migration attempt failed; its
  database effects have not been verified. Do not rerun it.
- Post-merge setup must install dependencies only: never execute migrations, seeds,
  or the standalone schema automatically. For other environments, apply only
  `novikov/database/schema.sql` to a verified empty database with explicit approval.
- Never run `novikov/bin/migrate.php` or SQL under `novikov/database/migrations/` for this setup.
- Required runtime secrets include `MYSQL_DSN`, `MYSQL_USER`, `MYSQL_PASSWORD`, and a
  `SESSION_SECRET` of at least 32 characters. Keep secret values out of source and logs.

## Project layout

- `novikov/`: PHP application, admin routes, workers, tests, and database-related code.
- `artifacts/novikov-admin/`: Replit preview wrapper for the PHP admin application.
- `artifacts/api-server/`, `artifacts/mockup-sandbox/`, `lib/`, and `scripts/`: imported
  pnpm workspace starter packages; they are separate from the PHP application runtime.
- `novikov/README.md`: application operation and security documentation.

## Operating boundary

This application is testnet-only. Real-money and mainnet operations are blocked in code.
Do not configure or enable production financial operations as part of project setup.
