---
name: Financial-event trust boundary
description: Why event orchestration is database-only and requires trusted service code.
---
Treat financial-event callbacks as trusted internal service code, not a general
plugin mechanism. Keep external effects outside the atomic database boundary.

**Why:** PDO cannot repair an explicit or implicit commit performed by a callback,
and a database rollback cannot undo a blockchain transfer. The boundary is intended
to compose future services without relaxing the ledger's transaction ownership,
not to make arbitrary callbacks safe.

**How to apply:** Review new service callbacks for transaction-control SQL,
nontransactional tables and external calls. Use a transactional outbox plus
separate idempotent delivery for external effects. Service integration and
reconciliation remain prerequisites for enabling funds.
