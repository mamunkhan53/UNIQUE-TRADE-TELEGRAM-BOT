#!/bin/bash
set -e
pnpm install --frozen-lockfile
# NOVIKOV uses the approved MySQL/MariaDB connection, not the Node starter database.
php novikov/bin/migrate.php
