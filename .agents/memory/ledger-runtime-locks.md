---
name: Ledger runtime locking permissions
description: MySQL locking reads need privileges beyond SELECT in the tested environment.
---
Do not assume SELECT/INSERT alone is sufficient for ledger account locking.
The isolated MySQL 8.0.42 test rejected SELECT FOR UPDATE with error 1142 until
a column-scoped write grant was present.

**Why:** A role that looks append-only on paper can prevent all valid financial
posting at runtime. Broad write grants would undermine the immutability goal.

**How to apply:** Test posting with the actual restricted login, not just the
migration owner. Preserve trigger protection wherever a locking-read privilege
requires granting a nominal write capability. Verify MariaDB separately rather
than assuming identical privilege behavior.
