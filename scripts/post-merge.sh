#!/bin/bash
set -e
pnpm install --frozen-lockfile
# UNIQUE TRADE uses the approved MySQL/MariaDB connection, not the Node starter database.
php novikov/bin/migrate.php
