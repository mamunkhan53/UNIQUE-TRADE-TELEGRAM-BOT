# UNIQUE TRADE

PHP administration application for the UNIQUE TRADE testnet operations platform.

## Run and verify

- Preview: `artifacts/novikov-admin: web` (PHP development server).
- PHP syntax: `pnpm --filter @workspace/unique-trade-admin run typecheck`.
- Workspace typecheck: `pnpm run typecheck`.
- Install Node workspace dependencies: `pnpm install --frozen-lockfile`.
- Local PHP server: `PORT=8080 php -S 0.0.0.0:8080 -t novikov/public novikov/router.php`.

## Runtime requirements

- PHP 8.2 or newer with PDO MySQL, BCMath, OpenSSL, and Argon2 support.
- MySQL 8.0+ or MariaDB 11.8.9+ for the application database.
- Node.js 20+ and pnpm for workspace tooling and the unrelated API/mockup starter packages.
- Runtime configuration is provided through Replit Secrets, not `.env` files.

## Database safety

- Do not connect to, overwrite, or modify an existing or previous-project database.
- Do not execute repository migration or seed scripts during imported-project setup.
- No database connection, migration, or seed command was run as part of setup.
- The application requires a separately provisioned fresh MySQL/MariaDB database and a
  separately approved schema before its admin pages can operate. The currently configured
  database secrets have not been used or verified as a fresh database.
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
