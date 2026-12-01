---
name: BSC RPC readiness
description: Why chain identity alone is insufficient when choosing independent deposit-verification providers.
---
Before configuring a BSC RPC pair, check the intended chain (97 testnet or 56 mainnet), block height, historical block lookup, token code/decimals, event-log queries, and agreement on a sufficiently old block hash.

**Why:** Documented official endpoints did not all support the application's needed queries during setup. This happened on both testnet and mainnet: chain/block/code requests could succeed while event-log queries failed. A green chain-ID check alone would have left deposit scanning unusable.

**How to apply:** Validate both providers using read-only calls through the application's RPC client. Keep independent operators, not merely two aliases for one provider. Public endpoint availability can change; recheck rather than treating previously working URLs as permanently reliable.
