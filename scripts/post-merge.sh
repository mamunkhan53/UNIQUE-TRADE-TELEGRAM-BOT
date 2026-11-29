#!/bin/bash
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
pnpm install --frozen-lockfile
# Database initialization is an explicit, separately approved operation.
# Never execute legacy migrations, seeds, or schema.sql automatically after a merge.
printf '%s\n' 'Dependencies ready. Database migrations, seeds, and schema application were not run.'
