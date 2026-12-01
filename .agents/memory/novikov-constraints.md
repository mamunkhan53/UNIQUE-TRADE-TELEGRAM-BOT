---
name: Unique Trade product constraints
description: User-specified technology and financial safety boundaries.
---
The user requires PHP 8.2+, PDO and Bootstrap 5. MySQL 8.0+ was originally required; the user subsequently explicitly approved using their existing MariaDB 11.8.9 credentials. Do not substitute Node backends, PostgreSQL, SQLite, simulated databases or frontend-only demonstrations.

**Why:** Explicit master project instructions, with the user's later MariaDB approval overriding the original MySQL-only restriction.

**How to apply:** Existing starter packages are not permission to change the requested stack. Build actual backend services and expose missing integration configuration honestly.

The user initially required testnet-first development. On 2026-12-02 they explicitly requested BSC mainnet (chain 56) real BEP-20 USDT deposits, separate testnet operation, secure dashboard integration settings, improved user management and administrator-selectable automatic/manual withdrawals.

**Why:** The user's production-activation requirements superseded the earlier testnet-only feature scope; they explicitly require secured mainnet custody/signing prerequisites and preservation of existing data.

**How to apply:** Build network isolation before activation: existing test-token credits must never become spendable real USDT. Keep withdrawals disabled until required mainnet signing and wallet configurations are validated. Preserve financial history and internal precision; never fabricate transactions, balances, KYC evidence or returns. Real-money investment activation was not requested. Missing credentials should not prevent independent implementation, but external readiness and actual live-transfer verification must not be claimed without evidence.

When approving the network-isolation upgrade on 2026-12-02, the user stated: "There is no real data there. All data for test purpose" and explicitly waived a database backup for that upgrade.

**Why:** The user asked to proceed without a backup because the existing records were test data.

**How to apply:** This was a waiver for that upgrade, not permission to delete test history or an assumption that future database contents remain test-only.

Continue development without repeated authorization requests for routine work.

**Why:** The user said, "continue the development process. No need to ask too much authorization".

**How to apply:** Proceed with authorized implementation and verification. Avoid overlapping work assigned to other agents; ask only when a consequential decision or unavailable credential genuinely blocks progress.
