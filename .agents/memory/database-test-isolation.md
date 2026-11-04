---
name: Database test isolation
description: Permission boundary encountered when testing persistent financial constraints.
---
The configured remote database account denied creation of a dedicated test schema.
Do not widen production permissions or fall back to application tables for financial test fixtures.

**Why:** Persistent foreign-key and trigger tests need real tables, but synthetic balances must never enter application records. A local MySQL 8.0.42 server allowed isolated verification without modifying the remote database.

**How to apply:** Use a separately provisioned test server/account with disposable-schema privileges. Treat MySQL verification and MariaDB verification as separate claims; passing one does not establish the other.
